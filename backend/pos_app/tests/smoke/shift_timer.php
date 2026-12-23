<?php
/**
 * Shift times: templates, assignment, countdown window, server refusal after the time is over,
 * manager extension (direct and by PIN override on the till), time-up report, close.
 *
 *   php tests/smoke/shift_timer.php [api-base]
 *
 * Uses the Tema cashier (MEL-S007) and the Tema manager (MEL-S006). Restores the shop's shift
 * settings and the cashier's assignment at the end.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';
$shop = 'melcom-demo';
$shopId = (int) DB::value('SELECT id FROM shops WHERE slug = :s', ['s' => $shop]);
if ($shopId === 0) {
    fwrite(STDERR, "Demo shop $shop not found.\n");
    exit(2);
}
DB::exec("DELETE FROM rate_limits WHERE bucket LIKE 'login%' OR bucket = 'fail:login'");

function login(string $base, string $shop, string $email): ApiClient
{
    $c = new ApiClient($base);
    $r = $c->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => $email, 'password' => 'Password@123', 'device' => $c->device()]);
    $d = $r['body']['data'] ?? [];
    Smoke::check("login $email", isset($d['access_token']), $r['raw']);
    $c->token = $d['access_token'] ?? null;
    return $c;
}

// ---------------------------------------------------------------- unit: windows
echo "== windows\n";
$at = static fn (string $hm): int => (int) strtotime('2026-12-22 ' . $hm . ':00 UTC');
$morning = ['key' => 'morning', 'name' => 'Morning', 'start' => '07:00', 'end' => '15:00'];
$night = ['key' => 'night', 'name' => 'Night', 'start' => '22:00', 'end' => '06:00'];
$w = ShiftSchedule::window($shopId, $morning, $at('10:30'));
Smoke::check('morning at 10:30 runs 07:00-15:00', !$w['ended'] && gmdate('H:i', $w['start']) === '07:00' && gmdate('H:i', $w['end']) === '15:00', $w);
$w = ShiftSchedule::window($shopId, $morning, $at('06:30'));
Smoke::check('morning at 06:30 is upcoming today', !$w['ended'] && gmdate('Y-m-d H:i', $w['start']) === '2026-12-22 07:00', $w);
$w = ShiftSchedule::window($shopId, $morning, $at('16:00'));
Smoke::check('morning at 16:00 has ended', $w['ended'], $w);
$w = ShiftSchedule::window($shopId, $night, $at('02:00'));
Smoke::check('night at 02:00 began last night', !$w['ended'] && gmdate('Y-m-d H:i', $w['start']) === '2026-12-21 22:00' && gmdate('Y-m-d H:i', $w['end']) === '2026-12-22 06:00', $w);
$w = ShiftSchedule::window($shopId, $night, $at('23:00'));
Smoke::check('night at 23:00 ends tomorrow 06:00', !$w['ended'] && gmdate('Y-m-d H:i', $w['end']) === '2026-12-23 06:00', $w);
try {
    ShiftSchedule::cleanTemplates([['name' => 'X', 'start' => '7am', 'end' => '15:00']]);
    Smoke::check('bad template refused', false);
} catch (InvalidArgumentException) {
    Smoke::check('bad template refused', true);
}

// ---------------------------------------------------------------- settings + assignment
echo "== settings\n";
$manager = login($base, $shop, 'tema.manager@melcomdemo.test');
$cashier = login($base, $shop, 'tema.cashier@melcomdemo.test');
$cashierId = (int) DB::value("SELECT id FROM users WHERE shop_id = :s AND email = 'tema.cashier@melcomdemo.test'", ['s' => $shopId]);
$L = (int) DB::value("SELECT location_id FROM user_locations WHERE shop_id = :s AND user_id = :u AND is_primary = 1", ['s' => $shopId, 'u' => $cashierId]);
$origSettings = DB::all("SELECT setting_key, setting_value FROM settings WHERE shop_id = :s AND setting_key IN ('shift_templates', 'shift_timer')", ['s' => $shopId]);
$origAssign = DB::value('SELECT shift_template FROM users WHERE id = :u', ['u' => $cashierId]);

// A shift that is running now (started an hour ago, ends in three hours) and one that ended.
$now = Clock::ts();
$runStart = gmdate('H:i', $now - 3600);
$runEnd = gmdate('H:i', $now + 3 * 3600);
$doneStart = gmdate('H:i', $now - 6 * 3600);
$doneEnd = gmdate('H:i', $now - 2 * 3600);
$tpls = [
    ['key' => 'current', 'name' => 'Current', 'start' => $runStart, 'end' => $runEnd],
    ['key' => 'earlier', 'name' => 'Earlier', 'start' => $doneStart, 'end' => $doneEnd],
];
// Settings need settings.manage (shop owner, who signs in with two-factor): write them as a fixture.
$r = $manager->call('PATCH', '/v1/settings', ['settings' => ['shift_templates' => $tpls]]);
Smoke::status('branch manager cannot change shift times', $r, 403);
Settings::set($shopId, 'shift_templates', ShiftSchedule::cleanTemplates($tpls), null);
Settings::set($shopId, 'shift_timer', ['enabled' => true, 'auto_logout' => true, 'warn_minutes' => 15, 'grace_minutes' => 5, 'require_shift_time' => true, 'early_minutes' => 60], null);
Settings::forget($shopId);
Smoke::check('templates stored as a list', count(ShiftSchedule::templates($shopId)) === 2 && ShiftSchedule::template($shopId, 'current') !== null);

$r = $manager->call('PATCH', "/v1/users/$cashierId", ['shift_template' => 'nope']);
Smoke::status('unknown shift for staff refused', $r, 422);
$r = $manager->call('PATCH', "/v1/users/$cashierId", ['shift_template' => 'earlier']);
Smoke::check('staff given the Earlier shift', $r['status'] === 200 && ($r['body']['data']['shift_template'] ?? null) === 'earlier', $r['raw']);
$r = $cashier->call('GET', '/v1/auth/me');
Smoke::check('me shows assigned shift and templates', ($r['body']['data']['user']['shift_template'] ?? null) === 'earlier'
    && count($r['body']['data']['settings']['shift_templates'] ?? []) === 2, $r['raw']);

// close any shift left open by an earlier run
foreach (DB::all("SELECT id FROM shifts WHERE shop_id = :s AND user_id = :u AND status = 'open'", ['s' => $shopId, 'u' => $cashierId]) as $o) {
    $manager->call('POST', "/v1/shifts/{$o['id']}/close", ['counted_cash' => '0.00', 'notes' => 'Closed before shift-time check'], ['idem' => Uuid::v4()]);
}

echo "== open\n";
$open = static fn (ApiClient $c, ?string $tpl) => $c->call('POST', '/v1/shifts/open', ['location_id' => $L, 'opening_float' => '100.00', 'client_uuid' => Uuid::v4()]
    + ($tpl !== null ? ['shift_template' => $tpl] : []), ['idem' => Uuid::v4()]);
$r = $open($cashier, null);
Smoke::status('assigned shift already ended → 409', $r, 409, 'SHIFT_TIME_OVER');
$r = $open($cashier, 'current');
Smoke::status('cashier cannot pick another shift than assigned', $r, 422);
$manager->call('PATCH', "/v1/users/$cashierId", ['shift_template' => 'current']);
$r = $open($cashier, null);
Smoke::status('open assigned Current shift', $r, 201);
$shift = $r['body']['data'] ?? [];
$sid = (int) ($shift['id'] ?? 0);
$sch = $shift['schedule'] ?? null;
Smoke::check('schedule returned with countdown', is_array($sch) && $sch['name'] === 'Current' && $sch['remaining_seconds'] > 3 * 3600 - 120
    && $sch['remaining_seconds'] <= 3 * 3600 && $sch['time_over'] === false && $sch['auto_logout'] === true, $sch);

echo "== selling\n";
$p = DB::one('SELECT ps.product_id FROM product_stock ps JOIN products p ON p.id = ps.product_id WHERE ps.shop_id = :s AND ps.location_id = :l AND ps.qty >= 5 AND p.status = \'active\' AND p.deleted_at IS NULL ORDER BY ps.product_id LIMIT 1',
    ['s' => $shopId, 'l' => $L]);
$sale = static fn (): array => ['location_id' => $L, 'client_uuid' => Uuid::v4(), 'items' => [['product_id' => (int) $p['product_id'], 'qty' => '1']],
    'payments' => [['method' => 'cash', 'amount' => '1000.00']]];
$r = $cashier->call('POST', '/v1/sales', $sale(), ['idem' => Uuid::v4()]);
Smoke::status('sale inside shift time', $r, 201);

// The shift time ran out 10 minutes ago (past the 5-minute grace).
DB::exec('UPDATE shifts SET scheduled_end = :e WHERE id = :id', ['e' => gmdate('Y-m-d H:i:s', $now - 600), 'id' => $sid]);
$r = $cashier->call('GET', "/v1/shifts/current?location_id=$L");
Smoke::check('current shift shows time over', ($r['body']['data']['schedule']['time_over'] ?? null) === true && ($r['body']['data']['schedule']['remaining_seconds'] ?? -1) === 0, $r['raw']);
$r = $cashier->call('POST', '/v1/sales', $sale(), ['idem' => Uuid::v4()]);
Smoke::status('online sale after shift time refused', $r, 409, 'SHIFT_TIME_OVER');

// Within grace: ended 2 minutes ago → still allowed to finish the customer.
DB::exec('UPDATE shifts SET scheduled_end = :e WHERE id = :id', ['e' => gmdate('Y-m-d H:i:s', $now - 120), 'id' => $sid]);
$r = $cashier->call('POST', '/v1/sales', $sale(), ['idem' => Uuid::v4()]);
Smoke::status('sale within grace minutes allowed', $r, 201);
DB::exec('UPDATE shifts SET scheduled_end = :e WHERE id = :id', ['e' => gmdate('Y-m-d H:i:s', $now - 600), 'id' => $sid]);

echo "== time up\n";
$r = $cashier->call('POST', "/v1/shifts/$sid/time-up", []);
Smoke::check('time-up recorded', $r['status'] === 200 && ($r['body']['data']['schedule']['time_up_at'] ?? null) !== null, $r['raw']);
Smoke::check('managers notified', (int) DB::value("SELECT COUNT(*) FROM notifications WHERE shop_id = :s AND dedupe_key = :k", ['s' => $shopId, 'k' => 'shift_time_up:' . $sid]) >= 1);

echo "== extend\n";
$r = $cashier->call('POST', "/v1/shifts/$sid/extend", ['minutes' => 30]);
Smoke::status('cashier extend needs manager', $r, 403, 'OVERRIDE_REQUIRED');
$params = $r['body']['data']['params'] ?? null;
Smoke::check('override params returned', $params === ['shift_id' => $sid, 'minutes' => 30], $r['raw']);
$r = $cashier->call('POST', '/v1/auth/override', ['staff_no' => 'MEL-S006', 'pin' => '1470', 'action' => 'shift.extend', 'params' => ['shift_id' => $sid, 'minutes' => 30]]);
$tok = $r['body']['data']['override_token'] ?? null;
Smoke::check('manager approves extension with PIN', $tok !== null, $r['raw']);
$r = $cashier->call('POST', "/v1/shifts/$sid/extend", ['minutes' => 30], ['headers' => ['X-Override-Token: ' . $tok]]);
Smoke::check('extended by 30 minutes from now', $r['status'] === 200 && ($r['body']['data']['schedule']['remaining_seconds'] ?? 0) > 1700
    && ($r['body']['data']['schedule']['extended_minutes'] ?? 0) === 30 && array_key_exists('time_up_at', $r['body']['data']['schedule'] ?? []) && $r['body']['data']['schedule']['time_up_at'] === null, $r['raw']);
$r = $cashier->call('POST', "/v1/shifts/$sid/time-up", []);
Smoke::status('time-up refused while time is left', $r, 409, 'SHIFT_NOT_OVER');
$r = $cashier->call('POST', '/v1/sales', $sale(), ['idem' => Uuid::v4()]);
Smoke::status('selling again after extension', $r, 201);
$r = $manager->call('POST', "/v1/shifts/$sid/extend", ['minutes' => 15]);
Smoke::check('manager extends directly', $r['status'] === 200 && ($r['body']['data']['schedule']['extended_minutes'] ?? 0) === 45, $r['raw']);
$r = $manager->call('POST', "/v1/shifts/$sid/extend", ['minutes' => 7]);
Smoke::status('odd extension length refused', $r, 422);

echo "== close\n";
$r = $cashier->call('POST', "/v1/shifts/$sid/close", ['counted_cash' => '100.00', 'notes' => 'End of shift count'], ['idem' => Uuid::v4()]);
Smoke::status('close shift', $r, 200);
$r = $cashier->call('POST', "/v1/shifts/$sid/extend", ['minutes' => 15]);
Smoke::status('closed shift cannot be extended', $r, 409, 'SHIFT_CLOSED');
Smoke::check('audit has extension and time-up', (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE shop_id = :s AND entity_type = 'shift' AND entity_id = :id AND action IN ('shift.extended', 'shift.time_up')",
    ['s' => $shopId, 'id' => $sid]) >= 3);

// ---------------------------------------------------------------- restore
DB::exec("DELETE FROM settings WHERE shop_id = :s AND setting_key IN ('shift_templates', 'shift_timer')", ['s' => $shopId]);
foreach ($origSettings as $o) {
    DB::exec('INSERT INTO settings (shop_id, setting_key, setting_value) VALUES (:s, :k, :v)', ['s' => $shopId, 'k' => $o['setting_key'], 'v' => $o['setting_value']]);
}
DB::exec('UPDATE users SET shift_template = :t WHERE id = :u', ['t' => $origAssign, 'u' => $cashierId]);

Smoke::finish();
