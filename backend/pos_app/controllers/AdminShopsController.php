<?php
/** Super Admin: list, inspect, approve, suspend, reactivate, extend and re-plan shops. Every action is audited. */

declare(strict_types=1);

final class AdminShopsController extends Controller
{
    private function shop(int $id): array
    {
        $s = DB::one('SELECT * FROM shops WHERE id = :id', ['id' => $id]);
        if ($s === null) {
            throw new NotFoundException('Shop not found');
        }
        return $s;
    }

    private function present(array $s, bool $detail = false): array
    {
        $id = (int) $s['id'];
        $sub = DB::one('SELECT s.*, p.name plan_name, p.code plan_code FROM subscriptions s JOIN plans p ON p.id = s.plan_id WHERE s.shop_id = :s', ['s' => $id]);
        $owner = $s['owner_user_id'] ? DB::one('SELECT id, name, email, phone, last_login_at FROM users WHERE id = :id', ['id' => (int) $s['owner_user_id']]) : null;
        $out = [
            'id' => $id, 'slug' => $s['slug'], 'name' => $s['name'], 'email' => $s['email'], 'phone' => $s['phone'], 'city' => $s['city'], 'region' => $s['region'],
            'status' => $s['status'], 'logo_url' => $s['logo_path'], 'brand_color' => $s['brand_color'],
            'created_at' => Clock::iso($s['created_at']), 'approved_at' => Clock::iso($s['approved_at']),
            'suspended_at' => Clock::iso($s['suspended_at']), 'suspended_reason' => $s['suspended_reason'],
            'owner' => $owner ? ['id' => (int) $owner['id'], 'name' => $owner['name'], 'email' => $owner['email'], 'phone' => $owner['phone'],
                'last_login_at' => Clock::iso($owner['last_login_at'])] : null,
            'subscription' => $sub ? [
                'id' => (int) $sub['id'], 'plan_id' => (int) $sub['plan_id'], 'plan' => $sub['plan_name'], 'plan_code' => $sub['plan_code'],
                'status' => $sub['status'], 'effective_status' => SubscriptionState::effective($sub), 'billing_cycle' => $sub['billing_cycle'],
                'trial_ends_at' => Clock::iso($sub['trial_ends_at']), 'current_period_end' => Clock::iso($sub['current_period_end']),
                'grace_ends_at' => Clock::iso($sub['grace_ends_at']), 'days_left' => SubscriptionState::daysLeft($sub),
            ] : null,
        ];
        if ($detail) {
            $out['usage'] = $sub ? PlanLimitMiddleware::usage($id, (int) $sub['plan_id']) : null;
            $since = Clock::plus(-30 * 86400);
            $out['stats'] = [
                'products'         => (int) DB::value('SELECT COUNT(*) FROM products WHERE shop_id = :s AND deleted_at IS NULL', ['s' => $id]),
                'sales_30d'        => Money::toPesewas((string) DB::value("SELECT COALESCE(SUM(CASE WHEN sale_type = 'sale' THEN total ELSE -ABS(total) END),0) FROM sales WHERE shop_id = :s AND created_at >= :d",
                    ['s' => $id, 'd' => $since])),
                'transactions_30d' => (int) DB::value("SELECT COUNT(*) FROM sales WHERE shop_id = :s AND sale_type = 'sale' AND created_at >= :d", ['s' => $id, 'd' => $since]),
                'devices'          => (int) DB::value("SELECT COUNT(*) FROM devices WHERE shop_id = :s AND status = 'active'", ['s' => $id]),
                'active_sign_ins'  => (int) DB::value('SELECT COUNT(*) FROM auth_grants WHERE shop_id = :s AND revoked_at IS NULL AND absolute_expires_at > :n', ['s' => $id, 'n' => Clock::now()]),
            ];
            $out['locations'] = array_map(static fn (array $l): array => ['id' => (int) $l['id'], 'type' => $l['type'], 'name' => $l['name'], 'code' => $l['code'], 'is_active' => (bool) $l['is_active']],
                DB::all('SELECT id, type, name, code, is_active FROM locations WHERE shop_id = :s AND deleted_at IS NULL ORDER BY type, name', ['s' => $id]));
            $out['payments'] = array_map(static fn (array $p): array => [
                'id' => (int) $p['id'], 'reference' => $p['reference'], 'gateway' => $p['gateway'], 'amount' => Money::toPesewas((string) $p['amount']),
                'status' => $p['status'], 'billing_cycle' => $p['billing_cycle'], 'paid_at' => Clock::iso($p['paid_at']), 'created_at' => Clock::iso($p['created_at']),
            ], DB::all('SELECT * FROM payments WHERE shop_id = :s ORDER BY id DESC LIMIT 20', ['s' => $id]));
            $out['events'] = array_map(static fn (array $e): array => [
                'from' => $e['from_status'], 'to' => $e['to_status'], 'reason' => $e['reason'], 'actor_type' => $e['actor_type'], 'at' => Clock::iso($e['created_at']),
            ], DB::all('SELECT * FROM subscription_events WHERE shop_id = :s ORDER BY id DESC LIMIT 30', ['s' => $id]));
        }
        return $out;
    }

    public function index(Request $req): Response
    {
        $page = max(1, (int) ($req->queryInt('page') ?? 1));
        $per = min(100, max(1, (int) ($req->queryInt('per_page') ?? 25)));
        $where = 'WHERE 1=1';
        $params = [];
        if (($q = $req->query('q')) && is_string($q)) {
            $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
            $where .= ' AND (s.name LIKE :q OR s.slug LIKE :q2 OR s.email LIKE :q3 OR s.phone LIKE :q4)';
            $params += ['q' => $like, 'q2' => $like, 'q3' => $like, 'q4' => $like];
        }
        if (($st = $req->query('status')) && in_array($st, ['pending', 'active', 'suspended', 'closed'], true)) {
            $where .= ' AND s.status = :st';
            $params['st'] = $st;
        }
        if (($ss = $req->query('subscription')) && in_array($ss, ['trial', 'pending_payment', 'active', 'grace', 'expired', 'suspended', 'cancelled'], true)) {
            $where .= ' AND sub.status = :ss';
            $params['ss'] = $ss;
        }
        $from = "FROM shops s LEFT JOIN subscriptions sub ON sub.shop_id = s.id $where";
        $total = (int) DB::value("SELECT COUNT(*) $from", $params);
        $rows = DB::all("SELECT s.* $from ORDER BY s.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $params);
        return Response::paginated(array_map(fn (array $s): array => $this->present($s), $rows), $page, $per, $total);
    }


    /** Create a shop on behalf of a customer (phone/walk-in sign-ups). The owner gets an e-mail with sign-in details. */
    public function store(Request $req): Response
    {
        $in = $this->validate($req, [
            'shop_name'     => 'required|string|min:2|max:150',
            'slug'          => 'nullable|slug|max:50',
            'owner_name'    => 'required|string|min:2|max:150',
            'email'         => 'required|email|max:190',
            'phone'         => 'required|phone',
            'password'      => 'required|string|min:10|max:200',
            'plan_id'       => 'required|id',
            'billing_cycle' => 'nullable|string|in:monthly,annual',
            'city'          => 'nullable|string|max:80',
            'region'        => 'nullable|string|max:80',
            'branch_name'   => 'nullable|string|max:150',
            'tin'           => 'nullable|string|max:20',
        ]);
        PasswordPolicy::assertPassword($in['password'], ['email' => $in['email'], 'name' => $in['owner_name']]);
        if (DB::value('SELECT id FROM plans WHERE id = :id AND deleted_at IS NULL', ['id' => (int) $in['plan_id']]) === null) {
            throw ValidationException::field('plan_id', 'Choose one of the plans.');
        }
        if ($in['slug'] !== null && DB::value('SELECT id FROM shops WHERE slug = :s', ['s' => $in['slug']]) !== null) {
            throw ValidationException::field('slug', 'This shop address is taken.');
        }
        $adminId = $this->ctx($req)->adminId;
        $r = DB::transaction(function () use ($in, $adminId, $req): array {
            $r = ShopProvisioner::create($in, 'platform_admin', $adminId);
            AuditService::logAs('platform_admin', $adminId, null, 'shop.created_by_admin', 'shop', $r['shop_id'], null, ['slug' => $r['slug'], 'plan' => $r['plan']], null);
            return $r;
        });
        $base = rtrim((string) Config::get('app.url', ''), '/');
        Mailer::send($in['email'], 'Your SaaS POS shop is ready — ' . $in['shop_name'],
            "Hello {$in['owner_name']},\n\nA shop has been opened for you. Sign in at $base/login?shop={$r['slug']} with this e-mail.\n"
            . "Your staff number is {$r['sku_prefix']}-S001. Change your password and set up two-step sign-in on first login.\n\nThank you.");
        $req->attributes['resource'] = ['shop', $r['shop_id']];
        return Response::created($this->present($this->shop($r['shop_id']), true), 'Shop created');
    }
    public function show(Request $req): Response
    {
        return $this->ok($this->present($this->shop($req->paramInt('id')), true));
    }

    /** Written to the shop's chain (the owner sees it) and the platform chain. */
    private function audit(Request $req, int $shopId, string $action, ?array $old, ?array $new, ?string $reason): void
    {
        $adminId = $this->ctx($req)->adminId;
        AuditService::logAs('platform_admin', $adminId, $shopId, $action, 'shop', $shopId, $old, $new, $reason);
        AuditService::logAs('platform_admin', $adminId, null, $action, 'shop', $shopId, $old, $new, $reason);
    }

    private function subEvent(Request $req, array $sub, string $to, ?string $reason, ?int $planId = null, ?string $periodEnd = null): void
    {
        DB::insert('subscription_events', [
            'shop_id' => (int) $sub['shop_id'], 'subscription_id' => (int) $sub['id'], 'from_status' => $sub['status'], 'to_status' => $to,
            'plan_id' => $planId ?? (int) $sub['plan_id'], 'period_end' => $periodEnd ?? $sub['current_period_end'], 'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
            'actor_type' => 'platform_admin', 'actor_id' => $this->ctx($req)->adminId,
        ]);
    }

    private function notifyOwner(array $shop, string $type, string $title, ?string $body): void
    {
        if ($shop['owner_user_id']) {
            NotificationService::toUsers((int) $shop['id'], [(int) $shop['owner_user_id']], $type, $title, $body, 'shop', (int) $shop['id'], '/settings', $type . ':' . Clock::ts());
        }
    }

    public function approve(Request $req): Response
    {
        $id = $req->paramInt('id');
        $shop = $this->shop($id);
        DB::transaction(function () use ($req, $id, $shop): void {
            $n = DB::exec("UPDATE shops SET status = 'active', approved_at = :n, row_version = row_version + 1 WHERE id = :id AND status = 'pending'", ['n' => Clock::now(), 'id' => $id]);
            if ($n === 0) {
                throw new ConflictException('Only pending shops can be approved.', 'STATE_CONFLICT');
            }
            $this->audit($req, $id, 'shop.approved', ['status' => 'pending'], ['status' => 'active'], null);
            $this->notifyOwner($shop, 'shop.approved', 'Your shop has been approved', 'You can now use every feature of your plan.');
        });
        return $this->ok($this->present($this->shop($id), true), 'Shop approved');
    }

    public function suspend(Request $req): Response
    {
        $id = $req->paramInt('id');
        $shop = $this->shop($id);
        $in = $this->validate($req, ['reason' => 'required|string|min:3|max:255']);
        $revoked = DB::transaction(function () use ($req, $id, $in, $shop): int {
            $n = DB::exec("UPDATE shops SET status = 'suspended', suspended_at = :n, suspended_reason = :r, row_version = row_version + 1 WHERE id = :id AND status IN ('active','pending')",
                ['n' => Clock::now(), 'r' => $in['reason'], 'id' => $id]);
            if ($n === 0) {
                throw new ConflictException('This shop is not active.', 'STATE_CONFLICT');
            }
            $revoked = TokenService::revokeShopGrants($id, null, 'shop_suspended');
            $this->audit($req, $id, 'shop.suspended', ['status' => $shop['status']], ['status' => 'suspended', 'grants_revoked' => $revoked], $in['reason']);
            return $revoked;
        });
        return $this->ok($this->present($this->shop($id), true) + ['grants_revoked' => $revoked], 'Shop suspended; everyone was signed out');
    }

    public function reactivate(Request $req): Response
    {
        $id = $req->paramInt('id');
        $in = $this->validate($req, ['reason' => 'nullable|string|max:255']);
        $shop = $this->shop($id);
        DB::transaction(function () use ($req, $id, $in, $shop): void {
            $n = DB::exec("UPDATE shops SET status = 'active', suspended_at = NULL, suspended_reason = NULL, row_version = row_version + 1 WHERE id = :id AND status IN ('suspended','closed')", ['id' => $id]);
            if ($n === 0) {
                throw new ConflictException('This shop is not suspended.', 'STATE_CONFLICT');
            }
            $this->audit($req, $id, 'shop.reactivated', ['status' => $shop['status']], ['status' => 'active'], $in['reason']);
            $this->notifyOwner($shop, 'shop.reactivated', 'Your shop has been reactivated', $in['reason']);
        });
        return $this->ok($this->present($this->shop($id), true), 'Shop reactivated');
    }

    /** Manual extension (e.g. paid by bank transfer): adds days to the current period (or trial) and makes it usable. */
    public function extend(Request $req): Response
    {
        $id = $req->paramInt('id');
        $shop = $this->shop($id);
        $in = $this->validate($req, ['days' => 'required|integer|min:1|max:730', 'reason' => 'required|string|min:3|max:255']);
        DB::transaction(function () use ($req, $id, $in, $shop): void {
            $sub = DB::one('SELECT * FROM subscriptions WHERE shop_id = :s FOR UPDATE', ['s' => $id]);
            if ($sub === null) {
                throw new NotFoundException('This shop has no subscription');
            }
            $isTrial = $sub['status'] === 'trial';
            $base = $isTrial ? $sub['trial_ends_at'] : $sub['current_period_end'];
            $baseTs = $base !== null && Clock::isFuture($base) ? (int) Clock::toTs($base) : Clock::ts();
            $end = gmdate('Y-m-d H:i:s', $baseTs + (int) $in['days'] * 86400);
            $newStatus = $isTrial ? 'trial' : 'active';
            if ($newStatus !== $sub['status']) {
                StateMachine::assert('subscriptions', $sub['status'], $newStatus);
            }
            $fields = $isTrial
                ? ['trial_ends_at' => $end]
                : ['status' => 'active', 'current_period_start' => $sub['current_period_start'] ?? Clock::now(), 'current_period_end' => $end, 'grace_ends_at' => null];
            $params = DB::prefixKeys($fields, 'f_') + ['id' => (int) $sub['id'], 'v' => (int) $sub['row_version']];
            $n = DB::exec('UPDATE subscriptions SET ' . DB::setClause($fields, 'f_') . ', row_version = row_version + 1 WHERE id = :id AND row_version = :v', $params);
            if ($n === 0) {
                throw new ConflictException('The subscription changed. Reload and try again.', 'CONFLICT');
            }
            $this->subEvent($req, $sub, $newStatus, 'Manual extension +' . $in['days'] . ' days: ' . $in['reason'], null, $end);
            $this->audit($req, $id, 'subscription.extended', ['status' => $sub['status'], 'ends' => $base], ['status' => $newStatus, 'ends' => $end, 'days' => $in['days']], $in['reason']);
            $this->notifyOwner($shop, 'subscription.extended', 'Your subscription was extended by ' . $in['days'] . ' days', 'New end date: ' . substr($end, 0, 10));
        });
        return $this->ok($this->present($this->shop($id), true), 'Subscription extended');
    }

    public function changePlan(Request $req): Response
    {
        $id = $req->paramInt('id');
        $shop = $this->shop($id);
        $in = $this->validate($req, ['plan_id' => 'required|id', 'billing_cycle' => 'nullable|string|in:monthly,annual', 'reason' => 'required|string|min:3|max:255', 'force' => 'nullable|boolean']);
        $plan = DB::one('SELECT * FROM plans WHERE id = :id AND deleted_at IS NULL', ['id' => $in['plan_id']]);
        if ($plan === null) {
            throw ValidationException::field('plan_id', 'Pick an existing plan.');
        }
        $usage = PlanLimitMiddleware::usage($id, (int) $plan['id']);
        $over = array_filter($usage, static fn (array $u): bool => $u['max'] !== null && $u['used'] > $u['max']);
        if ($over && empty($in['force'])) {
            throw new ConflictException('This shop uses more than the new plan allows. Confirm to change anyway (they cannot add more until they are under the limit).',
                'PLAN_TOO_SMALL', ['over' => $over]);
        }
        DB::transaction(function () use ($req, $id, $in, $plan, $shop): void {
            $sub = DB::one('SELECT * FROM subscriptions WHERE shop_id = :s FOR UPDATE', ['s' => $id]);
            if ($sub === null) {
                throw new NotFoundException('This shop has no subscription');
            }
            $old = DB::value('SELECT name FROM plans WHERE id = :id', ['id' => (int) $sub['plan_id']]);
            DB::exec('UPDATE subscriptions SET plan_id = :p, billing_cycle = :c, row_version = row_version + 1 WHERE id = :id',
                ['p' => (int) $plan['id'], 'c' => $in['billing_cycle'] ?? $sub['billing_cycle'], 'id' => (int) $sub['id']]);
            $this->subEvent($req, $sub, $sub['status'], 'Plan changed to ' . $plan['name'] . ': ' . $in['reason'], (int) $plan['id']);
            $this->audit($req, $id, 'subscription.plan_changed', ['plan' => $old], ['plan' => $plan['name'], 'billing_cycle' => $in['billing_cycle'] ?? $sub['billing_cycle']], $in['reason']);
            $this->notifyOwner($shop, 'subscription.plan_changed', 'Your plan is now ' . $plan['name'], $in['reason']);
        });
        return $this->ok($this->present($this->shop($id), true), 'Plan changed');
    }

    public function revokeGrants(Request $req): Response
    {
        $id = $req->paramInt('id');
        $this->shop($id);
        $in = $this->validate($req, ['reason' => 'required|string|min:3|max:255']);
        $n = DB::transaction(function () use ($req, $id, $in): int {
            $n = TokenService::revokeShopGrants($id, null, 'admin_revoke');
            $this->audit($req, $id, 'shop.grants_revoked', null, ['grants_revoked' => $n], $in['reason']);
            return $n;
        });
        return $this->ok(['grants_revoked' => $n], "Signed out $n session(s)");
    }
}
