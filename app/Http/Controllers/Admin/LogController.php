<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAccount;
use App\Models\AdminActivityLog;
use App\Models\AdminLoginLog;
use App\Support\AdminPage;
use Illuminate\Http\Request;

class LogController extends Controller
{
    private const CATEGORIES = [
        'ACCOUNT' => '관리자 계정', 'SELLER' => '판매자·입점', 'PRODUCT' => '상품·재고', 'ORDER' => '주문·배송', 'REFUND' => '환불·결제',
        'MEMBER' => '회원', 'SETTLEMENT' => '정산', 'SETTING' => '설정', 'CONTENT' => '콘텐츠', 'COMMUNITY' => '리뷰·문의·신고', 'COUPON' => '쿠폰',
    ];

    public function index(Request $request)
    {
        $tab = $request->query('tab') === 'logins' ? 'logins' : 'activity';
        $tabs = [
            ['label' => '관리자 활동', 'href' => '/admin/logs', 'active' => $tab === 'activity'],
            ['label' => '로그인 기록', 'href' => '/admin/logs?tab=logins', 'active' => $tab === 'logins'],
        ];

        return $tab === 'logins' ? $this->logins($request, $tabs) : $this->activity($request, $tabs);
    }

    public function export(Request $request)
    {
        if ($request->query('tab') === 'logins') {
            $rows = $this->loginQuery($request)->limit(5000)->get()->map(fn ($log) => [
                AdminPage::date($log->created_at), $log->login_id, $log->success ? '성공' : '실패', $log->failure_reason, $log->ip_address, $log->device,
            ]);

            return AdminPage::csv('admin-logins.csv', ['시각', '아이디', '결과', '사유', 'IP', '기기'], $rows);
        }

        $rows = $this->activityQuery($request)->limit(5000)->get()->map(fn ($log) => [
            AdminPage::date($log->created_at, 'Y-m-d H:i:s'), $log->admin_name, self::CATEGORIES[$log->category] ?? $log->category, $log->action, $log->target_type.' '.$log->target_id, $log->detail, $log->reason, $log->ip_address,
        ]);

        return AdminPage::csv('admin-activity.csv', ['시각', '관리자', '구분', '작업', '대상', '내용', '작업 사유', 'IP'], $rows);
    }

    private function activityQuery(Request $request)
    {
        $query = AdminActivityLog::query()->latest('id');
        if ($request->filled('category')) {
            $query->where('category', $request->query('category'));
        }
        if ($request->filled('admin')) {
            $query->where('admin_account_id', (int) $request->query('admin'));
        }
        if ($request->filled('q')) {
            $keyword = '%'.trim($request->query('q')).'%';
            $query->where(fn ($q) => $q->where('action', 'like', $keyword)->orWhere('detail', 'like', $keyword)->orWhere('reason', 'like', $keyword));
        }
        AdminPage::dateRange($query, 'created_at', $request->query('from'), $request->query('to'));

        return $query;
    }

    private function loginQuery(Request $request)
    {
        $query = AdminLoginLog::query()->latest('id');
        if ($request->filled('admin')) {
            $query->where('admin_account_id', (int) $request->query('admin'));
        }
        if ($request->filled('result')) {
            $query->where('success', $request->query('result') === 'ok');
        }
        AdminPage::dateRange($query, 'created_at', $request->query('from'), $request->query('to'));

        return $query;
    }

    private function adminOptions(): array
    {
        return AdminPage::options(AdminAccount::withTrashed()->orderBy('id')->pluck('admin_name', 'id')->all());
    }

    private function activity(Request $request, array $tabs)
    {
        $list = AdminPage::paginate($this->activityQuery($request), fn (AdminActivityLog $log) => [
            'id' => $log->id,
            'created_at' => AdminPage::date($log->created_at, 'Y-m-d H:i:s'),
            'admin_name' => $log->admin_name ?? '-',
            'category' => self::CATEGORIES[$log->category] ?? $log->category,
            'action' => $log->action,
            'detail' => $log->detail,
            'reason' => $log->reason ?? '-',
        ]);

        return AdminPage::render('AdminList', [
            'section' => 'logs',
            'title' => '관리자 활동 기록',
            'subtitle' => '상품·주문·환불·회원·판매자·정산·설정 변경과 계정 작업이 사유와 함께 남습니다.',
            'tabs' => $tabs,
            'filters' => [
                ['name' => 'category', 'label' => '구분', 'type' => 'select', 'options' => AdminPage::options(self::CATEGORIES)],
                ['name' => 'admin', 'label' => '관리자', 'type' => 'select', 'options' => $this->adminOptions()],
                ['name' => 'q', 'label' => '내용·사유', 'placeholder' => '검색어'],
                ['name' => 'from', 'label' => '시작일', 'type' => 'date'], ['name' => 'to', 'label' => '종료일', 'type' => 'date'],
            ],
            'query' => $request->only(['category', 'admin', 'q', 'from', 'to']),
            'columns' => [
                ['key' => 'created_at', 'label' => '시각'], ['key' => 'admin_name', 'label' => '관리자'], ['key' => 'category', 'label' => '구분'],
                ['key' => 'action', 'label' => '작업'], ['key' => 'detail', 'label' => '내용', 'type' => 'long'], ['key' => 'reason', 'label' => '작업 사유'],
            ],
            'exportUrl' => '/admin/logs/export?'.http_build_query($request->only(['category', 'admin', 'q', 'from', 'to'])),
        ] + $list);
    }

    private function logins(Request $request, array $tabs)
    {
        $list = AdminPage::paginate($this->loginQuery($request), fn (AdminLoginLog $log) => [
            'id' => $log->id,
            'created_at' => AdminPage::date($log->created_at, 'Y-m-d H:i:s'),
            'login_id' => $log->login_id,
            'result' => AdminPage::badge($log->success ? '성공' : '실패', $log->success ? 'ok' : 'bad'),
            'failure_reason' => $log->failure_reason ?? '-',
            'ip_address' => $log->ip_address,
            'device' => $log->device,
        ]);

        return AdminPage::render('AdminList', [
            'section' => 'logs',
            'title' => '관리자 로그인 기록',
            'tabs' => $tabs,
            'filters' => [
                ['name' => 'admin', 'label' => '관리자', 'type' => 'select', 'options' => $this->adminOptions()],
                ['name' => 'result', 'label' => '결과', 'type' => 'select', 'options' => AdminPage::options(['ok' => '성공', 'fail' => '실패'])],
                ['name' => 'from', 'label' => '시작일', 'type' => 'date'], ['name' => 'to', 'label' => '종료일', 'type' => 'date'],
            ],
            'query' => $request->only(['tab', 'admin', 'result', 'from', 'to']),
            'columns' => [
                ['key' => 'created_at', 'label' => '시각'], ['key' => 'login_id', 'label' => '아이디'], ['key' => 'result', 'label' => '결과', 'type' => 'badge'],
                ['key' => 'failure_reason', 'label' => '실패 사유'], ['key' => 'ip_address', 'label' => 'IP'], ['key' => 'device', 'label' => '기기', 'type' => 'long'],
            ],
            'exportUrl' => '/admin/logs/export?'.http_build_query(['tab' => 'logins'] + $request->only(['admin', 'result', 'from', 'to'])),
        ] + $list);
    }
}
