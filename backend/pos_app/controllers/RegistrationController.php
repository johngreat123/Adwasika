<?php
/**
 * POST /v1/public/register — self sign-up for a new shop (subscription SaaS).
 * Creates the shop, owner, first branch + main warehouse, roles, Ghana tax set-up and a
 * free trial (or "awaiting payment" when the platform has trials switched off).
 * The owner then signs in at /login?shop=<slug> and pays under Billing.
 */

declare(strict_types=1);

final class RegistrationController extends Controller
{
    public function register(Request $req): Response
    {
        $in = $this->validate($req, [
            'shop_name'     => 'required|string|min:2|max:150',
            'slug'          => 'nullable|slug|max:50',
            'owner_name'    => 'required|string|min:2|max:150',
            'email'         => 'required|email|max:190',
            'phone'         => 'required|phone',
            'password'      => 'required|string|min:10|max:200',
            'plan'          => 'required|string|max:32',
            'billing_cycle' => 'nullable|string|in:monthly,annual',
            'city'          => 'nullable|string|max:80',
            'region'        => 'nullable|string|max:80',
            'branch_name'   => 'nullable|string|max:150',
            'tin'           => 'nullable|string|max:20',
            'business_type' => 'nullable|string|in:' . implode(',', CatalogSetup::typeKeys()),
            'accept_terms'  => 'required|boolean',
        ]);
        if ($in['accept_terms'] !== true) {
            throw ValidationException::field('accept_terms', 'Please accept the terms to continue.');
        }
        PasswordPolicy::assertPassword($in['password'], ['email' => $in['email'], 'name' => $in['owner_name']]);
        $plan = DB::one('SELECT id, code FROM plans WHERE (code = :c OR id = :id) AND is_public = 1 AND deleted_at IS NULL',
            ['c' => strtolower($in['plan']), 'id' => ctype_digit($in['plan']) ? (int) $in['plan'] : 0]);
        if ($plan === null) {
            throw ValidationException::field('plan', 'Choose one of the plans.');
        }
        if ($in['slug'] !== null && DB::value('SELECT id FROM shops WHERE slug = :s', ['s' => $in['slug']]) !== null) {
            throw ValidationException::field('slug', 'This shop address is taken. Try another.');
        }
        if ((int) DB::value("SELECT COUNT(*) FROM shops s JOIN users u ON u.id = s.owner_user_id WHERE u.email = :e AND s.created_at > :d",
                ['e' => $in['email'], 'd' => Clock::plus(-86400)]) >= 3) {
            throw new RateLimitException(3600, 'Too many shops registered with this e-mail today.', 'SIGNUP_LIMIT');
        }
        $r = DB::transaction(fn (): array => ShopProvisioner::create($in + ['plan_id' => (int) $plan['id']]));
        $base = rtrim((string) Config::get('app.url', ''), '/');
        Mailer::send($in['email'], 'Welcome to SaaS POS — ' . $in['shop_name'],
            "Hello {$in['owner_name']},\n\nYour shop is ready. Sign in at $base/login?shop={$r['slug']} with your e-mail and password.\n"
            . ($r['subscription_status'] === 'trial' ? "Your free trial ends on " . substr((string) $r['trial_ends_at'], 0, 10) . ".\n" : "Choose a plan and pay to start selling.\n")
            . "\nThank you.");
        $req->attributes['resource'] = ['shop', $r['shop_id']];
        return Response::created([
            'shop' => ['id' => $r['shop_id'], 'slug' => $r['slug'], 'status' => $r['shop_status']],
            'subscription' => ['status' => $r['subscription_status'], 'trial_ends_at' => Clock::iso($r['trial_ends_at']), 'plan' => $r['plan']],
            'login_url' => '/login?shop=' . $r['slug'],
            'staff_no' => $r['sku_prefix'] . '-S001',
        ], $r['shop_status'] === 'pending' ? 'Shop registered. We will approve it shortly.' : 'Shop registered. Sign in to get started.');
    }
}
