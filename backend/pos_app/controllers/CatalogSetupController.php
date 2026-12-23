<?php
/**
 * What a shop sells and how it measures it (see services/CatalogSetup.php).
 *
 *   GET  /v1/public/business-types          → the list shown at sign-up
 *   GET  /v1/catalog-setup                  → business type, units, product fields of this shop
 *   POST /v1/catalog-setup/business-type    → { business_type } adds that type's units, fields and categories
 *
 * Units and fields themselves are edited through PATCH /v1/settings { catalog: {...} }.
 */

declare(strict_types=1);

final class CatalogSetupController extends Controller
{
    public function types(Request $req): Response
    {
        return Response::json(CatalogSetup::publicTypes())->withHeader('Cache-Control', 'public, max-age=3600');
    }

    public function show(Request $req): Response
    {
        $shopId = $this->ctx($req)->shopId();
        return $this->ok(self::present($shopId));
    }

    public function applyType(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $in = $this->validate($req, ['business_type' => 'required|string|in:' . implode(',', CatalogSetup::typeKeys())]);
        $before = ['business_type' => DB::value('SELECT business_type FROM shops WHERE id = :s', ['s' => $ctx->shopId()]), 'catalog' => CatalogSetup::config($ctx->shopId())];
        DB::transaction(static function () use ($ctx, $in, $before): void {
            $clean = CatalogSetup::applyType($ctx->shopId(), $in['business_type'], $ctx->userId);
            AuditService::log($ctx, 'shop.business_type_set', 'shop', $ctx->shopId(), $before, ['business_type' => $in['business_type'], 'catalog' => $clean]);
        });
        Settings::forget($ctx->shopId());
        return $this->ok(self::present($ctx->shopId()), 'Business type saved');
    }

    private static function present(int $shopId): array
    {
        $c = CatalogSetup::config($shopId);
        return [
            'business_type'  => DB::value('SELECT business_type FROM shops WHERE id = :s', ['s' => $shopId]) ?? 'general',
            'types'          => CatalogSetup::publicTypes(),
            'standard_units' => CatalogSetup::STANDARD_UNITS,
            'units'          => $c['units'],
            'all_units'      => CatalogSetup::units($shopId),
            'fields'         => $c['fields'],
        ];
    }
}
