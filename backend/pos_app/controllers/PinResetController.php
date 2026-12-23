<?php
/**
 * Cashier PIN resets. Till side (device credential): request / status / complete.
 * Back office (user.manage): list / approve / reject. See PinResetService.
 */

declare(strict_types=1);

final class PinResetController extends Controller
{
    public function request(Request $req): Response
    {
        return $this->ok(PinResetService::request($req, $this->ctx($req)), 'A manager has been asked to approve your PIN reset');
    }

    public function status(Request $req): Response
    {
        return $this->ok(PinResetService::status($req, $this->ctx($req)));
    }

    public function complete(Request $req): Response
    {
        return $this->ok(PinResetService::complete($req, $this->ctx($req)), 'New PIN saved. Sign in with it now.');
    }

    public function index(Request $req): Response
    {
        $status = (string) $req->query('status', 'open');
        if (!in_array($status, ['open', 'all', 'pending', 'approved', 'rejected', 'completed', 'expired'], true)) {
            $status = 'open';
        }
        $ctx = $this->ctx($req);
        return Response::json(PinResetService::list($ctx, $status), 200, 'OK', ['pending' => PinResetService::openCount($ctx)]);
    }

    public function approve(Request $req): Response
    {
        return $this->ok(PinResetService::approve($this->ctx($req), $req->paramInt('id')), 'Approved. The cashier can now set a new PIN on the till.');
    }

    public function reject(Request $req): Response
    {
        $in = $this->validate($req, ['note' => 'nullable|string|max:255']);
        return $this->ok(PinResetService::reject($this->ctx($req), $req->paramInt('id'), $in['note'] ?? null), 'PIN reset refused');
    }
}
