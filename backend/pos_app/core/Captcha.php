<?php
/**
 * Optional CAPTCHA after repeated sign-in failures (Cloudflare Turnstile or hCaptcha).
 * With auth.captcha_provider = 'none' only the progressive delay applies (ADR assumption 12).
 */

declare(strict_types=1);

final class Captcha
{
    public static function enabled(): bool
    {
        return in_array(Config::get('auth.captcha_provider', 'none'), ['turnstile', 'hcaptcha'], true)
            && (string) Config::get('auth.captcha_secret', '') !== '';
    }

    public static function requiredAfter(int $failures): bool
    {
        return self::enabled() && $failures >= (int) Config::get('auth.captcha_after_failures', 5);
    }

    /** Throws 400 CAPTCHA_REQUIRED / CAPTCHA_FAILED when a CAPTCHA is due and missing/invalid. */
    public static function enforce(int $failures, ?string $token, string $ip): void
    {
        if (!self::requiredAfter($failures)) {
            return;
        }
        if ($token === null || $token === '') {
            throw new BadRequestException('Please complete the security check.', 'CAPTCHA_REQUIRED',
                ['captcha_required' => true, 'provider' => Config::get('auth.captcha_provider'), 'site_key' => Config::get('auth.captcha_site_key')]);
        }
        $url = Config::get('auth.captcha_provider') === 'turnstile'
            ? 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
            : 'https://api.hcaptcha.com/siteverify';
        try {
            $res = HttpClient::postForm($url, ['secret' => (string) Config::get('auth.captcha_secret'), 'response' => $token, 'remoteip' => $ip], 5);
            $ok = (bool) ($res['json']['success'] ?? false);
        } catch (Throwable $e) {
            Logger::warning('captcha_verify_failed', ['error' => $e->getMessage()]);
            $ok = false;
        }
        if (!$ok) {
            throw new BadRequestException('The security check failed. Please try again.', 'CAPTCHA_FAILED', ['captcha_required' => true]);
        }
    }
}
