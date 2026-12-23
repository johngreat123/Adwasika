<?php
/**
 * All locations (branches, branch warehouses, the main warehouse) the caller may see.
 * POS tills use this to show the branch name; back office uses it for pickers.
 */

declare(strict_types=1);

final class LocationController extends Controller
{
    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        [$frag, $params] = $ctx->locationFilter('l.id');
        $where = 'l.shop_id = :shop_id AND l.deleted_at IS NULL AND ' . $frag;
        $type = $req->query('type');
        if (is_string($type) && in_array($type, ['main_warehouse', 'branch_warehouse', 'branch'], true)) {
            $where .= ' AND l.type = :type';
            $params['type'] = $type;
        } elseif ($type === 'warehouse') {
            $where .= " AND l.type IN ('main_warehouse','branch_warehouse')";
        }
        if ($req->query('active') !== 'all') {
            $where .= ' AND l.is_active = 1';
        }
        $rows = $t->all("SELECT l.* FROM locations l WHERE $where ORDER BY FIELD(l.type,'main_warehouse','branch','branch_warehouse'), l.name", $params);
        if ($req->query('detail') === '1') {
            return $this->ok(array_map(fn (array $l): array => LocationService::present($t, $l), $rows));
        }
        return $this->ok(array_map(static fn (array $l): array => [
            'id' => (int) $l['id'], 'type' => $l['type'], 'name' => $l['name'], 'code' => $l['code'],
            'branch_id' => $l['branch_id'] !== null ? (int) $l['branch_id'] : null, 'city' => $l['city'], 'is_active' => (bool) $l['is_active'],
        ], $rows));
    }

    public function show(Request $req): Response
    {
        $t = $this->tenant($req);
        return $this->ok(LocationService::present($t, $t->findOrFail('locations', $req->paramInt('id'), 'Location')));
    }

    public function deactivate(Request $req): Response
    {
        $in = $this->validate($req, ['reason' => 'nullable|string|max:255']);
        return $this->ok(LocationService::setActive($this->ctx($req), $req->paramInt('id'), false, $in['reason']), 'Location deactivated');
    }

    public function activate(Request $req): Response
    {
        return $this->ok(LocationService::setActive($this->ctx($req), $req->paramInt('id'), true, null), 'Location activated');
    }
}
