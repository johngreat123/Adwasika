<?php
/** Staff: list, create, invite, edit, suspend/activate, role, locations, worker transfer, PIN/MFA reset. */

declare(strict_types=1);

final class UserController extends Controller
{
    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['name' => 'u.name', 'staff_no' => 'u.staff_no', 'created_at' => 'u.created_at', 'last_login_at' => 'u.last_login_at'], 'name');
        $where = 'FROM users u JOIN roles r ON r.id = u.role_id WHERE u.shop_id = :shop_id AND u.deleted_at IS NULL';
        $params = [];
        if (!$ctx->hasAllLocations()) {
            [$frag, $lp] = $ctx->locationFilter('ul.location_id');
            $where .= " AND r.location_scope = 'assigned' AND EXISTS (SELECT 1 FROM user_locations ul WHERE ul.shop_id = :shop_id AND ul.user_id = u.id AND $frag)";
            $params += $lp;
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (u.name LIKE :q OR u.staff_no LIKE :q2 OR u.email LIKE :q3 OR u.phone LIKE :q4)';
            $params += ['q' => $like, 'q2' => $like, 'q3' => $like, 'q4' => $like];
        }
        if (($s = $req->query('status')) && in_array($s, ['active', 'invited', 'suspended', 'disabled'], true)) {
            $where .= ' AND u.status = :st';
            $params['st'] = $s;
        }
        if ($rid = $req->queryInt('role_id')) {
            $where .= ' AND u.role_id = :rid';
            $params['rid'] = $rid;
        }
        if ($lid = $req->queryInt('location_id')) {
            $ctx->requireLocation($lid);
            $where .= ' AND EXISTS (SELECT 1 FROM user_locations ul2 WHERE ul2.shop_id = :shop_id AND ul2.user_id = u.id AND ul2.location_id = :flid)';
            $params['flid'] = $lid;
        }
        [$rows, $total] = $pg->run($t, 'u.*', $where, $params);
        return $pg->response(array_map(fn (array $u): array => UserService::present($t, $u), $rows), $total);
    }

    public function show(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $u = UserService::target($ctx, $req->paramInt('id'), !($ctx->userId === $req->paramInt('id')));
        return $this->ok(UserService::present($this->tenant($req), $u, true));
    }

    public function store(Request $req): Response
    {
        $in = $this->validate($req, [
            'name'         => 'required|string|min:2|max:120',
            'email'        => 'nullable|email',
            'phone'        => 'nullable|phone',
            'role_id'      => 'required|id',
            'location_ids' => 'nullable|list|max:50',
            'password'     => 'required|string|max:200|raw',
            'pin'          => 'nullable|pin',
        ]);
        $data = UserService::create($this->ctx($req), $in);
        return $this->created($req, $data, 'user', $data['id'], 'Staff member created');
    }

    public function update(Request $req): Response
    {
        $in = $this->validate($req, [
            'name'   => 'sometimes|string|min:2|max:120',
            'email'  => 'sometimes|nullable|email',
            'phone'  => 'sometimes|nullable|phone',
            'locale' => 'sometimes|string|in:en-GH,en',
            'shift_template' => 'sometimes|nullable|string|max:32',
        ]);
        return $this->ok(UserService::update($this->ctx($req), $req->paramInt('id'), $in, $req->ifMatchVersion()), 'Saved');
    }

    public function invite(Request $req): Response
    {
        $in = $this->validate($req, [
            'name'         => 'nullable|string|min:2|max:120',
            'email'        => 'nullable|email',
            'phone'        => 'nullable|phone',
            'role_id'      => 'required|id',
            'location_ids' => 'nullable|list|max:50',
        ]);
        $data = UserService::invite($this->ctx($req), $in);
        return $this->created($req, $data, 'invitation', $data['invitation']['id'], 'Invitation sent');
    }

    public function invitations(Request $req): Response
    {
        $t = $this->tenant($req);
        $status = $req->query('status', 'pending');
        $where = 'shop_id = :shop_id';
        $params = [];
        if ($status === 'pending') {
            $where .= ' AND accepted_at IS NULL AND revoked_at IS NULL AND expires_at > :n';
            $params['n'] = Clock::now();
        }
        $rows = $t->all("SELECT * FROM invitations WHERE $where ORDER BY id DESC LIMIT 200", $params);
        return $this->ok(array_map(fn (array $i): array => UserService::presentInvite($t, $i), $rows));
    }

    public function resendInvitation(Request $req): Response
    {
        return $this->ok(UserService::resendInvite($this->ctx($req), $req->paramInt('id')), 'Invitation sent again');
    }

    public function revokeInvitation(Request $req): Response
    {
        UserService::revokeInvite($this->ctx($req), $req->paramInt('id'));
        return $this->ok(null, 'Invitation revoked');
    }

    public function suspend(Request $req): Response
    {
        $in = $this->validate($req, ['reason' => 'nullable|string|max:255']);
        return $this->ok(UserService::setStatus($this->ctx($req), $req->paramInt('id'), 'suspended', $in['reason']), 'Staff member suspended and signed out');
    }

    public function activate(Request $req): Response
    {
        return $this->ok(UserService::setStatus($this->ctx($req), $req->paramInt('id'), 'active', null), 'Staff member reactivated');
    }

    public function changeRole(Request $req): Response
    {
        $in = $this->validate($req, ['role_id' => 'required|id', 'location_ids' => 'sometimes|list|max:50']);
        return $this->ok(UserService::changeRole($this->ctx($req), $req->paramInt('id'), $in['role_id'], $in['location_ids'] ?? null), 'Role changed');
    }

    public function transfer(Request $req): Response
    {
        $in = $this->validate($req, ['to_location_id' => 'required|id', 'from_location_id' => 'nullable|id', 'reason' => 'nullable|string|max:255']);
        return $this->ok(UserService::transfer($this->ctx($req), $req->paramInt('id'), $in['to_location_id'], $in['from_location_id'], $in['reason']), 'Staff member moved');
    }

    public function setLocations(Request $req): Response
    {
        $in = $this->validate($req, ['location_ids' => 'required|list|max:50', 'primary_location_id' => 'nullable|id']);
        return $this->ok(UserService::setLocations($this->ctx($req), $req->paramInt('id'), $in['location_ids'], $in['primary_location_id']), 'Locations saved');
    }

    public function resetPin(Request $req): Response
    {
        $in = $this->validate($req, ['pin' => 'nullable|pin']);
        return $this->ok(UserService::resetPin($this->ctx($req), $req->paramInt('id'), $in['pin']), $in['pin'] !== null ? 'New PIN set' : 'PIN cleared; they must set a new one');
    }

    public function resetMfa(Request $req): Response
    {
        return $this->ok(UserService::resetMfa($this->ctx($req), $req->paramInt('id')), 'Authenticator reset; they will enrol again at next sign-in');
    }

    public function transferHistory(Request $req): Response
    {
        $t = $this->tenant($req);
        $id = $req->paramInt('id');
        UserService::target($this->ctx($req), $id, false);
        $rows = $t->all('SELECT h.*, lf.name from_name, lt.name to_name, u.name by_name FROM user_transfer_history h
                           LEFT JOIN locations lf ON lf.id = h.from_location_id JOIN locations lt ON lt.id = h.to_location_id
                           JOIN users u ON u.id = h.transferred_by
                          WHERE h.shop_id = :shop_id AND h.user_id = :u ORDER BY h.id DESC LIMIT 100', ['u' => $id]);
        return $this->ok(array_map(static fn (array $h): array => [
            'id' => (int) $h['id'], 'from' => $h['from_name'], 'to' => $h['to_name'], 'by' => $h['by_name'],
            'reason' => $h['reason'], 'grants_revoked' => (int) $h['grants_revoked'], 'created_at' => Clock::iso($h['created_at']),
        ], $rows));
    }
}
