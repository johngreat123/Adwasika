<?php
/**
 * MoMo / card settlement (recon #4): import a provider statement (CSV with a column mapping), then match each
 * statement line to a POS sale_payments row by provider reference.
 *   matched · amount_mismatch · duplicate (reference seen twice) · unmatched (= missing in POS) · ignored (manual)
 * POS payments with no statement line are reported by ReconciliationService as missing_at_provider.
 */

declare(strict_types=1);

final class SettlementService
{
    /**
     * @param array{reference:string, amount:string, date?:?string, phone?:?string} $mapping header names in the CSV
     * @return int statement id
     */
    public static function import(AuthContext $ctx, string $provider, string $from, string $to, string $csv, array $mapping, ?string $fileName): int
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $lines = preg_split('/\r\n|\n|\r/', trim($csv)) ?: [];
        if (count($lines) < 2) {
            throw ValidationException::field('csv', 'The statement needs a header row and at least one transaction.');
        }
        if (count($lines) > 20001) {
            throw ValidationException::field('csv', 'Import at most 20,000 transactions at a time.');
        }
        $delim = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',';
        $head = array_map(static fn ($h) => strtolower(trim((string) $h)), str_getcsv($lines[0], $delim, '"', '\\'));
        $col = static function (?string $name) use ($head): ?int {
            if ($name === null || $name === '') {
                return null;
            }
            $i = array_search(strtolower(trim($name)), $head, true);
            return $i === false ? null : (int) $i;
        };
        $ref = $col($mapping['reference'] ?? null);
        $amt = $col($mapping['amount'] ?? null);
        if ($ref === null || $amt === null) {
            throw ValidationException::field('mapping', 'Map the reference and amount columns to headers in the file (' . implode(', ', $head) . ').');
        }
        $dt = $col($mapping['date'] ?? null);
        $ph = $col($mapping['phone'] ?? null);
        $t = $ctx->tenant();
        return DB::transaction(static function () use ($ctx, $t, $provider, $from, $to, $lines, $delim, $head, $ref, $amt, $dt, $ph, $mapping, $fileName): int {
            $sid = $t->insert('provider_statements', ['provider' => $provider, 'source' => 'csv', 'file_name' => $fileName !== null ? mb_substr($fileName, 0, 190) : null,
                'period_from' => $from, 'period_to' => $to, 'column_mapping' => Json::encode($mapping), 'imported_by' => $ctx->userIdOrFail()]);
            $n = 0;
            foreach (array_slice($lines, 1) as $i => $line) {
                if (trim($line) === '') {
                    continue;
                }
                $c = str_getcsv($line, $delim, '"', '\\');
                $reference = trim((string) ($c[$ref] ?? ''));
                $rawAmt = preg_replace('/[^0-9.\-]/', '', (string) ($c[$amt] ?? ''));
                if ($reference === '' || $rawAmt === '' || !is_numeric($rawAmt)) {
                    throw ValidationException::field('csv', 'Row ' . ($i + 2) . ' has no reference or amount.');
                }
                $when = null;
                if ($dt !== null && ($ts = strtotime((string) ($c[$dt] ?? ''))) !== false) {
                    $when = date('Y-m-d H:i:s', $ts);
                }
                $t->insert('provider_statement_lines', ['statement_id' => $sid, 'txn_reference' => mb_substr($reference, 0, 100), 'txn_at' => $when,
                    'amount' => Money::format(abs(Money::toPesewas($rawAmt))), 'payer_phone' => $ph !== null ? Phone::normalize((string) ($c[$ph] ?? '')) : null,
                    'raw' => Json::encode(array_combine(array_slice($head, 0, count($c)), array_slice($c, 0, count($head))) ?: [])]);
                $n++;
            }
            $t->exec('UPDATE provider_statements SET line_count = :n WHERE shop_id = :shop_id AND id = :id', ['n' => $n, 'id' => $sid]);
            AuditService::log($ctx, 'settlement.imported', 'provider_statement', $sid, null, ['provider' => $provider, 'lines' => $n, 'from' => $from, 'to' => $to]);
            self::autoMatch($ctx->shopId, $sid);
            return $sid;
        });
    }

    /** Match unmatched lines by reference. Returns the number of newly matched lines. */
    public static function autoMatch(int $shopId, int $statementId): int
    {
        $t = new TenantRepository($shopId);
        $st = $t->findOrFail('provider_statements', $statementId, 'Statement');
        $methods = in_array($st['provider'], ['card', 'paystack', 'hubtel'], true) ? ['card'] : ['momo'];
        $seen = [];
        $new = 0;
        foreach ($t->all('SELECT * FROM provider_statement_lines WHERE shop_id = :shop_id AND statement_id = :s ORDER BY id', ['s' => $statementId]) as $l) {
            $refKey = strtoupper(trim((string) $l['txn_reference']));
            if (isset($seen[$refKey]) && $l['match_status'] === 'unmatched') {
                $t->exec("UPDATE provider_statement_lines SET match_status = 'duplicate' WHERE shop_id = :shop_id AND id = :id", ['id' => (int) $l['id']]);
                continue;
            }
            $seen[$refKey] = true;
            if ($l['match_status'] !== 'unmatched') {
                continue;
            }
            $pay = $t->one('SELECT sp.id, sp.amount FROM sale_payments sp WHERE sp.shop_id = :shop_id AND sp.method IN (' . "'" . implode("','", $methods) . "'" . ')
                            AND UPPER(sp.provider_reference) = :r AND sp.amount > 0
                            AND NOT EXISTS (SELECT 1 FROM provider_statement_lines x WHERE x.shop_id = sp.shop_id AND x.sale_payment_id = sp.id AND x.id <> :lid)
                            ORDER BY sp.id LIMIT 1', ['r' => $refKey, 'lid' => (int) $l['id']]);
            if ($pay === null) {
                continue;
            }
            $status = Money::toPesewas((string) $pay['amount']) === Money::toPesewas((string) $l['amount']) ? 'matched' : 'amount_mismatch';
            $t->exec('UPDATE provider_statement_lines SET match_status = :st, sale_payment_id = :p, matched_at = :n WHERE shop_id = :shop_id AND id = :id',
                ['st' => $status, 'p' => (int) $pay['id'], 'n' => Clock::now(), 'id' => (int) $l['id']]);
            $new += $status === 'matched' ? 1 : 0;
        }
        $t->exec("UPDATE provider_statements SET matched_count = (SELECT COUNT(*) FROM provider_statement_lines l WHERE l.shop_id = :shop_id AND l.statement_id = :s AND l.match_status = 'matched')
                  WHERE shop_id = :shop_id2 AND id = :s2", ['s' => $statementId, 'shop_id2' => $shopId, 's2' => $statementId]);
        return $new;
    }
}
