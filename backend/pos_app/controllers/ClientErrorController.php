<?php
/**
 * POST /v1/client-errors — the React app reports uncaught errors (with the X-Request-Id of
 * the failing call when known). Anonymous allowed; rate limited per IP; scrubbed.
 */

declare(strict_types=1);

final class ClientErrorController extends Controller
{
    public function store(Request $req): Response
    {
        $in = Validator::make($req->json(), [
            'message'     => 'required|string|max:500|raw',
            'stack'       => 'nullable|string|max:8000|raw',
            'url'         => 'nullable|string|max:255|raw',
            'app_version' => 'nullable|string|max:32',
            'request_id'  => 'nullable|string|max:64',
        ]);
        $ctx = $req->auth;
        DB::insert('client_errors', [
            'shop_id'     => $ctx?->shopId,
            'user_id'     => $ctx?->userId,
            'device_id'   => $ctx?->deviceId,
            'message'     => LogScrubber::scrubString($in['message']),
            'stack'       => $in['stack'] !== null ? LogScrubber::scrubString($in['stack']) : null,
            'url'         => $in['url'] !== null ? LogScrubber::scrubString(preg_replace('/([?&](token|t|code)=)[^&#]+/i', '$1[redacted]', $in['url'])) : null,
            'app_version' => $in['app_version'],
            'user_agent'  => mb_substr($req->userAgent(), 0, 255),
            'request_id'  => $in['request_id'],
        ]);
        Logger::warning('client_error', ['message' => $in['message'], 'url' => $in['url'], 'client_request_id' => $in['request_id']]);
        return Response::json(null, 202, 'Thanks — reported');
    }
}
