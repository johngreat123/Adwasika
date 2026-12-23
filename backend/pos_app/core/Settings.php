<?php
/**
 * Per-shop settings (settings table, JSON values) and platform settings.
 * Secret settings are stored encrypted (Crypto) and are only ever returned masked.
 */

declare(strict_types=1);

final class Settings
{
    /** Defaults for every known shop setting (also the whitelist for PATCH /settings). */
    public const DEFAULTS = [
        'prices_include_tax'                    => true,
        'allow_negative_stock'                  => false,
        'transfer_mode'                         => 'two_step',
        'pos_fetch_auto_approve'                => false,
        'costing_method'                        => 'last_cost',
        'grace_days'                            => 3,
        'discount_threshold_pct'                => 10,
        'refund_override_limit'                 => '200.00',
        'auto_lock_minutes'                     => 5,
        'offline_max_hours'                     => 72,
        'offline_price_policy'                  => 'server_price',
        'price_drift_threshold_pct'             => 5,
        'require_device_proof_backoffice_reads' => false,
        'shift_over_short_threshold'            => '20.00',
        'in_transit_alert_hours'                => 48,
        'dead_stock_days'                       => 60,
        'loyalty'                               => ['enabled' => true, 'earn_per_amount' => '10.00', 'points_per_earn' => 1, 'redeem_point_value' => '0.10', 'earn_on' => 'total'],
        'debt_reminders'                        => ['enabled' => true, 'days_before' => 3, 'on_due_date' => true, 'every_n_days_overdue' => 7, 'max_reminders' => 5],
        'sms'                                   => ['enabled' => true, 'provider' => 'mock', 'sender_id' => '', 'receipt_sms' => true],
        'scale_barcode'                         => ['enabled' => false, 'prefix' => '2', 'plu_length' => 5, 'value_length' => 5, 'value_type' => 'price'],
        'label_size'                            => '50x30',
        'receipt'                               => ['show_logo' => true, 'show_tax_breakdown' => true, 'show_verify_qr' => true, 'paper' => '80mm'],
        'data_retention_years'                  => 7,
        'opening_hours_alert'                   => true,
        'void_alert_per_shift'                  => 3,
        'refund_alert_per_shift'                => 3,
        'adjustment_alert_value'                => '500.00',
        'credit_default_due_days'               => 30,
        // Shift times a manager gives cashiers. The till counts down to 'end' and signs the cashier out at zero.
        'shift_templates'                       => [
            ['key' => 'morning', 'name' => 'Morning', 'start' => '07:00', 'end' => '15:00'],
            ['key' => 'afternoon', 'name' => 'Afternoon', 'start' => '14:00', 'end' => '22:00'],
            ['key' => 'full_day', 'name' => 'Full day', 'start' => '08:00', 'end' => '20:00'],
        ],
        'shift_timer'                           => ['enabled' => true, 'auto_logout' => true, 'warn_minutes' => 15, 'grace_minutes' => 5, 'require_shift_time' => true, 'early_minutes' => 60],
        // Cashier PIN: wrong tries before the PIN locks (a manager must approve a reset), minutes to set the new PIN after approval.
        'pin_policy'                            => ['max_attempts' => 3, 'approval_minutes' => 30],
        // Any kind of shop: extra units (strand, yard ...) and the shop's own product fields (see CatalogSetup).
        'catalog'                               => ['units' => [], 'fields' => []],
    ];

    /** Settings stored encrypted; values are never returned in clear. */
    public const SECRETS = ['sms_api_key', 'paystack_secret_key', 'hubtel_client_secret'];

    private static array $cache = [];

    public static function all(int $shopId): array
    {
        if (!isset(self::$cache[$shopId])) {
            $rows = DB::all('SELECT setting_key, setting_value, is_secret FROM settings WHERE shop_id = :s', ['s' => $shopId]);
            $values = self::DEFAULTS;
            foreach ($rows as $r) {
                if ((int) $r['is_secret'] === 1) {
                    continue;
                }
                $decoded = Json::tryDecode($r['setting_value']);
                if (is_array($decoded) && isset(self::DEFAULTS[$r['setting_key']]) && is_array(self::DEFAULTS[$r['setting_key']]) && !array_is_list(self::DEFAULTS[$r['setting_key']])) {
                    $decoded = array_merge(self::DEFAULTS[$r['setting_key']], $decoded);
                }
                $values[$r['setting_key']] = $decoded;
            }
            self::$cache[$shopId] = $values;
        }
        return self::$cache[$shopId];
    }

    public static function get(int $shopId, string $key, mixed $default = null): mixed
    {
        $all = self::all($shopId);
        return array_key_exists($key, $all) ? $all[$key] : ($default ?? (self::DEFAULTS[$key] ?? null));
    }

    public static function bool(int $shopId, string $key): bool
    {
        return (bool) self::get($shopId, $key);
    }

    public static function int(int $shopId, string $key): int
    {
        return (int) self::get($shopId, $key);
    }

    public static function set(int $shopId, string $key, mixed $value, ?int $userId): void
    {
        DB::exec('INSERT INTO settings (shop_id, setting_key, setting_value, is_secret, updated_by) VALUES (:s, :k, :v, 0, :u)
                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), row_version = row_version + 1',
            ['s' => $shopId, 'k' => $key, 'v' => Json::encode($value), 'u' => $userId]);
        unset(self::$cache[$shopId]);
    }

    public static function setSecret(int $shopId, string $key, ?string $plain, ?int $userId): void
    {
        $stored = $plain === null || $plain === '' ? 'null' : Json::encode(Crypto::encrypt($plain));
        DB::exec('INSERT INTO settings (shop_id, setting_key, setting_value, is_secret, updated_by) VALUES (:s, :k, :v, 1, :u)
                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_secret = 1, updated_by = VALUES(updated_by), row_version = row_version + 1',
            ['s' => $shopId, 'k' => $key, 'v' => $stored, 'u' => $userId]);
    }

    public static function getSecret(int $shopId, string $key): ?string
    {
        $v = DB::value('SELECT setting_value FROM settings WHERE shop_id = :s AND setting_key = :k AND is_secret = 1', ['s' => $shopId, 'k' => $key]);
        $blob = Json::tryDecode(is_string($v) ? $v : null);
        if (!is_string($blob) || $blob === '') {
            return null;
        }
        try {
            return Crypto::decrypt($blob);
        } catch (Throwable $e) {
            Logger::error('secret_decrypt_failed', ['key' => $key, 'error' => $e->getMessage()]);
            return null;
        }
    }

    public static function maskedSecrets(int $shopId): array
    {
        $out = [];
        foreach (self::SECRETS as $k) {
            $out[$k] = Crypto::mask(self::getSecret($shopId, $k));
        }
        return $out;
    }

    public static function forget(int $shopId): void
    {
        unset(self::$cache[$shopId]);
    }

    // ------------------------------------------------------------- platform

    private static ?array $platform = null;

    public static function platform(string $key, mixed $default = null): mixed
    {
        if (self::$platform === null) {
            self::$platform = [];
            try {
                foreach (DB::all('SELECT setting_key, setting_value FROM platform_settings') as $r) {
                    self::$platform[$r['setting_key']] = Json::tryDecode($r['setting_value']);
                }
            } catch (Throwable) {
                self::$platform = [];
            }
        }
        return self::$platform[$key] ?? $default;
    }

    public static function setPlatform(string $key, mixed $value, ?int $adminId): void
    {
        DB::exec('INSERT INTO platform_settings (setting_key, setting_value, updated_by) VALUES (:k, :v, :u)
                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)',
            ['k' => $key, 'v' => Json::encode($value), 'u' => $adminId]);
        self::$platform = null;
    }
}
