<?php
/**
 * Any kind of shop: a beads shop signs up with business type "beads_crafts" and gets bead units,
 * bead product fields and bead categories; adds its own unit; creates products with field values;
 * makes colour × size variants (each with its own SKU and barcode); the till catalogue carries them.
 *
 *   php tests/smoke/catalog_setup.php [api-base]
 *
 * Creates its own throwaway shop and closes it at the end.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';
DB::exec("DELETE FROM rate_limits WHERE bucket NOT IN ('api_default_shop', 'api_default_user')");
$shopId = null;

try {
    $anon = new ApiClient($base);
    echo "== business types\n";
    $r = $anon->call('GET', '/v1/public/business-types', null, ['proof' => false]);
    $keys = array_column($r['body']['data'] ?? [], 'key');
    Smoke::check('public list has beads, pharmacy, hardware', in_array('beads_crafts', $keys, true) && in_array('pharmacy', $keys, true) && in_array('hardware', $keys, true), $r['raw']);

    echo "== beads shop signs up\n";
    $sfx = substr(bin2hex(random_bytes(3)), 0, 6);
    $email = "owner.$sfx@krobobeads.test";
    $pw = 'Krobo-Bead$-' . $sfx . '9';
    $reg = ['shop_name' => 'Krobo Beads Test ' . $sfx, 'owner_name' => 'Akweley Tetteh', 'email' => $email, 'phone' => '0244' . random_int(100000, 999999),
        'password' => $pw, 'plan' => 'starter', 'city' => 'Odumase Krobo', 'region' => 'Eastern', 'accept_terms' => true];
    $r = $anon->call('POST', '/v1/public/register', $reg + ['business_type' => 'spaceships'], ['proof' => false]);
    Smoke::status('unknown business type refused', $r, 422);
    $r = $anon->call('POST', '/v1/public/register', $reg + ['business_type' => 'beads_crafts'], ['proof' => false]);
    Smoke::check('registered', $r['status'] === 201, $r['raw']);
    $slug = $r['body']['data']['shop']['slug'] ?? '';
    $shopId = (int) ($r['body']['data']['shop']['id'] ?? 0);

    $o = new ApiClient($base);
    $r = $o->call('POST', '/v1/auth/login', ['shop' => $slug, 'identifier' => $email, 'password' => $pw, 'device' => $o->device()]);
    $d = $r['body']['data'] ?? [];
    if (in_array($d['status'] ?? '', ['mfa_enroll_required', 'mfa_required'], true)) {
        $r = $o->call('POST', '/v1/auth/mfa', ['challenge_token' => $d['challenge_token'] ?? '', 'code' => Totp::code($d['secret'] ?? '', Totp::currentStep())]);
        $d = $r['body']['data'] ?? [];
    }
    $o->token = $d['access_token'] ?? null;
    Smoke::check('owner signed in', $o->token !== null, $r['raw']);

    $r = $o->call('GET', '/v1/auth/me');
    $me = $r['body']['data'] ?? [];
    Smoke::check('me: business type beads_crafts, strand unit', ($me['shop']['business_type'] ?? '') === 'beads_crafts' && in_array('strand', $me['shop']['units'] ?? [], true), $r['raw']);
    Smoke::check('me: bead fields in settings', count($me['settings']['catalog']['fields'] ?? []) === 4, json_encode($me['settings']['catalog'] ?? null));
    $r = $o->call('GET', '/v1/categories');
    $cats = array_column($r['body']['data'] ?? [], 'id', 'name');
    Smoke::check('bead categories created', isset($cats['Waist beads'], $cats['Loose beads'], $cats['Necklaces']), $r['raw']);
    $r = $o->call('GET', '/v1/catalog-setup');
    Smoke::check('catalog-setup: units + fields', in_array('gross', $r['body']['data']['all_units'] ?? [], true) && count($r['body']['data']['fields'] ?? []) === 4, $r['raw']);

    echo "== units and product fields\n";
    $r = $o->call('POST', '/v1/products', ['name' => 'Bad unit', 'sell_price' => '5.00', 'unit' => 'pouch']);
    Smoke::status('unit not in the list refused', $r, 422);
    $r = $o->call('PATCH', '/v1/settings', ['catalog' => ['units' => ['strand', 'string', 'gross', 'hank', 'bead', 'Pouch'], 'fields' => $me['settings']['catalog']['fields']]]);
    Smoke::check('owner adds own unit "pouch"', $r['status'] === 200, $r['raw']);
    $r = $o->call('PATCH', '/v1/settings', ['catalog' => ['units' => [], 'fields' => [['label' => 'Colour', 'type' => 'select', 'options' => []]]]]);
    Smoke::status('list field with no choices refused', $r, 422);
    $r = $o->call('POST', '/v1/products', ['name' => 'Bead pouch', 'sell_price' => '5.00', 'unit' => 'pouch']);
    Smoke::check('product in the new unit', $r['status'] === 201 && ($r['body']['data']['unit'] ?? '') === 'pouch', $r['raw']);
    $r = $o->call('POST', '/v1/products', ['name' => 'Krobo beads', 'sell_price' => '25.00', 'unit' => 'strand', 'category_id' => $cats['Loose beads'],
        'attributes' => ['bead_type' => 'Diamond']]);
    Smoke::status('field value not in its list refused', $r, 422);
    $r = $o->call('POST', '/v1/products', ['name' => 'Krobo beads', 'sell_price' => '25.00', 'unit' => 'strand', 'category_id' => $cats['Loose beads'],
        'attributes' => ['planet' => 'Mars']]);
    Smoke::status('unknown field refused', $r, 422);
    $r = $o->call('POST', '/v1/products', ['name' => 'Krobo beads', 'sell_price' => '25.00', 'buy_price' => '12.00', 'unit' => 'strand', 'category_id' => $cats['Loose beads'],
        'attributes' => ['bead_type' => 'Krobo', 'length' => '1 yard']]);
    $parent = $r['body']['data'] ?? [];
    Smoke::check('product with field values', $r['status'] === 201 && ($parent['attributes']['bead_type'] ?? '') === 'Krobo', $r['raw']);
    $r = $o->call('PATCH', '/v1/products/' . ($parent['id'] ?? 0), ['attributes' => ['bead_type' => 'Glass', 'length' => '1 yard']]);
    Smoke::check('field values edited', ($r['body']['data']['attributes']['bead_type'] ?? '') === 'Glass', $r['raw']);

    echo "== variants\n";
    $pid = (int) ($parent['id'] ?? 0);
    $r = $o->call('POST', "/v1/products/$pid/variants", ['options' => ['colour' => ['Purple']]], ['idem' => Uuid::v4()]);
    Smoke::status('variant value not in the list refused', $r, 422);
    $r = $o->call('POST', "/v1/products/$pid/variants", ['options' => ['colour' => ['Red', 'Blue'], 'bead_size' => ['6mm', '8mm']]], ['idem' => Uuid::v4()]);
    $created = $r['body']['data']['created'] ?? [];
    Smoke::check('2 colours × 2 sizes → 4 variants', count($created) === 4, $r['raw']);
    $names = array_column($created, 'name');
    Smoke::check('named "Krobo beads — Red / 6mm"', in_array('Krobo beads — Red / 6mm', $names, true), implode(' | ', $names));
    Smoke::check('each variant has its own SKU and barcode', count(array_unique(array_column($created, 'sku'))) === 4 && count(array_unique(array_column($created, 'barcode'))) === 4);
    Smoke::check('variant keeps unit, price and parent field values', ($created[0]['unit'] ?? '') === 'strand' && ($created[0]['sell_price'] ?? 0) === 2500
        && ($created[0]['attributes']['bead_type'] ?? '') === 'Glass' && ($created[0]['parent_id'] ?? 0) === $pid, json_encode($created[0] ?? null));
    $r = $o->call('POST', "/v1/products/$pid/variants", ['options' => ['colour' => ['Red', 'Blue', 'Gold'], 'bead_size' => ['6mm', '8mm']], 'sell_price' => '30.00'], ['idem' => Uuid::v4()]);
    Smoke::check('run again: only the 2 new Gold ones added, 4 skipped', count($r['body']['data']['created'] ?? []) === 2 && count($r['body']['data']['skipped'] ?? []) === 4
        && ($r['body']['data']['created'][0]['sell_price'] ?? 0) === 3000, $r['raw']);
    $r = $o->call('GET', "/v1/products/$pid");
    Smoke::check('product page lists 6 variants', count($r['body']['data']['variants'] ?? []) === 6, $r['raw']);
    $child = (int) ($created[0]['id'] ?? 0);
    $r = $o->call('POST', "/v1/products/$child/variants", ['options' => ['colour' => ['Red']]], ['idem' => Uuid::v4()]);
    Smoke::status('variant of a variant refused', $r, 409, 'VARIANT_OF_VARIANT');

    echo "== till catalogue\n";
    $branch = (int) DB::value("SELECT id FROM locations WHERE shop_id = :s AND type = 'branch' LIMIT 1", ['s' => $shopId]);
    $r = $o->call('GET', '/v1/catalog?since_version=0&location_id=' . $branch);
    $byName = array_column($r['body']['data']['products'] ?? [], null, 'name');
    $v = $byName['Krobo beads — Blue / 8mm'] ?? null;
    Smoke::check('till gets variants with label and field values', $v !== null && ($v['variant_label'] ?? '') === 'Blue / 8mm' && ($v['attributes']['colour'] ?? '') === 'Blue', $r['raw']);

    echo "== business type change keeps own setup\n";
    $r = $o->call('POST', '/v1/catalog-setup/business-type', ['business_type' => 'fashion']);
    $f = array_column($r['body']['data']['fields'] ?? [], 'key');
    Smoke::check('fashion added size + fabric, bead fields kept, pouch kept', in_array('size', $f, true) && in_array('fabric', $f, true) && in_array('bead_type', $f, true)
        && in_array('pouch', $r['body']['data']['units'] ?? [], true) && ($r['body']['data']['business_type'] ?? '') === 'fashion', $r['raw']);
} finally {
    if ($shopId) {
        DB::exec("UPDATE shops SET status = 'closed' WHERE id = :s", ['s' => $shopId]);
    }
}
Smoke::finish();
