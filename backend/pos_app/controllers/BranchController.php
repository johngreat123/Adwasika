<?php
/** Branches (locations of type 'branch' + branch business data). {id} is the location id. */

declare(strict_types=1);

final class BranchController extends Controller
{
    private const RULES = [
        'name'             => 'required|string|min:2|max:120',
        'code'             => 'nullable|string|max:32|regex:/^[A-Z0-9-]{3,32}$/',
        'city'             => 'nullable|string|max:80',
        'region'           => 'nullable|string|max:80',
        'phone'            => 'nullable|phone',
        'email'            => 'nullable|email',
        'address'          => 'nullable|string|max:255',
        'manager_user_id'  => 'nullable|id',
        'receipt_header'   => 'nullable|string|max:500',
        'receipt_footer'   => 'nullable|string|max:500',
        'opening_time'     => 'nullable|time',
        'closing_time'     => 'nullable|time',
    ];

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        [$frag, $params] = $ctx->locationFilter('l.id');
        $active = $req->query('active') === 'all' ? '' : ' AND l.is_active = 1';
        $rows = $t->all("SELECT l.* FROM locations l WHERE l.shop_id = :shop_id AND l.type = 'branch' AND l.deleted_at IS NULL$active AND $frag ORDER BY l.name", $params);
        return $this->ok(array_map(fn (array $l): array => LocationService::present($t, $l), $rows));
    }

    public function show(Request $req): Response
    {
        $t = $this->tenant($req);
        $id = $req->paramInt('id');
        $this->ctx($req)->requireLocation($id);
        $loc = $t->one("SELECT * FROM locations WHERE shop_id = :shop_id AND id = :id AND type = 'branch' AND deleted_at IS NULL", ['id' => $id]);
        if ($loc === null) {
            throw new NotFoundException('Branch not found');
        }
        $data = LocationService::present($t, $loc);
        $data['staff'] = array_map(static fn (array $u): array => [
            'id' => (int) $u['id'], 'name' => $u['name'], 'staff_no' => $u['staff_no'], 'role' => $u['role'], 'status' => $u['status'],
        ], $t->all("SELECT u.id, u.name, u.staff_no, u.status, r.name role FROM user_locations ul JOIN users u ON u.id = ul.user_id JOIN roles r ON r.id = u.role_id
                     WHERE ul.shop_id = :shop_id AND ul.location_id = :l AND u.deleted_at IS NULL ORDER BY u.name", ['l' => $id]));
        return $this->ok($data);
    }

    public function store(Request $req): Response
    {
        $in = $this->validate($req, self::RULES + ['create_warehouse' => 'nullable|boolean']);
        $data = LocationService::createBranch($this->ctx($req), $in);
        return $this->created($req, $data, 'location', $data['id'], 'Branch created');
    }

    public function update(Request $req): Response
    {
        $rules = array_map(static fn (string $r): string => 'sometimes|' . str_replace('required|', '', $r), self::RULES);
        $in = $this->validate($req, $rules);
        $id = $req->paramInt('id');
        $t = $this->tenant($req);
        if ($t->value("SELECT id FROM locations WHERE shop_id = :shop_id AND id = :id AND type = 'branch'", ['id' => $id]) === null) {
            throw new NotFoundException('Branch not found');
        }
        return $this->ok(LocationService::update($this->ctx($req), $id, $in, $req->ifMatchVersion()), 'Branch updated');
    }
}
