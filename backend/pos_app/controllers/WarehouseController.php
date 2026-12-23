<?php
/** Warehouses: the main warehouse plus one optional warehouse per branch. {id} is the location id. */

declare(strict_types=1);

final class WarehouseController extends Controller
{
    private const RULES = [
        'name'               => 'required|string|min:2|max:120',
        'code'               => 'nullable|string|max:32|regex:/^[A-Z0-9-]{3,32}$/',
        'branch_location_id' => 'required|id',
        'city'               => 'nullable|string|max:80',
        'phone'              => 'nullable|phone',
        'address'            => 'nullable|string|max:255',
        'manager_user_id'    => 'nullable|id',
    ];

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        [$frag, $params] = $ctx->locationFilter('l.id');
        $active = $req->query('active') === 'all' ? '' : ' AND l.is_active = 1';
        $rows = $t->all("SELECT l.* FROM locations l WHERE l.shop_id = :shop_id AND l.type IN ('main_warehouse','branch_warehouse')
                           AND l.deleted_at IS NULL$active AND $frag ORDER BY FIELD(l.type,'main_warehouse','branch_warehouse'), l.name", $params);
        $out = [];
        foreach ($rows as $l) {
            $p = LocationService::present($t, $l);
            $p['inbound'] = Money::milliToQty(Money::qtyToMilli((string) $t->value(
                "SELECT COALESCE(SUM(COALESCE(ti.qty_dispatched, 0)),0) FROM stock_transfers s JOIN transfer_items ti ON ti.transfer_id = s.id
                  WHERE s.shop_id = :shop_id AND s.to_location_id = :l AND s.status = 'in_transit'", ['l' => (int) $l['id']])));
            $out[] = $p;
        }
        return $this->ok($out);
    }

    public function show(Request $req): Response
    {
        $t = $this->tenant($req);
        $loc = $t->one("SELECT * FROM locations WHERE shop_id = :shop_id AND id = :id AND type IN ('main_warehouse','branch_warehouse') AND deleted_at IS NULL",
            ['id' => $req->paramInt('id')]);
        if ($loc === null) {
            throw new NotFoundException('Warehouse not found');
        }
        return $this->ok(LocationService::present($t, $loc));
    }

    public function store(Request $req): Response
    {
        $data = LocationService::createWarehouse($this->ctx($req), $this->validate($req, self::RULES));
        return $this->created($req, $data, 'location', $data['id'], 'Warehouse created');
    }

    public function update(Request $req): Response
    {
        $rules = self::RULES;
        unset($rules['branch_location_id']);
        $rules = array_map(static fn (string $r): string => 'sometimes|' . str_replace('required|', '', $r), $rules);
        $in = $this->validate($req, $rules);
        $id = $req->paramInt('id');
        if ($this->tenant($req)->value("SELECT id FROM locations WHERE shop_id = :shop_id AND id = :id AND type IN ('main_warehouse','branch_warehouse')", ['id' => $id]) === null) {
            throw new NotFoundException('Warehouse not found');
        }
        return $this->ok(LocationService::update($this->ctx($req), $id, $in, $req->ifMatchVersion()), 'Warehouse updated');
    }
}
