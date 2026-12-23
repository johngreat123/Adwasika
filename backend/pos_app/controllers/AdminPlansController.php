<?php
/** Super Admin plan CRUD: prices, limits and feature flags (plan_features). */

declare(strict_types=1);

final class AdminPlansController extends Controller
{
    public const FEATURES = ['offline_pos', 'sms', 'multi_warehouse', 'transfers', 'api_access', 'audit_log_export', 'loyalty',
                             'purchasing', 'reconciliation', 'customer_display'];

    private function present(array $p): array
    {
        $features = [];
        foreach (DB::all('SELECT feature_key, enabled, limit_value FROM plan_features WHERE plan_id = :p ORDER BY feature_key', ['p' => (int) $p['id']]) as $f) {
            $features[$f['feature_key']] = ['enabled' => (bool) $f['enabled'], 'limit' => $f['limit_value'] !== null ? (int) $f['limit_value'] : null];
        }
        $monthly = Money::toPesewas((string) $p['price_monthly']);
        return [
            'id' => (int) $p['id'], 'code' => $p['code'], 'name' => $p['name'], 'description' => $p['description'],
            'price_monthly' => $monthly, 'annual_free_months' => (int) $p['annual_free_months'],
            'price_annual' => $monthly * (12 - (int) $p['annual_free_months']),
            'max_branches' => $p['max_branches'] !== null ? (int) $p['max_branches'] : null,
            'max_warehouses' => $p['max_warehouses'] !== null ? (int) $p['max_warehouses'] : null,
            'max_users' => $p['max_users'] !== null ? (int) $p['max_users'] : null,
            'is_public' => (bool) $p['is_public'], 'sort_order' => (int) $p['sort_order'], 'features' => $features,
            'shops' => (int) DB::value("SELECT COUNT(*) FROM subscriptions WHERE plan_id = :p AND status IN ('trial','pending_payment','active','grace')", ['p' => (int) $p['id']]),
            'row_version' => (int) $p['row_version'],
        ];
    }

    private function rules(bool $create): array
    {
        $r = [
            'code' => 'string|max:32|regex:/^[a-z0-9_]{2,32}$/', 'name' => 'string|min:2|max:64', 'description' => 'nullable|string|max:255',
            'price_monthly' => 'money', 'annual_free_months' => 'integer|min:0|max:6',
            'max_branches' => 'nullable|integer|min:1|max:100000', 'max_warehouses' => 'nullable|integer|min:1|max:100000', 'max_users' => 'nullable|integer|min:1|max:100000',
            'is_public' => 'boolean', 'sort_order' => 'integer|min:0|max:1000', 'features' => 'array',
        ];
        foreach ($r as $k => $v) {
            $r[$k] = ($create && in_array($k, ['code', 'name', 'price_monthly'], true) ? 'required|' : 'sometimes|') . $v;
        }
        return $r;
    }

    private function saveFeatures(int $planId, array $features): void
    {
        foreach ($features as $key => $f) {
            if (!in_array($key, self::FEATURES, true)) {
                throw ValidationException::field('features.' . $key, 'Unknown feature.');
            }
            $f = is_array($f) ? $f : ['enabled' => (bool) $f];
            $enabled = !empty($f['enabled']);
            $limit = isset($f['limit']) && $f['limit'] !== null && $f['limit'] !== '' ? (int) $f['limit'] : null;
            if ($limit !== null && $limit < 0) {
                throw ValidationException::field('features.' . $key . '.limit', 'Must not be negative.');
            }
            DB::exec('DELETE FROM plan_features WHERE plan_id = :p AND feature_key = :k', ['p' => $planId, 'k' => $key]);
            DB::insert('plan_features', ['plan_id' => $planId, 'feature_key' => $key, 'enabled' => $enabled ? 1 : 0, 'limit_value' => $limit]);
        }
    }

    public function index(Request $req): Response
    {
        return $this->ok(['plans' => array_map(fn (array $p): array => $this->present($p),
            DB::all('SELECT * FROM plans WHERE deleted_at IS NULL ORDER BY sort_order, price_monthly')), 'feature_keys' => self::FEATURES]);
    }

    public function store(Request $req): Response
    {
        $in = $this->validate($req, $this->rules(true));
        $adminId = $this->ctx($req)->adminId;
        $id = DB::transaction(function () use ($in, $adminId): int {
            try {
                $id = DB::insert('plans', [
                    'code' => $in['code'], 'name' => $in['name'], 'description' => $in['description'] ?? null, 'price_monthly' => $in['price_monthly'],
                    'annual_free_months' => $in['annual_free_months'] ?? 2, 'max_branches' => $in['max_branches'] ?? null,
                    'max_warehouses' => $in['max_warehouses'] ?? null, 'max_users' => $in['max_users'] ?? null,
                    'is_public' => ($in['is_public'] ?? true) ? 1 : 0, 'sort_order' => $in['sort_order'] ?? 0,
                ]);
            } catch (PDOException $e) {
                if (DB::isDuplicateKey($e)) {
                    throw ValidationException::field('code', 'A plan with this code already exists.');
                }
                throw $e;
            }
            $this->saveFeatures($id, $in['features'] ?? []);
            AuditService::logAs('platform_admin', $adminId, null, 'plan.created', 'plan', $id, null, ['code' => $in['code'], 'price_monthly' => $in['price_monthly']]);
            return $id;
        });
        return $this->created($req, $this->present(DB::one('SELECT * FROM plans WHERE id = :id', ['id' => $id])), 'plan', $id, 'Plan created');
    }

    public function update(Request $req): Response
    {
        $id = $req->paramInt('id');
        $old = DB::one('SELECT * FROM plans WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
        if ($old === null) {
            throw new NotFoundException('Plan not found');
        }
        $in = $this->validate($req, $this->rules(false));
        $adminId = $this->ctx($req)->adminId;
        DB::transaction(function () use ($id, $in, $old, $adminId, $req): void {
            $features = $in['features'] ?? null;
            unset($in['features']);
            if (isset($in['is_public'])) {
                $in['is_public'] = $in['is_public'] ? 1 : 0;
            }
            if ($in) {
                $params = DB::prefixKeys($in, 'f_') + ['id' => $id];
                $sql = 'UPDATE plans SET ' . DB::setClause($in, 'f_') . ', row_version = row_version + 1 WHERE id = :id';
                if (($v = $req->ifMatchVersion()) !== null) {
                    $sql .= ' AND row_version = :v';
                    $params['v'] = $v;
                }
                try {
                    if (DB::exec($sql, $params) === 0 && $v !== null) {
                        throw new ConflictException('Someone else changed this plan. Reload and try again.', 'CONFLICT');
                    }
                } catch (PDOException $e) {
                    if (DB::isDuplicateKey($e)) {
                        throw ValidationException::field('code', 'A plan with this code already exists.');
                    }
                    throw $e;
                }
            }
            if ($features !== null) {
                $this->saveFeatures($id, $features);
            }
            AuditService::logAs('platform_admin', $adminId, null, 'plan.updated', 'plan', $id, $old, DB::one('SELECT * FROM plans WHERE id = :id', ['id' => $id]));
        });
        return $this->ok($this->present(DB::one('SELECT * FROM plans WHERE id = :id', ['id' => $id])), 'Plan saved');
    }

    public function destroy(Request $req): Response
    {
        $id = $req->paramInt('id');
        $plan = DB::one('SELECT * FROM plans WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
        if ($plan === null) {
            throw new NotFoundException('Plan not found');
        }
        $n = (int) DB::value("SELECT COUNT(*) FROM subscriptions WHERE plan_id = :p AND status NOT IN ('cancelled','expired')", ['p' => $id]);
        if ($n > 0) {
            throw new ConflictException("$n shop(s) are on this plan. Move them first, or hide the plan (is_public = false).", 'PLAN_IN_USE');
        }
        $adminId = $this->ctx($req)->adminId;
        DB::transaction(static function () use ($id, $plan, $adminId): void {
            DB::exec("UPDATE plans SET deleted_at = :n, is_public = 0, code = CONCAT(LEFT(code, 20), '_del', id) WHERE id = :id", ['n' => Clock::now(), 'id' => $id]);
            AuditService::logAs('platform_admin', $adminId, null, 'plan.deleted', 'plan', $id, ['code' => $plan['code'], 'name' => $plan['name']], null);
        });
        return $this->ok(null, 'Plan deleted');
    }
}
