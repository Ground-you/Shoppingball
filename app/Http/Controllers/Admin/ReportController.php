<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminLog;
use App\Support\AdminPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    private const TARGETS = ['REVIEW' => '리뷰', 'PRODUCT' => '상품', 'SELLER' => '판매자', 'BUYER' => '구매자', 'ORDER' => '주문'];

    private const KINDS = ['ABUSE' => '욕설·비방', 'FRAUD' => '사기·부정행위', 'DISPUTE' => '분쟁', 'ETC' => '기타'];

    private const STATUSES = ['OPEN' => '접수', 'RESOLVED' => '조치 완료', 'DISMISSED' => '기각'];

    public function index(Request $request)
    {
        $tab = array_key_exists((string) $request->query('tab'), self::STATUSES) ? $request->query('tab') : 'all';
        $tabs = collect(['all' => '전체'] + self::STATUSES)->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/reports?tab=$key", 'active' => $tab === $key])->values()->all();

        $query = DB::table('reports')->leftJoin('buyers', 'buyers.id', '=', 'reports.reporter_buyer_id')->select('reports.*', 'buyers.buyer_name')->orderByDesc('reports.id');
        if ($tab !== 'all') {
            $query->where('reports.status', $tab);
        }
        foreach (['target_type' => 'target', 'kind' => 'kind'] as $column => $param) {
            if ($request->filled($param)) {
                $query->where('reports.'.$column, $request->query($param));
            }
        }

        $list = AdminPage::paginate($query, function ($r) {
            $actions = [];
            if ($r->status === 'OPEN') {
                $actions[] = ['label' => '조치 완료', 'url' => "/admin/reports/{$r->id}/resolve", 'reason' => true, 'fields' => [['name' => 'resolution', 'label' => '조치 내용', 'type' => 'textarea', 'required' => true]]];
                $actions[] = ['label' => '기각', 'url' => "/admin/reports/{$r->id}/dismiss", 'reason' => true, 'fields' => [['name' => 'resolution', 'label' => '기각 사유', 'type' => 'textarea', 'required' => true]]];
            }

            return [
                'id' => $r->id, 'target' => (self::TARGETS[$r->target_type] ?? $r->target_type)." #{$r->target_id}", 'targetHref' => $this->href($r->target_type, $r->target_id), 'kind' => self::KINDS[$r->kind] ?? $r->kind,
                'reporter' => $r->buyer_name ?: '관리자 등록', 'detail' => $r->detail ?: '-', 'status' => AdminPage::badge(self::STATUSES[$r->status] ?? $r->status, ['OPEN' => 'warn', 'RESOLVED' => 'ok'][$r->status] ?? 'info'),
                'resolution' => $r->resolution ?: '-', 'at' => AdminPage::date($r->created_at), '_actions' => $actions,
            ];
        });

        return AdminPage::render('AdminList', [
            'section' => 'reports', 'title' => '신고·분쟁·부정행위', 'tabs' => $tabs,
            'subtitle' => '리뷰·상품·판매자·구매자·주문 단위로 접수합니다. 조치(숨김·정지 등)는 해당 대상 화면에서 한 뒤 여기서 조치 완료로 기록하세요.',
            'filters' => [['name' => 'target', 'label' => '대상', 'type' => 'select', 'options' => AdminPage::options(self::TARGETS)], ['name' => 'kind', 'label' => '유형', 'type' => 'select', 'options' => AdminPage::options(self::KINDS)]],
            'query' => $request->only(['tab', 'target', 'kind']),
            'columns' => [['key' => 'target', 'label' => '대상', 'type' => 'link'], ['key' => 'kind', 'label' => '유형'], ['key' => 'reporter', 'label' => '신고자'], ['key' => 'detail', 'label' => '내용', 'type' => 'long'], ['key' => 'status', 'label' => '상태', 'type' => 'badge'], ['key' => 'resolution', 'label' => '처리 결과', 'type' => 'long'], ['key' => 'at', 'label' => '접수일']],
            'createAction' => ['label' => '신고 등록', 'url' => '/admin/reports', 'fields' => [
                ['name' => 'target_type', 'label' => '대상 종류', 'type' => 'select', 'options' => AdminPage::options(self::TARGETS, false)], ['name' => 'target_id', 'label' => '대상 번호(ID)', 'type' => 'number', 'required' => true],
                ['name' => 'kind', 'label' => '유형', 'type' => 'select', 'options' => AdminPage::options(self::KINDS, false)], ['name' => 'detail', 'label' => '내용', 'type' => 'textarea']]],
        ] + $list);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['target_type' => ['required', 'in:'.implode(',', array_keys(self::TARGETS))], 'target_id' => ['required', 'integer', 'min:1'], 'kind' => ['required', 'in:'.implode(',', array_keys(self::KINDS))], 'detail' => ['nullable', 'string', 'max:1000']],
            ['target_id.required' => '대상 번호를 입력해 주세요.']);
        $table = ['REVIEW' => 'reviews', 'PRODUCT' => 'products', 'SELLER' => 'sellers', 'BUYER' => 'buyers', 'ORDER' => 'orders'][$data['target_type']];
        if (! DB::table($table)->where('id', $data['target_id'])->exists()) {
            throw ValidationException::withMessages(['target_id' => '해당 번호의 '.self::TARGETS[$data['target_type']].'이(가) 없습니다.']);
        }
        $id = DB::table('reports')->insertGetId($data + ['status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
        AdminLog::record('COMMUNITY', '신고 등록', ['Report', $id], self::TARGETS[$data['target_type']].' #'.$data['target_id']);

        return response()->json(['message' => '신고를 등록했습니다.']);
    }

    public function resolve(Request $request, int $report)
    {
        return $this->close($request, $report, 'RESOLVED', '신고 조치 완료');
    }

    public function dismiss(Request $request, int $report)
    {
        return $this->close($request, $report, 'DISMISSED', '신고 기각');
    }

    private function close(Request $request, int $id, string $status, string $label)
    {
        $data = $request->validate(['resolution' => ['required', 'string', 'max:500']], ['resolution.required' => '내용을 입력해 주세요.']);
        $row = DB::table('reports')->where('id', $id)->first();
        abort_unless($row, 404);
        if ($row->status !== 'OPEN') {
            throw ValidationException::withMessages(['report' => '이미 처리된 신고입니다.']);
        }
        DB::table('reports')->where('id', $id)->update(['status' => $status, 'resolution' => $data['resolution'], 'handled_by_admin_id' => Auth::guard('admin')->id(), 'handled_at' => now(), 'updated_at' => now()]);
        AdminLog::record('COMMUNITY', $label, ['Report', $id], $data['resolution'], AdminLog::reason());

        return response()->json(['message' => $label.' 처리했습니다.']);
    }

    private function href(string $type, int $id): ?string
    {
        return ['REVIEW' => '/admin/reviews', 'PRODUCT' => "/admin/products/$id", 'SELLER' => "/admin/sellers/$id", 'BUYER' => "/admin/buyers/$id", 'ORDER' => "/admin/orders/$id"][$type] ?? null;
    }
}
