<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\SettlementBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SettlementController extends Controller
{
    private const TONES = ['PENDING' => 'warn', 'APPROVED' => 'info', 'PAID' => 'ok', 'ON_HOLD' => 'warn', 'FAILED' => 'bad'];

    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), ['PENDING', 'APPROVED', 'PAID', 'ON_HOLD', 'FAILED', 'rates', 'sales'], true) ? $request->query('tab') : 'all';
        if ($tab === 'rates') {
            return $this->rates($request, $this->tabs($tab));
        }
        if ($tab === 'sales') {
            return $this->sales($request, $this->tabs($tab));
        }

        $query = DB::table('settlements')->join('sellers', 'sellers.id', '=', 'settlements.seller_id')->select('settlements.*', 'sellers.seller_name', 'sellers.settlement_bank_name', 'sellers.settlement_account_holder')->orderByDesc('settlements.id');
        if (isset(SettlementBuilder::STATUSES[$tab])) {
            $query->where('settlements.settlement_status', $tab);
        }
        if ($request->filled('seller')) {
            $query->where('sellers.seller_name', 'ilike', '%'.addcslashes(trim($request->query('seller')), '%_\\').'%');
        }
        if ($request->filled('month')) {
            $query->whereRaw("to_char(settlements.period_start_at, 'YYYY-MM') = ?", [$request->query('month')]);
        }

        $list = AdminPage::paginate($query, fn ($s) => [
            'id' => $s->id, 'seller' => $s->seller_name, 'sellerHref' => "/admin/settlements/{$s->id}", 'period' => AdminPage::date($s->period_start_at, 'Y-m'),
            'sales' => $s->total_sales_amount, 'refund' => $s->refund_amount, 'commission' => $s->commission_amount, 'amount' => $s->settlement_amount,
            'account' => $s->settlement_bank_name ? "{$s->settlement_bank_name} / {$s->settlement_account_holder}" : '미등록',
            'status' => AdminPage::badge(SettlementBuilder::STATUSES[$s->settlement_status] ?? $s->settlement_status, self::TONES[$s->settlement_status] ?? 'info'),
            '_actions' => $this->actions($s),
        ]);

        return AdminPage::render('AdminList', [
            'section' => 'settlements', 'title' => '정산 관리', 'tabs' => $this->tabs($tab),
            'subtitle' => '배송 완료·구매 확정된 주문만 정산서에 담깁니다. 수수료율은 판매자 > 카테고리 > 쇼핑몰 기본(현재 '.rtrim(rtrim(number_format(SettlementBuilder::defaultRate(), 2), '0'), '.').'%) 순으로 적용됩니다.',
            'filters' => [['name' => 'seller', 'label' => '판매자'], ['name' => 'month', 'label' => '정산 월', 'placeholder' => '2026-12']],
            'query' => $request->only(['tab', 'seller', 'month']),
            'columns' => [['key' => 'seller', 'label' => '판매자', 'type' => 'link'], ['key' => 'period', 'label' => '정산 월'], ['key' => 'sales', 'label' => '판매금액', 'type' => 'money'], ['key' => 'refund', 'label' => '환불', 'type' => 'money'],
                ['key' => 'commission', 'label' => '수수료', 'type' => 'money'], ['key' => 'amount', 'label' => '정산금액', 'type' => 'money'], ['key' => 'account', 'label' => '정산 계좌'], ['key' => 'status', 'label' => '상태', 'type' => 'badge']],
            'createAction' => $this->generateAction(),
            'exportUrl' => '/admin/settlements/export?'.http_build_query($request->only(['tab', 'seller', 'month'])),
        ] + $list);
    }

    public function show(int $settlement)
    {
        $s = DB::table('settlements')->join('sellers', 'sellers.id', '=', 'settlements.seller_id')->where('settlements.id', $settlement)->select('settlements.*', 'sellers.seller_name', 'sellers.settlement_bank_name', 'sellers.settlement_account_holder', 'sellers.id as sid')->first();
        abort_unless($s, 404);
        $items = DB::table('settlement_items')->join('order_items', 'order_items.id', '=', 'settlement_items.order_item_id')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('settlement_id', $settlement)
            ->get(['settlement_items.*', 'orders.order_number', 'orders.id as order_id', 'order_items.product_name']);

        return AdminPage::render('AdminDetail', [
            'section' => 'settlements', 'title' => "정산 #{$s->id} · {$s->seller_name}", 'back' => ['label' => '정산 목록', 'href' => '/admin/settlements'],
            'actions' => $this->actions($s),
            'sections' => [
                ['title' => '정산 요약', 'kv' => [
                    ['label' => '판매자', 'value' => $s->seller_name, 'href' => "/admin/sellers/{$s->sid}"], ['label' => '상태', 'value' => SettlementBuilder::STATUSES[$s->settlement_status] ?? $s->settlement_status],
                    ['label' => '기간', 'value' => AdminPage::date($s->period_start_at, 'Y-m-d').' ~ '.AdminPage::date($s->period_end_at, 'Y-m-d')],
                    ['label' => '정산 계좌', 'value' => $s->settlement_bank_name ? "{$s->settlement_bank_name} / {$s->settlement_account_holder} (계좌번호는 판매자 정보에서 확인)" : '미등록'],
                    ['label' => '판매금액', 'value' => number_format((float) $s->total_sales_amount).'원'], ['label' => '환불 반영', 'value' => '-'.number_format((float) $s->refund_amount).'원'],
                    ['label' => '수수료', 'value' => '-'.number_format((float) $s->commission_amount).'원'], ['label' => '정산 금액', 'value' => number_format((float) $s->settlement_amount).'원'],
                    ['label' => '승인일', 'value' => AdminPage::date($s->approved_at) ?? '-'], ['label' => '지급일', 'value' => AdminPage::date($s->completed_at) ?? '-'],
                    ['label' => '정산서', 'value' => 'CSV 다운로드', 'href' => "/admin/settlements/{$s->id}/statement", 'external' => true], ['label' => '보류 사유', 'value' => $s->hold_reason ?: '-'], ['label' => '실패 사유', 'value' => $s->failure_reason ?: '-'],
                ]],
                ['title' => '정산 상품', 'columns' => [['key' => 'order', 'label' => '주문', 'type' => 'link'], ['key' => 'name', 'label' => '상품'], ['key' => 'sales', 'label' => '판매', 'type' => 'money'], ['key' => 'rate', 'label' => '수수료율(%)'], ['key' => 'commission', 'label' => '수수료', 'type' => 'money'], ['key' => 'refund', 'label' => '환불', 'type' => 'money'], ['key' => 'net', 'label' => '정산', 'type' => 'money']],
                    'rows' => $items->map(fn ($i) => ['id' => $i->id, 'order' => $i->order_number, 'orderHref' => "/admin/orders/{$i->order_id}", 'name' => $i->product_name, 'sales' => $i->sales_amount, 'rate' => (float) $i->commission_rate, 'commission' => $i->commission_amount, 'refund' => $i->refund_amount, 'net' => $i->settlement_amount])->all()],
            ],
        ]);
    }

    public function generate(Request $request)
    {
        $data = $request->validate(['seller_id' => ['nullable', 'integer', 'exists:sellers,id'], 'month' => ['required', 'regex:/^\d{4}-\d{2}$/']], ['month.required' => '정산 월을 입력해 주세요.', 'month.regex' => '정산 월은 2026-12 형식으로 입력해 주세요.']);
        $made = 0;
        $sellers = isset($data['seller_id']) ? [(int) $data['seller_id']] : DB::table('sellers')->where('status', 'APPROVED')->pluck('id')->all();
        foreach ($sellers as $sellerId) {
            try {
                $id = SettlementBuilder::build($sellerId, $data['month']);
                $made++;
                AdminLog::record('SETTLEMENT', '정산서 생성', ['Settlement', $id], $data['month']);
            } catch (ValidationException $e) {
                if (isset($data['seller_id'])) {
                    throw $e;
                }
            }
        }
        if ($made === 0) {
            throw ValidationException::withMessages(['month' => $data['month'].' 에 정산할 주문이 없습니다.']);
        }

        return response()->json(['message' => "정산서 {$made}건을 만들었습니다."]);
    }

    public function approve(int $settlement)
    {
        return $this->move($settlement, ['PENDING', 'ON_HOLD'], ['settlement_status' => 'APPROVED', 'approved_by_admin_id' => Auth::guard('admin')->id(), 'approved_at' => now(), 'hold_reason' => null], '정산 승인');
    }

    public function hold(Request $request, int $settlement)
    {
        $data = $request->validate(['hold_reason' => ['required', 'string', 'max:300']], ['hold_reason.required' => '보류 사유를 입력해 주세요.']);

        return $this->move($settlement, ['PENDING', 'APPROVED', 'FAILED'], ['settlement_status' => 'ON_HOLD', 'hold_reason' => $data['hold_reason']], '정산 보류', $data['hold_reason']);
    }

    public function pay(int $settlement)
    {
        return $this->move($settlement, ['APPROVED'], ['settlement_status' => 'PAID', 'completed_at' => now(), 'failure_reason' => null], '정산 지급 완료');
    }

    public function fail(Request $request, int $settlement)
    {
        $data = $request->validate(['failure_reason' => ['required', 'string', 'max:300']], ['failure_reason.required' => '실패 사유를 입력해 주세요.']);

        return $this->move($settlement, ['APPROVED'], ['settlement_status' => 'FAILED', 'failure_reason' => $data['failure_reason']], '정산 지급 실패', $data['failure_reason']);
    }

    public function retry(int $settlement)
    {
        return $this->move($settlement, ['FAILED'], ['settlement_status' => 'APPROVED', 'failure_reason' => null], '정산 지급 재시도');
    }

    public function refresh(int $settlement)
    {
        $row = DB::table('settlements')->where('id', $settlement)->first();
        abort_unless($row, 404);
        if (! in_array($row->settlement_status, ['PENDING', 'ON_HOLD'], true)) {
            throw ValidationException::withMessages(['settlement' => '승인 전(정산 예정·보류) 정산서만 환불을 다시 반영할 수 있습니다.']);
        }
        SettlementBuilder::refreshRefunds($settlement);
        AdminLog::record('SETTLEMENT', '환불 재반영', ['Settlement', $settlement]);

        return response()->json(['message' => '환불 내역을 다시 반영했습니다.']);
    }

    public function statement(int $settlement)
    {
        $s = DB::table('settlements')->join('sellers', 'sellers.id', '=', 'settlements.seller_id')->where('settlements.id', $settlement)->first(['settlements.*', 'sellers.seller_name']);
        abort_unless($s, 404);
        $rows = DB::table('settlement_items')->join('order_items', 'order_items.id', '=', 'settlement_items.order_item_id')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('settlement_id', $settlement)
            ->get(['orders.order_number', 'order_items.product_name', 'settlement_items.sales_amount', 'settlement_items.commission_rate', 'settlement_items.commission_amount', 'settlement_items.refund_amount', 'settlement_items.settlement_amount'])
            ->map(fn ($r) => [$r->order_number, $r->product_name, $r->sales_amount, $r->commission_rate, $r->commission_amount, $r->refund_amount, $r->settlement_amount]);

        return AdminPage::csv("settlement-{$s->id}.csv", ['주문번호', '상품', '판매금액', '수수료율(%)', '수수료', '환불', '정산금액'], $rows);
    }

    public function export(Request $request)
    {
        $query = DB::table('settlements')->join('sellers', 'sellers.id', '=', 'settlements.seller_id')->orderByDesc('settlements.id')->limit(10000);
        if (isset(SettlementBuilder::STATUSES[$request->query('tab')])) {
            $query->where('settlements.settlement_status', $request->query('tab'));
        }

        return AdminPage::csv('settlements.csv', ['번호', '판매자', '정산 월', '판매금액', '환불', '수수료', '정산금액', '상태'],
            $query->get(['settlements.*', 'sellers.seller_name'])->map(fn ($s) => [$s->id, $s->seller_name, AdminPage::date($s->period_start_at, 'Y-m'), $s->total_sales_amount, $s->refund_amount, $s->commission_amount, $s->settlement_amount, SettlementBuilder::STATUSES[$s->settlement_status] ?? $s->settlement_status]));
    }

    public function setSellerRate(Request $request, int $seller)
    {
        $data = $request->validate(['rate' => ['nullable', 'numeric', 'min:0', 'max:100']], ['rate.numeric' => '수수료율은 0~100 사이 숫자로 입력해 주세요.']);
        abort_unless(DB::table('sellers')->where('id', $seller)->exists(), 404);
        DB::table('sellers')->where('id', $seller)->update(['commission_rate' => $data['rate'] ?? null, 'updated_at' => now()]);
        AdminLog::record('SETTING', '판매자 수수료율 변경', ['Seller', $seller], ($data['rate'] ?? '기본값').'%', AdminLog::reason());

        return response()->json(['message' => '수수료율을 저장했습니다. 이미 만들어진 정산서에는 영향이 없습니다.']);
    }

    public function setCategoryRate(Request $request, int $category)
    {
        $data = $request->validate(['rate' => ['nullable', 'numeric', 'min:0', 'max:100']], ['rate.numeric' => '수수료율은 0~100 사이 숫자로 입력해 주세요.']);
        abort_unless(DB::table('categories')->where('id', $category)->exists(), 404);
        DB::table('categories')->where('id', $category)->update(['commission_rate' => $data['rate'] ?? null, 'updated_at' => now()]);
        AdminLog::record('SETTING', '카테고리 수수료율 변경', ['Category', $category], ($data['rate'] ?? '기본값').'%', AdminLog::reason());

        return response()->json(['message' => '수수료율을 저장했습니다. 이미 만들어진 정산서에는 영향이 없습니다.']);
    }

    private function rates(Request $request, array $tabs)
    {
        $mode = $request->query('by') === 'category' ? 'category' : 'seller';
        $field = fn ($value) => [['name' => 'rate', 'label' => '수수료율(%) — 비우면 기본값 사용', 'type' => 'number', 'value' => $value]];

        if ($mode === 'category') {
            $query = DB::table('categories')->orderBy('id');
            $list = AdminPage::paginate($query, fn ($c) => ['id' => $c->id, 'name' => $c->category_name, 'rate' => $c->commission_rate !== null ? $c->commission_rate.'%' : '기본값', '_actions' => [['label' => '수수료율 변경', 'url' => "/admin/settlements/rates/categories/{$c->id}", 'reason' => true, 'fields' => $field($c->commission_rate)]]]);
            $columns = [['key' => 'name', 'label' => '카테고리'], ['key' => 'rate', 'label' => '수수료율']];
        } else {
            $query = DB::table('sellers')->whereNull('deleted_at')->orderBy('id');
            $list = AdminPage::paginate($query, fn ($s) => ['id' => $s->id, 'name' => $s->seller_name, 'rate' => $s->commission_rate !== null ? $s->commission_rate.'%' : '기본값', '_actions' => [['label' => '수수료율 변경', 'url' => "/admin/settlements/rates/sellers/{$s->id}", 'reason' => true, 'fields' => $field($s->commission_rate)]]]);
            $columns = [['key' => 'name', 'label' => '판매자'], ['key' => 'rate', 'label' => '수수료율']];
        }

        return AdminPage::render('AdminList', [
            'section' => 'settlements', 'title' => '수수료 설정', 'tabs' => $tabs,
            'subtitle' => '기본 수수료는 현재 '.rtrim(rtrim(number_format(SettlementBuilder::defaultRate(), 2), '0'), '.').'% 입니다. 판매자 설정이 카테고리 설정보다 우선합니다. 이미 만든 정산서에는 적용되지 않습니다.',
            'filters' => [['name' => 'by', 'label' => '기준', 'type' => 'select', 'options' => AdminPage::options(['seller' => '판매자별', 'category' => '카테고리별'], false)]],
            'query' => ['tab' => 'rates', 'by' => $mode], 'columns' => $columns,
        ] + $list);
    }

    private function sales(Request $request, array $tabs)
    {
        $query = DB::table('sellers')->whereNull('sellers.deleted_at')
            ->leftJoin('stores', 'stores.seller_id', '=', 'sellers.id')
            ->leftJoin('order_items', 'order_items.store_id', '=', 'stores.id')
            ->leftJoin('orders', fn ($j) => $j->on('orders.id', '=', 'order_items.order_id')->whereNotIn('orders.order_status', ['PENDING_PAYMENT', 'CANCELED']))
            ->groupBy('sellers.id', 'sellers.seller_name')
            ->selectRaw('sellers.id, sellers.seller_name, count(distinct orders.id) as order_count, coalesce(sum(case when orders.id is not null then order_items.item_amount end),0) as sales')
            ->orderByDesc('sales');

        $list = AdminPage::paginate(DB::query()->fromSub($query, 't'), fn ($r) => ['id' => $r->id, 'seller' => $r->seller_name, 'sellerHref' => "/admin/sellers/{$r->id}", 'orders' => $r->order_count, 'sales' => $r->sales]);

        return AdminPage::render('AdminList', [
            'section' => 'settlements', 'title' => '판매자별 매출', 'tabs' => $tabs, 'subtitle' => '취소된 주문과 결제 전 주문은 제외한 누적 매출입니다.', 'query' => ['tab' => 'sales'],
            'columns' => [['key' => 'seller', 'label' => '판매자', 'type' => 'link'], ['key' => 'orders', 'label' => '주문 수'], ['key' => 'sales', 'label' => '누적 매출', 'type' => 'money']],
        ] + $list);
    }

    private function tabs(string $tab): array
    {
        $map = ['all' => '전체 정산'] + SettlementBuilder::STATUSES + ['sales' => '판매자별 매출', 'rates' => '수수료 설정'];

        return collect($map)->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/settlements?tab=$key", 'active' => $tab === $key])->values()->all();
    }

    private function generateAction(): array
    {
        return ['label' => '정산서 만들기', 'url' => '/admin/settlements/generate', 'fields' => [
            ['name' => 'month', 'label' => '정산 월 (예: 2026-12)', 'required' => true, 'value' => now()->subMonth()->format('Y-m')],
            ['name' => 'seller_id', 'label' => '판매자', 'type' => 'select', 'options' => array_merge([['value' => '', 'label' => '승인된 판매자 전체']], DB::table('sellers')->where('status', 'APPROVED')->orderBy('seller_name')->get(['id', 'seller_name'])->map(fn ($s) => ['value' => (string) $s->id, 'label' => $s->seller_name])->all())],
        ]];
    }

    private function actions(object $s): array
    {
        $id = $s->id;
        $a = [];
        $status = $s->settlement_status;
        if (in_array($status, ['PENDING', 'ON_HOLD'], true)) {
            $a[] = ['label' => '승인', 'url' => "/admin/settlements/$id/approve", 'reason' => true];
            $a[] = ['label' => '환불 재반영', 'url' => "/admin/settlements/$id/refresh"];
        }
        if (in_array($status, ['PENDING', 'APPROVED', 'FAILED'], true)) {
            $a[] = ['label' => '보류', 'url' => "/admin/settlements/$id/hold", 'reason' => true, 'fields' => [['name' => 'hold_reason', 'label' => '보류 사유', 'type' => 'textarea', 'required' => true]]];
        }
        if ($status === 'APPROVED') {
            $a[] = ['label' => '지급 완료', 'url' => "/admin/settlements/$id/pay", 'reason' => true, 'confirm' => '실제로 판매자 계좌에 송금한 뒤 눌러 주세요.'];
            $a[] = ['label' => '지급 실패', 'url' => "/admin/settlements/$id/fail", 'danger' => true, 'reason' => true, 'fields' => [['name' => 'failure_reason', 'label' => '실패 사유', 'type' => 'textarea', 'required' => true]]];
        }
        if ($status === 'FAILED') {
            $a[] = ['label' => '다시 지급 진행', 'url' => "/admin/settlements/$id/retry", 'reason' => true];
        }

        return $a;
    }

    private function move(int $id, array $from, array $changes, string $label, ?string $detail = null)
    {
        $row = DB::table('settlements')->where('id', $id)->lockForUpdate()->first();
        abort_unless($row, 404);
        if (! in_array($row->settlement_status, $from, true)) {
            throw ValidationException::withMessages(['settlement' => '현재 상태('.(SettlementBuilder::STATUSES[$row->settlement_status] ?? $row->settlement_status).')에서는 할 수 없는 작업입니다.']);
        }
        DB::table('settlements')->where('id', $id)->update($changes + ['updated_at' => now()]);
        AdminLog::record('SETTLEMENT', $label, ['Settlement', $id], $detail, AdminLog::reason());

        return response()->json(['message' => $label.' 처리했습니다.']);
    }
}
