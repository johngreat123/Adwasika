<?php
/**
 * Unauthenticated, read-only data for the login page and the pricing page.
 * Only branding is exposed: never staff, stock, phone numbers of users or settings.
 */

declare(strict_types=1);

final class PublicController extends Controller
{
    /** GET /public/shops/{slug} — logo + name + colour for the per-shop login page (?shop= or subdomain). */
    public function shop(Request $req): Response
    {
        $slug = strtolower($req->param('slug'));
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,62}$/', $slug)) {
            throw new NotFoundException('Shop not found', 'SHOP_NOT_FOUND');
        }
        $s = DB::one("SELECT slug, name, logo_path, brand_color, status FROM shops WHERE slug = :s AND status IN ('active','pending','suspended')", ['s' => $slug]);
        if ($s === null) {
            throw new NotFoundException('Shop not found', 'SHOP_NOT_FOUND');
        }
        return Response::json([
            'slug'        => $s['slug'],
            'name'        => $s['name'],
            'logo_url'    => $s['logo_path'],
            'brand_color' => $s['brand_color'],
            'status'      => $s['status'] === 'active' ? 'active' : ($s['status'] === 'pending' ? 'pending_approval' : 'unavailable'),
        ])->withHeader('Cache-Control', 'public, max-age=300');
    }

    /** GET /public/plans — the pricing table (monthly and annual, 2 months free on annual). */
    public function plans(Request $req): Response
    {
        $plans = DB::all('SELECT * FROM plans WHERE is_public = 1 AND deleted_at IS NULL ORDER BY sort_order, price_monthly');
        $feat = [];
        foreach (DB::all('SELECT plan_id, feature_key, enabled, limit_value FROM plan_features WHERE enabled = 1') as $f) {
            $feat[(int) $f['plan_id']][$f['feature_key']] = $f['limit_value'] === null ? true : (int) $f['limit_value'];
        }
        return Response::json(array_map(static fn (array $p): array => self::presentPlan($p, $feat[(int) $p['id']] ?? []), $plans))
            ->withHeader('Cache-Control', 'public, max-age=600');
    }

    public static function presentPlan(array $p, array $features): array
    {
        $monthly = Money::toPesewas((string) $p['price_monthly']);
        $annual = $monthly * (12 - (int) $p['annual_free_months']);
        return [
            'id'                 => (int) $p['id'],
            'code'               => $p['code'],
            'name'               => $p['name'],
            'description'        => $p['description'],
            'price_monthly'      => $monthly,
            'price_annual'       => $annual,
            'annual_free_months' => (int) $p['annual_free_months'],
            'max_branches'       => $p['max_branches'] !== null ? (int) $p['max_branches'] : null,
            'max_warehouses'     => $p['max_warehouses'] !== null ? (int) $p['max_warehouses'] : null,
            'max_users'          => $p['max_users'] !== null ? (int) $p['max_users'] : null,
            'features'           => $features,
            'is_public'          => (bool) $p['is_public'],
            'sort_order'         => (int) $p['sort_order'],
        ];
    }
}
