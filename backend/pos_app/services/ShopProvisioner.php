<?php
/**
 * Creates a complete, ready-to-use shop (self sign-up and the Super Admin console):
 *   shop row, roles copied from the templates (with their permissions), owner user,
 *   main warehouse + first branch, document sequences, Ghana tax set-up
 *   (VAT 15 %, NHIL 2.5 %, GETFund 2.5 %; standard / exempt / zero-rated classes),
 *   a starter category, and the subscription (trial or awaiting payment).
 * Must run inside a transaction.
 */

declare(strict_types=1);

final class ShopProvisioner
{
    public static function slugify(string $name): string
    {
        $s = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-'));
        return substr($s !== '' ? $s : 'shop', 0, 50);
    }

    public static function uniqueSlug(string $base): string
    {
        $slug = $base;
        $n = 2;
        while (DB::value('SELECT id FROM shops WHERE slug = :s', ['s' => $slug]) !== null) {
            $slug = substr($base, 0, 46) . '-' . $n++;
        }
        return $slug;
    }

    public static function skuPrefix(string $name): string
    {
        $words = preg_split('/[^A-Za-z0-9]+/', strtoupper($name), -1, PREG_SPLIT_NO_EMPTY) ?: ['SHP'];
        $p = count($words) >= 3 ? $words[0][0] . $words[1][0] . $words[2][0] : substr(implode('', $words) . 'XXX', 0, 3);
        return preg_replace('/[^A-Z0-9]/', 'X', $p);
    }

    /**
     * @param array $in shop_name, slug?, owner_name, email, phone, password, plan_id, billing_cycle, city?, region?, branch_name?
     * @return array{shop_id:int, user_id:int, slug:string, subscription_status:string, trial_ends_at:?string, shop_status:string}
     */
    public static function create(array $in, string $actorType = 'system', ?int $actorId = null): array
    {
        if (!DB::inTransaction()) {
            throw new LogicException('ShopProvisioner::create must run inside a transaction');
        }
        $slug = self::uniqueSlug(self::slugify($in['slug'] ?? $in['shop_name']));
        $prefix = self::skuPrefix($in['shop_name']);
        $requireApproval = (bool) Settings::platform('signup_requires_approval', false) && $actorType === 'system';
        $status = $requireApproval ? 'pending' : 'active';
        $now = Clock::now();
        $shopId = DB::insert('shops', [
            'slug' => $slug, 'name' => $in['shop_name'], 'legal_name' => $in['legal_name'] ?? null, 'sku_prefix' => $prefix,
            'email' => $in['email'], 'phone' => $in['phone'], 'city' => $in['city'] ?? null, 'region' => $in['region'] ?? null,
            'tin' => $in['tin'] ?? null, 'brand_color' => '#1B7A3A', 'currency' => 'GHS', 'timezone' => 'Africa/Accra',
            'status' => $status, 'catalog_version' => 1, 'approved_at' => $status === 'active' ? $now : null,
        ]);

        // Roles from the platform templates, with their permissions.
        DB::exec('INSERT INTO roles (shop_id, name, description, is_system, is_owner, location_scope, template_role_id)
                  SELECT :s, name, description, 1, is_owner, location_scope, id FROM roles WHERE shop_id IS NULL ORDER BY id', ['s' => $shopId]);
        DB::exec('INSERT INTO role_permissions (shop_id, role_id, permission_id)
                  SELECT :s, r.id, rp.permission_id FROM roles r JOIN role_permissions rp ON rp.role_id = r.template_role_id WHERE r.shop_id = :s2',
            ['s' => $shopId, 's2' => $shopId]);
        $ownerRole = (int) DB::value('SELECT id FROM roles WHERE shop_id = :s AND is_owner = 1 LIMIT 1', ['s' => $shopId]);
        if ($ownerRole === 0) {
            throw new LogicException('Owner role template missing');
        }

        foreach (['sku' => 1, 'sale' => 1, 'transfer' => 1, 'po' => 1, 'grn' => 1, 'audit' => 1, 'adjustment' => 1, 'staff' => 2, 'supplier_invoice' => 1] as $k => $v) {
            DB::insert('shop_sequences', ['shop_id' => $shopId, 'seq_name' => $k, 'next_value' => $v]);
        }

        $userId = DB::insert('users', [
            'shop_id' => $shopId, 'staff_no' => $prefix . '-S001', 'name' => $in['owner_name'], 'email' => $in['email'], 'phone' => $in['phone'],
            'password_hash' => password_hash($in['password'], PASSWORD_DEFAULT), 'role_id' => $ownerRole, 'status' => 'active',
            'mfa_enabled' => 0, 'password_changed_at' => $now,
        ]);
        DB::exec('UPDATE shops SET owner_user_id = :u WHERE id = :s', ['u' => $userId, 's' => $shopId]);

        $city = $in['city'] ?? null;
        DB::insert('locations', ['shop_id' => $shopId, 'type' => 'main_warehouse', 'name' => 'Main Warehouse', 'code' => 'WH-' . $prefix . '-001',
            'city' => $city, 'main_marker' => 1]);
        $branchName = $in['branch_name'] ?? ($in['shop_name'] . ($city ? ' — ' . $city : ''));
        $bl = DB::insert('locations', ['shop_id' => $shopId, 'type' => 'branch', 'name' => $branchName, 'code' => 'BR-' . $prefix . '-001', 'city' => $city,
            'phone' => $in['phone']]);
        DB::insert('branches', ['shop_id' => $shopId, 'location_id' => $bl, 'name' => $branchName, 'city' => $city, 'region' => $in['region'] ?? null]);

        // Ghana tax set-up (editable later in Settings → Tax).
        $vat = DB::insert('tax_components', ['shop_id' => $shopId, 'code' => 'VAT', 'name' => 'Value Added Tax', 'rate' => '15.0000', 'calc_base' => 'net', 'sort_order' => 1]);
        $nhil = DB::insert('tax_components', ['shop_id' => $shopId, 'code' => 'NHIL', 'name' => 'National Health Insurance Levy', 'rate' => '2.5000', 'calc_base' => 'net', 'sort_order' => 2]);
        $getf = DB::insert('tax_components', ['shop_id' => $shopId, 'code' => 'GETF', 'name' => 'GETFund Levy', 'rate' => '2.5000', 'calc_base' => 'net', 'sort_order' => 3]);
        $std = DB::insert('tax_classes', ['shop_id' => $shopId, 'code' => 'standard', 'name' => 'Standard rated', 'treatment' => 'taxable', 'is_default' => 1]);
        DB::insert('tax_classes', ['shop_id' => $shopId, 'code' => 'exempt', 'name' => 'Exempt', 'treatment' => 'exempt', 'is_default' => 0]);
        DB::insert('tax_classes', ['shop_id' => $shopId, 'code' => 'zero_rated', 'name' => 'Zero rated', 'treatment' => 'zero_rated', 'is_default' => 0]);
        foreach ([$vat, $nhil, $getf] as $c) {
            DB::exec('INSERT INTO tax_class_components (shop_id, tax_class_id, tax_component_id) VALUES (:s, :c, :t)', ['s' => $shopId, 'c' => $std, 't' => $c]);
        }
        DB::insert('categories', ['shop_id' => $shopId, 'name' => 'General', 'sort_order' => 1]);
        // What the shop sells: suggested units, product fields and categories (beads, pharmacy, hardware ...).
        CatalogSetup::applyType($shopId, (string) ($in['business_type'] ?? 'general'), $userId);

        // Subscription: free trial (platform trial_days) or awaiting the first payment.
        $plan = DB::one('SELECT * FROM plans WHERE id = :id AND deleted_at IS NULL', ['id' => (int) $in['plan_id']]);
        if ($plan === null) {
            throw ValidationException::field('plan', 'Choose a plan.');
        }
        $trialDays = (int) Settings::platform('trial_days', 14);
        $grace = (int) Settings::platform('default_grace_days', 3);
        $subStatus = $trialDays > 0 ? 'trial' : 'pending_payment';
        $trialEnds = $trialDays > 0 ? Clock::plus($trialDays * 86400) : null;
        $subId = DB::insert('subscriptions', [
            'shop_id' => $shopId, 'plan_id' => (int) $plan['id'], 'billing_cycle' => $in['billing_cycle'] ?? 'monthly', 'status' => $subStatus,
            'trial_ends_at' => $trialEnds, 'current_period_start' => $trialDays > 0 ? $now : null, 'current_period_end' => $trialEnds,
            'grace_ends_at' => $trialEnds !== null ? Clock::plus(($trialDays + $grace) * 86400) : null, 'auto_renew' => 0,
        ]);
        DB::insert('subscription_events', ['shop_id' => $shopId, 'subscription_id' => $subId, 'to_status' => $subStatus, 'plan_id' => (int) $plan['id'],
            'period_end' => $trialEnds, 'reason' => $actorType === 'system' ? 'Self sign-up' : 'Created by platform admin', 'actor_type' => $actorType, 'actor_id' => $actorId]);

        AuditService::logAs($actorType === 'platform_admin' ? 'platform_admin' : 'user', $actorType === 'platform_admin' ? $actorId : $userId, $shopId,
            'shop.registered', 'shop', $shopId, null, ['slug' => $slug, 'plan' => $plan['code'], 'subscription' => $subStatus]);
        return ['shop_id' => $shopId, 'user_id' => $userId, 'slug' => $slug, 'subscription_status' => $subStatus, 'trial_ends_at' => $trialEnds,
            'shop_status' => $status, 'plan' => $plan['code'], 'sku_prefix' => $prefix];
    }
}
