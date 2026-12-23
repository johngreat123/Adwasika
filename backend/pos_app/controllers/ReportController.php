<?php
/** Reports: catalogue, JSON view, CSV/PDF export and per-user saved filters. See ReportService. */

declare(strict_types=1);

final class ReportController extends Controller
{
    public function catalogue(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $presets = [
            ['key' => 'today', 'label' => 'Today', 'from' => Clock::today(), 'to' => Clock::today()],
            ['key' => 'yesterday', 'label' => 'Yesterday', 'from' => date('Y-m-d', strtotime(Clock::today() . ' -1 day')), 'to' => date('Y-m-d', strtotime(Clock::today() . ' -1 day'))],
            ['key' => 'week', 'label' => 'This week', 'from' => date('Y-m-d', strtotime('monday this week', strtotime(Clock::today()))), 'to' => Clock::today()],
            ['key' => 'mtd', 'label' => 'Month to date', 'from' => substr(Clock::today(), 0, 8) . '01', 'to' => Clock::today()],
            ['key' => 'last_month', 'label' => 'Last month', 'from' => date('Y-m-01', strtotime(substr(Clock::today(), 0, 8) . '01 -1 month')),
                'to' => date('Y-m-t', strtotime(substr(Clock::today(), 0, 8) . '01 -1 month'))],
            ['key' => 'last30', 'label' => 'Last 30 days', 'from' => date('Y-m-d', strtotime(Clock::today() . ' -29 days')), 'to' => Clock::today()],
        ];
        $asOf = DB::value('SELECT MAX(rebuilt_at) FROM daily_sales_summary WHERE shop_id = :s', ['s' => $ctx->shopId]);
        return $this->ok(['reports' => ReportService::catalogue($ctx), 'presets' => $presets, 'can_export' => $ctx->can('report.export'),
            'summaries_as_of' => $asOf ? Clock::iso((string) $asOf) : null]);
    }

    public function show(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $report = ReportService::run($ctx, $req->param('key'), ReportService::filters($this->queryArray($req)));
        return $this->ok($report);
    }

    public function export(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $format = $req->query('format', 'csv') === 'pdf' ? 'pdf' : 'csv';
        $report = ReportService::run($ctx, $req->param('key'), ReportService::filters($this->queryArray($req)));
        $shop = (string) DB::value('SELECT name FROM shops WHERE id = :id', ['id' => $ctx->shopId]);
        AuditService::log($ctx, 'report.exported', 'report', null, null, ['key' => $report['key'], 'format' => $format, 'rows' => count($report['rows']),
            'from' => $report['filters']['from'], 'to' => $report['filters']['to']]);
        $name = $report['key'] . '_' . $report['filters']['from'] . '_' . $report['filters']['to'] . '.' . $format;
        $body = $format === 'pdf' ? ReportService::pdf($report, $shop) : ReportService::csv($report);
        return Response::stream(static function () use ($body): void {
            echo $body;
        }, $format === 'pdf' ? 'application/pdf' : 'text/csv; charset=utf-8', $name);
    }

    public function savedFilters(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $params = ['u' => $ctx->userIdOrFail()];
        $sql = 'SELECT * FROM saved_report_filters WHERE shop_id = :shop_id AND user_id = :u';
        if (is_string($k = $req->query('report_key')) && $k !== '') {
            $sql .= ' AND report_key = :k';
            $params['k'] = $k;
        }
        return $this->ok(array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'report_key' => $r['report_key'], 'name' => $r['name'],
            'filters' => Json::tryDecode($r['filters'], [])], $t->all($sql . ' ORDER BY name', $params)));
    }

    public function saveFilter(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, ['report_key' => 'required|string|max:48', 'name' => 'required|string|min:1|max:80', 'filters' => 'required|array']);
        if (!isset(ReportService::CATALOGUE[$in['report_key']])) {
            throw ValidationException::field('report_key', 'Unknown report.');
        }
        $allowed = array_intersect_key((array) $in['filters'], array_flip(['from', 'to', 'preset', 'location_id', 'user_id', 'category_id', 'product_id', 'days']));
        $t->exec('DELETE FROM saved_report_filters WHERE shop_id = :shop_id AND user_id = :u AND report_key = :k AND name = :n',
            ['u' => $ctx->userIdOrFail(), 'k' => $in['report_key'], 'n' => $in['name']]);
        $id = $t->insert('saved_report_filters', ['user_id' => $ctx->userIdOrFail(), 'report_key' => $in['report_key'], 'name' => $in['name'], 'filters' => Json::encode($allowed)]);
        return $this->created($req, ['id' => $id, 'report_key' => $in['report_key'], 'name' => $in['name'], 'filters' => $allowed], 'saved_report_filter', $id, 'Filter saved');
    }

    public function deleteFilter(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $n = $this->tenant($req)->exec('DELETE FROM saved_report_filters WHERE shop_id = :shop_id AND user_id = :u AND id = :id', ['u' => $ctx->userIdOrFail(), 'id' => $req->paramInt('id')]);
        if ($n === 0) {
            throw new NotFoundException('Saved filter not found');
        }
        return $this->ok(null, 'Filter deleted');
    }

    private function queryArray(Request $req): array
    {
        $out = [];
        foreach (['from', 'to', 'location_id', 'user_id', 'category_id', 'product_id', 'days'] as $k) {
            $v = $req->query($k);
            if ($v !== null && $v !== '') {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
