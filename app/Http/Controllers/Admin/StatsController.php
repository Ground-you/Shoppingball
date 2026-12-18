<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminPage;
use App\Support\SettlementBuilder;
use App\Support\StatusLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StatsController extends Controller
{
    private const KINDS = ['sales' => '매출', 'sellers' => '판매자', 'products' => '상품', 'categories' => '카테고리', 'members' => '가입·회원', 'orders' => '주문·클레임', 'settlements' => '정산'];

    private const RANGES = [7 => '최근 7일', 30 => '최근 30일', 90 => '최근 90일', 365 => '최근 1년'];

    public function index(Request $request)
    {
        [$kind, $days] = $this->params($request);
        $data = $this->build($kind, now()->subDays($days - 1)->startOfDay(), $days);

        return AdminPage::render('AdminDashboard', [
            'section' => 'stats', 'title' => '통계 · '.self::KINDS[$kind], 'subtitle' => self::RANGES[$days].' 기준. 취소된 주문과 결제 전 주문은 매출에서 제외합니다.',
            'tabs' => collect(self::KINDS)->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/stats?kind=$key&days=$days", 'active' => $kind === $key])->values()->all(),
            'ranges' => collect(self::RANGES)->map(fn ($label, $d) => ['label' => $label, 'href' => "/admin/stats?kind=$kind&days=$d", 'active' => $days === $d])->values()->all(),
            'exportUrl' => "/admin/stats/export?kind=$kind&days=$days",
        ] + $data);
    }

    public function export(Request $request)
    {
        [$kind, $days] = $this->params($request);
        $table = $this->build($kind, now()->subDays($days - 1)->startOfDay(), $days)['tables'][0];

        return AdminPage::csv("stats-$kind.csv", array_column($table['columns'], 'label'), array_map(fn ($row) => array_map(fn ($c) => $row[$c['key']] ?? '', $table['columns']), $table['rows']));
    }

    private function params(Request $request): array
    {
        $kind = array_key_exists((string) $request->query('kind'), self::KINDS) ? $request->query('kind') : 'sales';
        $days = array_key_exists((int) $request->query('days'), self::RANGES) ? (int) $request->query('days') : 30;

        return [$kind, $days];
    }

    private function sold($since)
    {
        return DB::table('orders')->whereNotIn('orders.order_status', ['PENDING_PAYMENT', 'CANCELED'])->where('orders.ordered_at', '>=', $since);
    }

    private function card(string $label, $value, string $format = 'number', ?string $note = null): array
    {
        return ['label' => $label, 'value' => $value, 'format' => $format, 'note' => $note];
    }

    private function build(string $kind, $since, int $days): array
    {
        return $this->{$kind}($since, $days);
    }

    private function sales($since, int $days): array
    {
        $sum = $this->sold($since)->selectRaw('coalesce(sum(final_payment_amount),0) as s, count(*) as c')->first();
        $refund = (float) DB::table('refunds')->where('refund_status', 'COMPLETED')->where('created_at', '>=', $since)->sum('refund_amount');
        $byDay = $this->sold($since)->selectRaw("to_char(orders.ordered_at, 'YYYY-MM-DD') as d, sum(final_payment_amount) as s, count(*) as c")->groupBy('d')->orderBy('d')->get()->keyBy('d');
        $rows = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = now()->subDays($i)->format('Y-m-d');
            $rows[] = ['date' => $d, 'orders' => (int) ($byDay[$d]->c ?? 0), 'sales' => (float) ($byDay[$d]->s ?? 0)];
        }
        $chartRows = $days > 31 ? $this->byMonth($rows) : $rows;

        return [
            'cards' => [$this->card('매출', (float) $sum->s, 'money'), $this->card('주문 수', (int) $sum->c), $this->card('평균 주문 금액', $sum->c ? round($sum->s / $sum->c) : 0, 'money'), $this->card('환불 금액', $refund, 'money', '기간 내 완료된 환불')],
            'charts' => [['title' => '기간별 매출', 'format' => 'money', 'items' => array_map(fn ($r) => ['label' => $r['date'], 'value' => $r['sales']], $chartRows)]],
            'tables' => [['title' => '일자별 매출', 'columns' => [['key' => 'date', 'label' => '날짜'], ['key' => 'orders', 'label' => '주문 수'], ['key' => 'sales', 'label' => '매출', 'type' => 'money']], 'rows' => array_reverse($rows)]],
        ];
    }

    private function byMonth(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $m = substr($r['date'], 0, 7);
            $out[$m] = ['date' => $m, 'orders' => ($out[$m]['orders'] ?? 0) + $r['orders'], 'sales' => ($out[$m]['sales'] ?? 0) + $r['sales']];
        }

        return array_values($out);
    }

    private function sellers($since, int $days): array
    {
        $rows = $this->sold($since)->join('order_items', 'order_items.order_id', '=', 'orders.id')->join('stores', 'stores.id', '=', 'order_items.store_id')->join('sellers', 'sellers.id', '=', 'stores.seller_id')
            ->groupBy('sellers.id', 'sellers.seller_name')
            ->selectRaw('sellers.id, sellers.seller_name, count(distinct orders.id) as orders, sum(order_items.item_amount) as sales, count(distinct case when orders.order_status in (\'DELIVERED\',\'CONFIRMED\') then orders.id end) as delivered')
            ->orderByDesc('sales')->get();
        $claims = DB::table('order_claims')->join('order_items', 'order_items.order_id', '=', 'order_claims.order_id')->join('stores', 'stores.id', '=', 'order_items.store_id')->where('order_claims.requested_at', '>=', $since)
            ->groupBy('stores.seller_id')->selectRaw('stores.seller_id as id, count(distinct order_claims.id) as c')->pluck('c', 'id');
        $table = $rows->map(fn ($r) => ['seller' => $r->seller_name, 'sellerHref' => "/admin/sellers/{$r->id}", 'orders' => (int) $r->orders, 'sales' => (float) $r->sales, 'avg' => $r->orders ? round($r->sales / $r->orders) : 0,
            'claims' => (int) ($claims[$r->id] ?? 0), 'claimRate' => $r->orders ? round(($claims[$r->id] ?? 0) / $r->orders * 100, 1) : 0, 'deliveryRate' => $r->orders ? round($r->delivered / $r->orders * 100, 1) : 0])->all();

        return [
            'cards' => [$this->card('매출 발생 판매자', count($table)), $this->card('전체 판매자(승인)', DB::table('sellers')->where('status', 'APPROVED')->count())],
            'charts' => [['title' => '판매자별 매출 TOP 10', 'format' => 'money', 'items' => collect($table)->take(10)->map(fn ($r) => ['label' => $r['seller'], 'value' => $r['sales']])->all()]],
            'tables' => [['title' => '판매자 비교', 'columns' => [['key' => 'seller', 'label' => '판매자', 'type' => 'link'], ['key' => 'orders', 'label' => '주문 수'], ['key' => 'sales', 'label' => '매출', 'type' => 'money'], ['key' => 'avg', 'label' => '평균 주문', 'type' => 'money'],
                ['key' => 'claims', 'label' => '클레임 수'], ['key' => 'claimRate', 'label' => '클레임률', 'type' => 'percent'], ['key' => 'deliveryRate', 'label' => '배송 완료율', 'type' => 'percent']], 'rows' => $table]],
        ];
    }

    private function products($since, int $days): array
    {
        $rows = $this->sold($since)->join('order_items', 'order_items.order_id', '=', 'orders.id')->groupBy('order_items.product_name')
            ->selectRaw('order_items.product_name as name, sum(order_items.quantity) as qty, sum(order_items.item_amount) as sales')->orderByDesc('qty')->limit(50)->get();

        return [
            'cards' => [$this->card('판매된 상품 종류', $rows->count()), $this->card('판매 수량', (int) $rows->sum('qty'))],
            'charts' => [['title' => '인기 상품 TOP 10 (수량)', 'format' => 'number', 'items' => $rows->take(10)->map(fn ($r) => ['label' => $r->name, 'value' => (int) $r->qty])->all()], ['title' => '상품별 매출 TOP 10', 'format' => 'money', 'items' => $rows->sortByDesc('sales')->take(10)->map(fn ($r) => ['label' => $r->name, 'value' => (float) $r->sales])->values()->all()]],
            'tables' => [['title' => '상품별 판매 (상위 50)', 'columns' => [['key' => 'name', 'label' => '상품'], ['key' => 'qty', 'label' => '판매 수량'], ['key' => 'sales', 'label' => '매출', 'type' => 'money']], 'rows' => $rows->map(fn ($r) => ['name' => $r->name, 'qty' => (int) $r->qty, 'sales' => (float) $r->sales])->all()]],
        ];
    }

    private function categories($since, int $days): array
    {
        $rows = $this->sold($since)->join('order_items', 'order_items.order_id', '=', 'orders.id')->join('product_skus', 'product_skus.id', '=', 'order_items.product_sku_id')->join('products', 'products.id', '=', 'product_skus.product_id')->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->groupBy('categories.category_name')->selectRaw("coalesce(categories.category_name, '미분류') as name, sum(order_items.quantity) as qty, sum(order_items.item_amount) as sales")->orderByDesc('sales')->get();

        return [
            'cards' => [$this->card('매출이 있는 카테고리', $rows->count())],
            'charts' => [['title' => '카테고리별 매출', 'format' => 'money', 'items' => $rows->map(fn ($r) => ['label' => $r->name, 'value' => (float) $r->sales])->all()]],
            'tables' => [['title' => '카테고리별 판매', 'columns' => [['key' => 'name', 'label' => '카테고리'], ['key' => 'qty', 'label' => '판매 수량'], ['key' => 'sales', 'label' => '매출', 'type' => 'money']], 'rows' => $rows->map(fn ($r) => ['name' => $r->name, 'qty' => (int) $r->qty, 'sales' => (float) $r->sales])->all()]],
        ];
    }

    private function members($since, int $days): array
    {
        $byDay = DB::table('buyers')->where('created_at', '>=', $since)->selectRaw("to_char(created_at, 'YYYY-MM-DD') as d, count(*) as c")->groupBy('d')->pluck('c', 'd');
        $rows = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = now()->subDays($i)->format('Y-m-d');
            $rows[] = ['date' => $d, 'count' => (int) ($byDay[$d] ?? 0)];
        }
        $status = DB::table('buyers')->whereNull('deleted_at')->groupBy('status')->selectRaw('status, count(*) as c')->pluck('c', 'status');
        $chart = $days > 31 ? array_values(collect($rows)->groupBy(fn ($r) => substr($r['date'], 0, 7))->map(fn ($g, $m) => ['date' => $m, 'count' => $g->sum('count')])->all()) : $rows;

        return [
            'cards' => [$this->card('기간 내 가입', array_sum(array_column($rows, 'count'))), $this->card('정상 회원', (int) ($status['ACTIVE'] ?? 0)), $this->card('정지', (int) ($status['SUSPENDED'] ?? 0)), $this->card('휴면', (int) ($status['DORMANT'] ?? 0))],
            'charts' => [['title' => '기간별 가입자', 'format' => 'number', 'items' => array_map(fn ($r) => ['label' => $r['date'], 'value' => $r['count']], $chart)]],
            'tables' => [['title' => '일자별 가입', 'columns' => [['key' => 'date', 'label' => '날짜'], ['key' => 'count', 'label' => '가입자 수']], 'rows' => array_reverse($rows)]],
        ];
    }

    private function orders($since, int $days): array
    {
        $all = DB::table('orders')->where('order_status', '!=', 'PENDING_PAYMENT')->where('ordered_at', '>=', $since);
        $total = (clone $all)->count();
        $status = (clone $all)->groupBy('order_status')->selectRaw('order_status as s, count(*) as c')->pluck('c', 's');
        $claims = DB::table('order_claims')->where('requested_at', '>=', $since)->groupBy('claim_type')->selectRaw('claim_type as t, count(*) as c')->pluck('c', 't');
        $sales = (float) $this->sold($since)->sum('final_payment_amount');
        $refund = (float) DB::table('refunds')->where('refund_status', 'COMPLETED')->where('created_at', '>=', $since)->sum('refund_amount');
        $delivered = (int) (($status['DELIVERED'] ?? 0) + ($status['CONFIRMED'] ?? 0));
        $active = max(0, $total - (int) ($status['CANCELED'] ?? 0));
        $pct = fn ($n, $d) => $d > 0 ? round($n / $d * 100, 1) : 0;
        $rows = [
            ['name' => '전체 주문', 'value' => $total], ['name' => '취소 요청', 'value' => (int) ($claims['CANCEL'] ?? 0)], ['name' => '반품 요청', 'value' => (int) ($claims['RETURN'] ?? 0)], ['name' => '교환 요청', 'value' => (int) ($claims['EXCHANGE'] ?? 0)],
            ['name' => '취소된 주문', 'value' => (int) ($status['CANCELED'] ?? 0)], ['name' => '환불 금액(원)', 'value' => $refund], ['name' => '환불률(%)', 'value' => $pct($refund, $sales + $refund)], ['name' => '배송 완료율(%)', 'value' => $pct($delivered, $active)],
        ];

        return [
            'cards' => [$this->card('취소율', $pct($status['CANCELED'] ?? 0, $total), 'percent'), $this->card('클레임 요청', (int) $claims->sum()), $this->card('환불률', $pct($refund, $sales + $refund), 'percent', '환불액 ÷ (매출+환불)'), $this->card('배송 완료율', $pct($delivered, $active), 'percent')],
            'charts' => [['title' => '주문 상태 분포', 'format' => 'number', 'items' => collect($status)->map(fn ($c, $s) => ['label' => StatusLabel::name('order', $s), 'value' => (int) $c])->values()->all()],
                ['title' => '클레임 유형', 'format' => 'number', 'items' => collect($claims)->map(fn ($c, $t) => ['label' => AdminPage::claimType($t), 'value' => (int) $c])->values()->all()]],
            'tables' => [['title' => '주문·클레임 요약', 'columns' => [['key' => 'name', 'label' => '항목'], ['key' => 'value', 'label' => '값']], 'rows' => $rows]],
        ];
    }

    private function settlements($since, int $days): array
    {
        $rows = DB::table('settlements')->where('created_at', '>=', $since)->groupBy('settlement_status')->selectRaw('settlement_status as s, count(*) as c, sum(settlement_amount) as a, sum(commission_amount) as f')->get();
        $label = fn ($s) => SettlementBuilder::STATUSES[$s] ?? $s;

        return [
            'cards' => [$this->card('정산서', (int) $rows->sum('c')), $this->card('정산 금액 합계', (float) $rows->sum('a'), 'money'), $this->card('수수료 수익', (float) $rows->sum('f'), 'money')],
            'charts' => [['title' => '상태별 정산 금액', 'format' => 'money', 'items' => $rows->map(fn ($r) => ['label' => $label($r->s), 'value' => (float) $r->a])->all()]],
            'tables' => [['title' => '상태별 정산', 'columns' => [['key' => 'status', 'label' => '상태'], ['key' => 'count', 'label' => '건수'], ['key' => 'amount', 'label' => '정산 금액', 'type' => 'money'], ['key' => 'fee', 'label' => '수수료', 'type' => 'money']],
                'rows' => $rows->map(fn ($r) => ['status' => $label($r->s), 'count' => (int) $r->c, 'amount' => (float) $r->a, 'fee' => (float) $r->f])->all()]],
        ];
    }
}
