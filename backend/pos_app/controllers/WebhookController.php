<?php
/**
 * Gateway webhooks. Signatures are verified before anything is read; the webhook is only a
 * hint — we always re-verify with the gateway (BillingService::verify) before activating.
 *   paystack : x-paystack-signature = HMAC-SHA512(raw body, secret key)
 *   mock     : x-mock-signature     = HMAC-SHA256(raw body, payments.mock.webhook_secret)
 * SMS delivery reports (smsonlinegh) update sms_queue.delivery_status.
 */

declare(strict_types=1);

final class WebhookController extends Controller
{
    public function payment(Request $req): Response
    {
        $provider = $req->param('provider');
        $raw = $req->rawBody;
        if ($provider === 'paystack') {
            $secret = (string) Config::get('payments.paystack.secret_key', '');
            $sig = (string) $req->header('x-paystack-signature', '');
            if ($secret === '' || !hash_equals(hash_hmac('sha512', $raw, $secret), $sig)) {
                throw new UnauthorizedException('Bad signature', 'BAD_SIGNATURE');
            }
            $body = Json::tryDecode($raw, []);
            $ref = (string) ($body['data']['reference'] ?? '');
        } elseif ($provider === 'mock') {
            if (!Config::get('payments.mock.enabled', false)) {
                throw new NotFoundException('Not found');
            }
            $sig = (string) $req->header('x-mock-signature', '');
            if (!hash_equals(hash_hmac('sha256', $raw, (string) Config::get('payments.mock.webhook_secret', '')), $sig)) {
                throw new UnauthorizedException('Bad signature', 'BAD_SIGNATURE');
            }
            $body = Json::tryDecode($raw, []);
            $ref = (string) ($body['reference'] ?? '');
            if (($body['status'] ?? '') === 'success' && $ref !== '') {
                $p = DB::one("SELECT id FROM payments WHERE reference = :r AND gateway = 'mock'", ['r' => $ref]);
                if ($p !== null) {
                    BillingService::markPaid((int) $p['id'], (string) ($body['transaction_id'] ?? ''), ['status' => 'success', 'webhook' => true]);
                }
            }
        } else {
            throw new NotFoundException('Unknown provider');
        }
        if ($ref !== '' && DB::value('SELECT id FROM payments WHERE reference = :r', ['r' => $ref]) !== null) {
            BillingService::verify($ref);
        }
        return Response::json(['received' => true]);
    }

    public function smsDelivery(Request $req): Response
    {
        $raw = $req->rawBody;
        $secret = (string) Config::get('sms.smsonlinegh.delivery_report_secret', '');
        $given = (string) ($req->query('secret') ?? $req->header('x-webhook-secret', ''));
        if ($secret === '' || !hash_equals($secret, $given)) {
            throw new UnauthorizedException('Bad secret', 'BAD_SIGNATURE');
        }
        $body = Json::tryDecode($raw, []);
        $items = isset($body[0]) ? $body : [$body];
        $n = 0;
        foreach ($items as $it) {
            $id = (string) ($it['messageId'] ?? $it['id'] ?? '');
            $st = strtolower((string) ($it['status'] ?? ''));
            if ($id === '') {
                continue;
            }
            $map = ['delivered' => 'delivered', 'failed' => 'failed', 'undelivered' => 'failed', 'expired' => 'expired', 'rejected' => 'failed'];
            if (isset($map[$st])) {
                $n += DB::exec('UPDATE sms_queue SET delivery_status = :d, delivered_at = :t WHERE provider_message_id = :m',
                    ['d' => $map[$st], 't' => $map[$st] === 'delivered' ? Clock::now() : null, 'm' => $id]);
            }
        }
        return Response::json(['updated' => $n]);
    }
}
