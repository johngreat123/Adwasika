<?php
/**
 * Public (no login) receipt endpoints:
 *  - show:   the digital receipt behind a QR / SMS link (/r/{token}), valid for 180 days.
 *  - verify: anyone holding a paper receipt can check it is genuine with shop slug + sale number + verify code.
 * Rate-limited per IP by the route options. Never exposes cost, profit or customer contact details.
 */

declare(strict_types=1);

final class PublicReceiptController extends Controller
{
    public function show(Request $req): Response
    {
        $token = $req->param('token');
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            throw new NotFoundException('Receipt not found.');
        }
        $s = DB::one('SELECT s.* FROM sales s WHERE s.public_token = :t', ['t' => $token]);
        if ($s === null || ($s['public_token_expires_at'] !== null && Clock::isPast($s['public_token_expires_at']))) {
            throw new NotFoundException('Receipt not found or the link has expired.');
        }
        $receipt = SaleService::receipt(new TenantRepository((int) $s['shop_id']), $s);
        unset($receipt['sale']['customer_phone'], $receipt['sale']['customer_email']);
        if (isset($receipt['sale']['customer']) && is_array($receipt['sale']['customer'])) {
            $receipt['sale']['customer'] = ['name' => $receipt['sale']['customer']['name'] ?? null];
        }
        return $this->ok($receipt);
    }

    public function verify(Request $req): Response
    {
        $slug = $req->param('shop');
        $saleNo = $req->param('saleNo');
        $code = strtoupper(trim((string) $req->query('code', '')));
        $shop = DB::one('SELECT id, name FROM shops WHERE slug = :s', ['s' => $slug]);
        $s = $shop === null ? null : DB::one('SELECT id, shop_id, sale_no, sale_type, total, created_at, verify_key_id, location_id FROM sales WHERE shop_id = :s AND sale_no = :n',
            ['s' => (int) $shop['id'], 'n' => $saleNo]);
        if ($s === null) {
            return $this->ok(['valid' => false, 'reason' => 'not_found'], 'No sale with that number at this shop.');
        }
        $expected = Crypto::receiptVerifyCode((string) $s['verify_key_id'], (int) $s['shop_id'], (string) $s['sale_no'], (string) $s['total'], (string) $s['created_at']);
        if ($code === '' || !hash_equals($expected, $code)) {
            return $this->ok(['valid' => false, 'reason' => $code === '' ? 'code_required' : 'code_mismatch'],
                $code === '' ? 'Enter the verify code printed on the receipt.' : 'The verify code does not match — this receipt may be altered.');
        }
        $branch = DB::value('SELECT name FROM locations WHERE id = :l AND shop_id = :s', ['l' => (int) $s['location_id'], 's' => (int) $s['shop_id']]);
        return $this->ok([
            'valid' => true, 'shop' => $shop['name'], 'branch' => $branch, 'sale_no' => $s['sale_no'], 'sale_type' => $s['sale_type'],
            'total' => Money::toPesewas((string) $s['total']), 'created_at' => Clock::iso($s['created_at']),
        ], 'Receipt is genuine.');
    }
}
