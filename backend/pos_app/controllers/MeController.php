<?php
/**
 * GET /v1/auth/me and /v1/me/capabilities: who am I, my shop, scopes, permissions, the
 * locations I can see, plan features, subscription state and the client settings the
 * UI needs. The UI hides what the caller cannot do; the server still enforces everything.
 */

declare(strict_types=1);

final class MeController extends Controller
{
    /** Settings that are safe and useful for every signed-in client (no secrets). */
    private const CLIENT_SETTINGS = [
        'prices_include_tax', 'allow_negative_stock', 'transfer_mode', 'auto_lock_minutes', 'offline_max_hours',
        'offline_price_policy', 'discount_threshold_pct', 'label_size', 'receipt', 'loyalty', 'scale_barcode',
        'pos_fetch_auto_approve', 'require_device_proof_backoffice_reads', 'shift_templates', 'shift_timer', 'pin_policy', 'catalog',
    ];

    public function capabilities(Request $req): Response
    {
        $ctx = $this->ctx($req);
        return $this->ok(self::capabilitiesFor($ctx));
    }

    public static function payload(AuthContext $ctx): array
    {
        if ($ctx->type === 'admin') {
            $a = DB::one('SELECT id, name, email, last_login_at FROM platform_admins WHERE id = :id', ['id' => $ctx->adminId]);
            return [
                'type'           => 'admin',
                'admin'          => ['id' => (int) $a['id'], 'name' => $a['name'], 'email' => $a['email'], 'last_login_at' => Clock::iso($a['last_login_at'])],
                'scopes'         => $ctx->scopes,
                'grant'          => ['id' => $ctx->grantId, 'elevated_until' => Clock::iso($ctx->elevatedUntil)],
            ];
        }
        $shopId = $ctx->shopId();
        $user = DB::one('SELECT u.id, u.staff_no, u.name, u.email, u.phone, u.mfa_enabled, u.must_change_password, u.locale, u.pin_set_at,
                                u.last_login_at, u.shift_template, r.id AS role_id, r.name AS role_name, r.is_owner, r.location_scope
                           FROM users u JOIN roles r ON r.id = u.role_id WHERE u.shop_id = :s AND u.id = :id', ['s' => $shopId, 'id' => $ctx->userIdOrFail()]);
        $shop = DB::one('SELECT id, slug, name, legal_name, sku_prefix, phone, email, address, city, region, tin, logo_path, brand_color,
                                receipt_header, receipt_footer, currency, timezone, status, catalog_version, business_type
                           FROM shops WHERE id = :id', ['id' => $shopId]);
        $locSql = 'SELECT id, type, name, code, branch_id, is_active FROM locations WHERE shop_id = :shop_id AND deleted_at IS NULL';
        [$frag, $p] = $ctx->locationFilter('id');
        $locations = $ctx->tenant()->all($locSql . ' AND ' . $frag . ' ORDER BY FIELD(type, \'main_warehouse\', \'branch\', \'branch_warehouse\'), name', $p);
        $primary = DB::value('SELECT location_id FROM user_locations WHERE shop_id = :s AND user_id = :u AND is_primary = 1', ['s' => $shopId, 'u' => (int) $user['id']]);

        return [
            'type'  => $ctx->type,
            'user'  => [
                'id'                   => (int) $user['id'],
                'staff_no'             => $user['staff_no'],
                'name'                 => $user['name'],
                'email'                => $user['email'],
                'phone'                => $user['phone'],
                'mfa_enabled'          => (bool) $user['mfa_enabled'],
                'must_change_password' => (bool) $user['must_change_password'],
                'has_pin'              => $user['pin_set_at'] !== null,
                'locale'               => $user['locale'],
                'shift_template'       => $user['shift_template'],
                'last_login_at'        => Clock::iso($user['last_login_at']),
                'role'                 => ['id' => (int) $user['role_id'], 'name' => $user['role_name'], 'is_owner' => (bool) $user['is_owner'],
                                           'location_scope' => $user['location_scope']],
                'primary_location_id'  => $primary !== null && $primary !== false ? (int) $primary : null,
            ],
            'shop'  => [
                'id' => (int) $shop['id'], 'slug' => $shop['slug'], 'name' => $shop['name'], 'legal_name' => $shop['legal_name'],
                'sku_prefix' => $shop['sku_prefix'], 'phone' => $shop['phone'], 'email' => $shop['email'], 'address' => $shop['address'],
                'city' => $shop['city'], 'region' => $shop['region'], 'tin' => $shop['tin'], 'logo_url' => $shop['logo_path'],
                'brand_color' => $shop['brand_color'], 'receipt_header' => $shop['receipt_header'], 'receipt_footer' => $shop['receipt_footer'],
                'currency' => $shop['currency'], 'timezone' => $shop['timezone'], 'status' => $shop['status'],
                'catalog_version' => (int) $shop['catalog_version'], 'business_type' => $shop['business_type'] ?? 'general',
                'units' => CatalogSetup::units((int) $shop['id']),
            ],
            'grant' => [
                'id'                 => $ctx->grantId,
                'client_type'        => $ctx->clientType,
                'auth_level'         => $ctx->authLevel,
                'pinned_location_id' => $ctx->pinnedLocationId,
                'elevated_until'     => Clock::iso($ctx->elevatedUntil),
                'impersonated'       => $ctx->impersonatedBy !== null,
            ],
            'device'      => $ctx->deviceId === null ? null : ['id' => $ctx->deviceId, 'type' => $ctx->deviceType, 'location_id' => $ctx->deviceLocationId],
            'scopes'      => $ctx->scopes,
            'permissions' => $ctx->permissions(),
            'locations'   => array_map(static fn (array $l): array => [
                'id' => (int) $l['id'], 'type' => $l['type'], 'name' => $l['name'], 'code' => $l['code'],
                'branch_id' => $l['branch_id'] !== null ? (int) $l['branch_id'] : null, 'is_active' => (bool) $l['is_active'],
            ], $locations),
            'all_locations' => $ctx->hasAllLocations(),
        ] + self::capabilitiesFor($ctx);
    }

    public static function capabilitiesFor(AuthContext $ctx): array
    {
        $shopId = $ctx->shopId();
        $sub = $ctx->subscription;
        $plan = isset($sub['plan_id']) ? DB::one('SELECT id, code, name FROM plans WHERE id = :p', ['p' => (int) $sub['plan_id']]) : null;
        $features = [];
        foreach ($ctx->features() as $k => $f) {
            if ($f['enabled']) {
                $features[$k] = $f['limit'] ?? true;
            }
        }
        $all = Settings::all($shopId);
        $settings = [];
        foreach (self::CLIENT_SETTINGS as $k) {
            $settings[$k] = $all[$k] ?? null;
        }
        $state = SubscriptionState::effective($sub === [] ? null : $sub);
        return [
            'subscription' => [
                'state'              => $state,
                'usable'             => SubscriptionState::isUsable($sub === [] ? null : $sub),
                'days_left'          => SubscriptionState::daysLeft($sub === [] ? null : $sub),
                'plan'               => $plan === null ? null : ['id' => (int) $plan['id'], 'code' => $plan['code'], 'name' => $plan['name']],
                'trial_ends_at'      => Clock::iso($sub['trial_ends_at'] ?? null),
                'current_period_end' => Clock::iso($sub['current_period_end'] ?? null),
                'grace_ends_at'      => Clock::iso($sub['grace_ends_at'] ?? null),
            ],
            'features'    => $features,
            'usage'       => isset($sub['plan_id']) ? PlanLimitMiddleware::usage($shopId, (int) $sub['plan_id']) : null,
            'settings'    => $settings,
            // What kind of sign-in this is: a till PIN session (pos) or a back-office session.
            'session'     => ['client_type' => $ctx->clientType, 'auth_level' => $ctx->authLevel],
            'can'         => [
                'see_cost'       => $ctx->can('cost.view'),
                'see_phone'      => $ctx->can('customer.view_phone'),
                'sell'           => $ctx->can('pos.sell'),
                'approve_override' => $ctx->can('pos.override_approve'),
                'manage_devices' => $ctx->can('device.manage'),
                'manage_users'   => $ctx->can('user.manage'),
                'manage_settings' => $ctx->can('settings.manage'),
                'billing'        => $ctx->can('billing.manage'),
            ],
            'server_time' => Clock::iso(Clock::now()),
        ];
    }
}
