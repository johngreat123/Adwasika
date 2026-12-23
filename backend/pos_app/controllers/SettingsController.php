<?php
/**
 * Shop profile (name, contacts, TIN, receipt header/footer, logo) and shop settings
 * (whitelisted by Settings::DEFAULTS). Secrets are write-only and returned masked.
 */

declare(strict_types=1);

final class SettingsController extends Controller
{
    private static function presentShop(array $s): array
    {
        return ['id' => (int) $s['id'], 'slug' => $s['slug'], 'name' => $s['name'], 'legal_name' => $s['legal_name'], 'sku_prefix' => $s['sku_prefix'],
            'email' => $s['email'], 'phone' => $s['phone'], 'address' => $s['address'], 'city' => $s['city'], 'region' => $s['region'], 'tin' => $s['tin'],
            'logo_url' => $s['logo_path'], 'brand_color' => $s['brand_color'], 'receipt_header' => $s['receipt_header'], 'receipt_footer' => $s['receipt_footer'],
            'currency' => $s['currency'], 'timezone' => $s['timezone'], 'status' => $s['status'], 'row_version' => (int) $s['row_version'],
            'business_type' => $s['business_type'] ?? 'general'];
    }

    public function shop(Request $req): Response
    {
        return $this->ok(self::presentShop(DB::one('SELECT * FROM shops WHERE id = :id', ['id' => $this->ctx($req)->shopId()])));
    }

    public function updateShop(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $shop = DB::one('SELECT * FROM shops WHERE id = :id', ['id' => $ctx->shopId()]);
        $in = $this->validate($req, ['name' => 'nullable|string|min:2|max:150', 'legal_name' => 'nullable|string|max:190', 'email' => 'nullable|email|max:190',
            'phone' => 'nullable|phone', 'address' => 'nullable|string|max:255', 'city' => 'nullable|string|max:80', 'region' => 'nullable|string|max:80',
            'tin' => 'nullable|string|max:20|regex:/^[A-Z0-9-]+$/', 'brand_color' => 'nullable|hex_color', 'receipt_header' => 'nullable|string|max:500',
            'receipt_footer' => 'nullable|string|max:500', 'row_version' => 'nullable|integer']);
        $body = $req->json();
        $data = [];
        foreach (['name', 'legal_name', 'email', 'phone', 'address', 'city', 'region', 'tin', 'brand_color', 'receipt_header', 'receipt_footer'] as $f) {
            if (array_key_exists($f, $body)) {
                $data[$f] = $in[$f];
            }
        }
        if (array_key_exists('name', $data) && $data['name'] === null) {
            unset($data['name']);
        }
        if ($data) {
            DB::transaction(function () use ($ctx, $shop, $data, $in, $req): void {
                $params = DB::prefixKeys($data, 'v_') + ['id' => $ctx->shopId()];
                $sql = 'UPDATE shops SET ' . DB::setClause($data, 'v_') . ', row_version = row_version + 1 WHERE id = :id';
                $expected = $in['row_version'] ?? $req->ifMatchVersion();
                if ($expected !== null) {
                    $sql .= ' AND row_version = :rv';
                    $params['rv'] = $expected;
                }
                if (DB::exec($sql, $params) === 0 && $expected !== null) {
                    throw new ConflictException('Someone else changed the shop profile. Reload and try again.', 'VERSION_CONFLICT');
                }
                [$o, $n] = AuditService::diff($shop, $data);
                AuditService::log($ctx, 'shop.updated', 'shop', $ctx->shopId(), $o, $n);
            });
        }
        return $this->shop($req);
    }

    public function uploadLogo(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $file = $req->file('logo') ?? $req->file('file');
        if ($file === null) {
            throw ValidationException::field('logo', 'Choose an image to upload.');
        }
        $old = DB::value('SELECT logo_path FROM shops WHERE id = :id', ['id' => $ctx->shopId()]);
        $url = Uploader::publicImage($file, $ctx->shopId(), 'logos');
        DB::exec('UPDATE shops SET logo_path = :u, row_version = row_version + 1 WHERE id = :id', ['u' => $url, 'id' => $ctx->shopId()]);
        AuditService::log($ctx, 'shop.logo_changed', 'shop', $ctx->shopId(), ['logo' => $old], ['logo' => $url]);
        Uploader::deletePublic($old !== null ? (string) $old : null);
        return $this->ok(['logo_url' => $url], 'Logo saved');
    }

    public function deleteLogo(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $old = DB::value('SELECT logo_path FROM shops WHERE id = :id', ['id' => $ctx->shopId()]);
        DB::exec('UPDATE shops SET logo_path = NULL, row_version = row_version + 1 WHERE id = :id', ['id' => $ctx->shopId()]);
        Uploader::deletePublic($old !== null ? (string) $old : null);
        AuditService::log($ctx, 'shop.logo_removed', 'shop', $ctx->shopId(), ['logo' => $old], null);
        return $this->ok(null, 'Logo removed');
    }

    public function index(Request $req): Response
    {
        $shopId = $this->ctx($req)->shopId();
        return $this->ok(['settings' => Settings::all($shopId), 'secrets' => Settings::maskedSecrets($shopId), 'defaults' => Settings::DEFAULTS]);
    }

    public function update(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $body = $req->json();
        $settings = $body['settings'] ?? $body;
        if (!is_array($settings) || !$settings) {
            throw ValidationException::field('settings', 'Nothing to save.');
        }
        $errors = [];
        $clean = [];
        foreach ($settings as $key => $value) {
            if (!array_key_exists($key, Settings::DEFAULTS)) {
                $errors[$key] = ['Unknown setting.'];
                continue;
            }
            $def = Settings::DEFAULTS[$key];
            try {
                $clean[$key] = self::coerce($key, $def, $value);
            } catch (InvalidArgumentException $e) {
                $errors[$key] = [$e->getMessage()];
            }
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        $before = Settings::all($ctx->shopId());
        DB::transaction(function () use ($ctx, $clean, $before): void {
            foreach ($clean as $k => $v) {
                Settings::set($ctx->shopId(), $k, $v, $ctx->userIdOrFail());
            }
            [$o, $n] = AuditService::diff($before, $clean);
            if ($n) {
                AuditService::log($ctx, 'settings.updated', 'shop', $ctx->shopId(), $o, $n);
            }
        });
        Settings::forget($ctx->shopId());
        if (array_key_exists('prices_include_tax', $clean)) {
            DB::exec('UPDATE shops SET catalog_version = catalog_version + 1 WHERE id = :id', ['id' => $ctx->shopId()]);
        }
        return $this->ok(['settings' => Settings::all($ctx->shopId()), 'secrets' => Settings::maskedSecrets($ctx->shopId()), 'defaults' => Settings::DEFAULTS], 'Settings saved');
    }

    /** Coerce a value to the type of its default; nested arrays merge key by key. */
    private static function coerce(string $key, mixed $def, mixed $value): mixed
    {
        if (is_bool($def)) {
            if (is_bool($value)) {
                return $value;
            }
            if (in_array($value, [1, '1', 'true'], true)) {
                return true;
            }
            if (in_array($value, [0, '0', 'false'], true)) {
                return false;
            }
            throw new InvalidArgumentException('Must be true or false.');
        }
        if (is_int($def)) {
            if (!is_numeric($value) || (int) $value != $value || (int) $value < 0 || (int) $value > 100000) {
                throw new InvalidArgumentException('Must be a whole number.');
            }
            return (int) $value;
        }
        if ($key === 'shift_templates') {
            return ShiftSchedule::cleanTemplates($value);
        }
        if ($key === 'pin_policy') {
            return PinResetService::cleanPolicy($value);
        }
        if ($key === 'catalog') {
            return CatalogSetup::clean($value);
        }
        if (is_array($def)) {
            if (!is_array($value)) {
                throw new InvalidArgumentException('Must be an object.');
            }
            $out = [];
            foreach ($def as $k => $d) {
                $out[$k] = array_key_exists($k, $value) ? self::coerce($key . '.' . $k, $d, $value[$k]) : $d;
            }
            return $out;
        }
        if (is_string($def) && preg_match('/^\d+\.\d{2}$/', $def)) {
            if (!is_numeric($value) || (float) $value < 0) {
                throw new InvalidArgumentException('Must be an amount.');
            }
            return Money::format(Money::toPesewas((string) $value));
        }
        $enums = [
            'transfer_mode' => ['one_step', 'two_step'], 'costing_method' => ['last_cost', 'weighted_average'],
            'offline_price_policy' => ['server_price', 'device_price'], 'label_size' => ['50x30', '40x25', '60x40', 'a4_sheet'],
            'sms.provider' => ['mock', 'smsonlinegh'], 'receipt.paper' => ['80mm', '58mm', 'a4'], 'loyalty.earn_on' => ['total', 'net'],
            'scale_barcode.value_type' => ['price', 'weight'],
        ];
        if (isset($enums[$key]) && !in_array($value, $enums[$key], true)) {
            throw new InvalidArgumentException('Must be one of: ' . implode(', ', $enums[$key]) . '.');
        }
        if (!is_string($value) && !is_numeric($value)) {
            throw new InvalidArgumentException('Must be text.');
        }
        $value = trim((string) $value);
        if (mb_strlen($value) > 120) {
            throw new InvalidArgumentException('Too long.');
        }
        if ($key === 'sms.sender_id' && $value !== '' && !preg_match('/^[A-Za-z0-9 ]{3,11}$/', $value)) {
            throw new InvalidArgumentException('Sender ID: 3–11 letters or digits.');
        }
        return $value;
    }

    public function setSecret(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $key = $req->param('key');
        if (!in_array($key, Settings::SECRETS, true)) {
            throw new NotFoundException('Unknown secret.');
        }
        $in = $this->validate($req, ['value' => 'nullable|string|max:500']);
        Settings::setSecret($ctx->shopId(), $key, ($in['value'] ?? '') !== '' ? $in['value'] : null, $ctx->userIdOrFail());
        AuditService::log($ctx, 'settings.secret_changed', 'shop', $ctx->shopId(), null, ['key' => $key, 'cleared' => ($in['value'] ?? '') === '']);
        Settings::forget($ctx->shopId());
        return $this->ok(['secrets' => Settings::maskedSecrets($ctx->shopId())], 'Saved');
    }
}
