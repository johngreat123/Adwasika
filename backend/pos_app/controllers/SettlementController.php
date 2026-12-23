<?php
/** Provider statements (MoMo / card): CSV import with column mapping, auto-match and the manual match UI. */

declare(strict_types=1);

final class SettlementController extends Controller
{
    private function presentLine(array $l): array
    {
        return [
            'id' => (int) $l['id'], 'txn_reference' => $l['txn_reference'], 'txn_at' => Clock::iso($l['txn_at']), 'amount' => Money::toPesewas((string) $l['amount']),
            'payer_phone' => Phone::mask($l['payer_phone']), 'match_status' => $l['match_status'] === 'unmatched' ? 'missing_in_pos' : $l['match_status'],
            'sale_payment_id' => $l['sale_payment_id'] !== null ? (int) $l['sale_payment_id'] : null, 'sale_no' => $l['sale_no'] ?? null,
            'pos_amount' => isset($l['pos_amount']) ? Money::toPesewas((string) $l['pos_amount']) : null, 'matched_manually' => $l['matched_by'] !== null,
        ];
    }

    public function index(Request $req): Response
    {
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['created_at' => 's.id'], '-created_at');
        [$rows, $total] = $pg->run($t, 's.*, u.name importer', 'FROM provider_statements s LEFT JOIN users u ON u.id = s.imported_by WHERE s.shop_id = :shop_id', []);
        return $pg->response(array_map(fn (array $s): array => [
            'id' => (int) $s['id'], 'provider' => $s['provider'], 'source' => $s['source'], 'file_name' => $s['file_name'],
            'period_from' => $s['period_from'], 'period_to' => $s['period_to'], 'line_count' => (int) $s['line_count'], 'matched_count' => (int) $s['matched_count'],
            'problem_count' => (int) $t->value("SELECT COUNT(*) FROM provider_statement_lines WHERE shop_id = :shop_id AND statement_id = :s AND match_status IN ('unmatched','amount_mismatch','duplicate')", ['s' => (int) $s['id']]),
            'imported_by' => $s['importer'], 'created_at' => Clock::iso($s['created_at']),
        ], $rows), $total);
    }

    public function import(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $file = $req->file('file');
        $body = $file !== null ? $_POST : $req->json();
        $in = Validator::make($body, [
            'provider' => 'required|string|in:mtn,telecel,at,card,paystack,hubtel,other', 'period_from' => 'required|date', 'period_to' => 'required|date',
            'csv' => 'nullable|string|raw', 'mapping' => 'nullable', 'reference_column' => 'nullable|string|max:80', 'amount_column' => 'nullable|string|max:80',
            'date_column' => 'nullable|string|max:80', 'phone_column' => 'nullable|string|max:80',
        ]);
        $mapping = is_array($in['mapping']) ? $in['mapping'] : (is_string($in['mapping']) ? (Json::tryDecode($in['mapping'], []) ?: []) : []);
        $mapping += array_filter(['reference' => $in['reference_column'], 'amount' => $in['amount_column'], 'date' => $in['date_column'], 'phone' => $in['phone_column']]);
        if ($file !== null) {
            if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
                throw ValidationException::field('file', 'The statement file must be under 5 MB.');
            }
            $csv = (string) file_get_contents((string) $file['tmp_name']);
            $name = (string) ($file['name'] ?? 'statement.csv');
        } else {
            $csv = (string) ($in['csv'] ?? '');
            $name = null;
        }
        if (trim($csv) === '') {
            throw ValidationException::field('csv', 'Upload the CSV statement or paste its contents.');
        }
        $id = SettlementService::import($ctx, $in['provider'], $in['period_from'], $in['period_to'], $csv, $mapping, $name);
        return $this->created($req, $this->statement($this->tenant($req), $id), 'provider_statement', $id, 'Statement imported and matched');
    }

    private function statement(TenantRepository $t, int $id): array
    {
        $s = $t->findOrFail('provider_statements', $id, 'Statement');
        $lines = $t->all('SELECT l.*, s.sale_no, sp.amount pos_amount FROM provider_statement_lines l LEFT JOIN sale_payments sp ON sp.id = l.sale_payment_id
                          LEFT JOIN sales s ON s.id = sp.sale_id WHERE l.shop_id = :shop_id AND l.statement_id = :id ORDER BY FIELD(l.match_status, \'amount_mismatch\',\'duplicate\',\'unmatched\',\'matched\',\'ignored\'), l.id',
            ['id' => $id]);
        $counts = array_count_values(array_map(fn ($l) => $this->presentLine($l)['match_status'], $lines));
        return ['id' => (int) $s['id'], 'provider' => $s['provider'], 'period_from' => $s['period_from'], 'period_to' => $s['period_to'], 'file_name' => $s['file_name'],
            'line_count' => (int) $s['line_count'], 'matched_count' => (int) $s['matched_count'], 'counts' => $counts,
            'statement_total' => array_sum(array_map(static fn ($l) => Money::toPesewas((string) $l['amount']), $lines)),
            'lines' => array_map(fn ($l) => $this->presentLine($l), $lines)];
    }

    public function show(Request $req): Response
    {
        return $this->ok($this->statement($this->tenant($req), $req->paramInt('id')));
    }

    public function match(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $l = $t->findOrFail('provider_statement_lines', $req->paramInt('id'), 'Statement line');
        $in = $this->validate($req, ['sale_payment_id' => 'nullable|id', 'sale_no' => 'nullable|string|max:32', 'note' => 'nullable|string|max:255']);
        $pay = null;
        if ($in['sale_payment_id'] !== null) {
            $pay = $t->one('SELECT * FROM sale_payments WHERE shop_id = :shop_id AND id = :id', ['id' => $in['sale_payment_id']]);
        } elseif ($in['sale_no'] !== null) {
            $pay = $t->one("SELECT sp.* FROM sale_payments sp JOIN sales s ON s.id = sp.sale_id WHERE sp.shop_id = :shop_id AND s.sale_no = :n AND sp.method IN ('momo','card') AND sp.amount > 0 ORDER BY sp.id LIMIT 1",
                ['n' => $in['sale_no']]);
        }
        if ($pay === null) {
            throw ValidationException::field('sale_no', 'No MoMo or card payment found for that receipt.');
        }
        if ($t->value('SELECT id FROM provider_statement_lines WHERE shop_id = :shop_id AND sale_payment_id = :p AND id <> :id', ['p' => (int) $pay['id'], 'id' => (int) $l['id']]) !== null) {
            throw new ConflictException('That payment is already matched to another statement line.', 'ALREADY_MATCHED');
        }
        $status = Money::toPesewas((string) $pay['amount']) === Money::toPesewas((string) $l['amount']) ? 'matched' : 'amount_mismatch';
        DB::transaction(function () use ($ctx, $t, $l, $pay, $status, $in): void {
            $t->exec('UPDATE provider_statement_lines SET match_status = :st, sale_payment_id = :p, matched_by = :u, matched_at = :n WHERE shop_id = :shop_id AND id = :id',
                ['st' => $status, 'p' => (int) $pay['id'], 'u' => $ctx->userIdOrFail(), 'n' => Clock::now(), 'id' => (int) $l['id']]);
            SettlementService::autoMatch($ctx->shopId, (int) $l['statement_id']);
            AuditService::log($ctx, 'settlement.matched', 'provider_statement_line', (int) $l['id'], ['match_status' => $l['match_status']], ['match_status' => $status, 'sale_payment_id' => (int) $pay['id']], $in['note']);
        });
        return $this->ok($this->statement($t, (int) $l['statement_id']), $status === 'matched' ? 'Matched' : 'Matched, but the amounts differ');
    }

    public function ignore(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $l = $t->findOrFail('provider_statement_lines', $req->paramInt('id'), 'Statement line');
        $in = $this->validate($req, ['note' => 'required|string|min:3|max:255']);
        DB::transaction(function () use ($ctx, $t, $l, $in): void {
            $t->exec("UPDATE provider_statement_lines SET match_status = 'ignored', matched_by = :u, matched_at = :n WHERE shop_id = :shop_id AND id = :id",
                ['u' => $ctx->userIdOrFail(), 'n' => Clock::now(), 'id' => (int) $l['id']]);
            AuditService::log($ctx, 'settlement.ignored', 'provider_statement_line', (int) $l['id'], ['match_status' => $l['match_status']], ['match_status' => 'ignored'], $in['note']);
        });
        return $this->ok($this->statement($t, (int) $l['statement_id']), 'Line ignored');
    }
}
