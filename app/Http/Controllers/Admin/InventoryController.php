<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductSku;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\StockLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventoryController extends Controller
{
    public const LOW_STOCK = 5;

    private const SKU_STATUS = ['ON_SALE' => '판매 중', 'SOLD_OUT' => '품절', 'STOPPED' => '판매 중지'];

    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), ['low', 'soldout', 'stopped'], true) ? $request->query('tab') : 'all';
        $labels = ['all' => '전체 재고', 'low' => '재고 부족 ('.self::LOW_STOCK.'개 이하)', 'soldout' => '품절', 'stopped' => '판매 중지 상품'];
        $tabs = collect($labels)->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/inventory?tab=$key", 'active' => $tab === $key])->values()->all();

        $query = DB::table('product_skus')
            ->join('products', 'products.id', '=', 'product_skus.product_id')
            ->join('stores', 'stores.id', '=', 'products.store_id')
            ->join('sellers', 'sellers.id', '=', 'stores.seller_id')
            ->whereNull('product_skus.deleted_at')->whereNull('products.deleted_at')->where('products.sale_status', '!=', 'DRAFT')
            ->select('product_skus.*', 'products.product_name', 'products.sale_status as product_status', 'sellers.seller_name', 'sellers.id as seller_id')
            ->orderBy('product_skus.stock_quantity')->orderByDesc('product_skus.id');

        match ($tab) {
            'low' => $query->where('product_skus.stock_quantity', '>', 0)->where('product_skus.stock_quantity', '<=', self::LOW_STOCK),
            'soldout' => $query->where(fn ($q) => $q->where('product_skus.stock_quantity', '<=', 0)->orWhere('product_skus.status', 'SOLD_OUT')),
            'stopped' => $query->where(fn ($q) => $q->where('products.sale_status', 'STOPPED')->orWhere('product_skus.status', 'STOPPED')),
            default => null,
        };
        if ($request->filled('seller')) {
            $query->where('sellers.id', (int) $request->query('seller'));
        }
        if ($request->filled('q')) {
            $term = '%'.addcslashes(trim($request->query('q')), '%_\\').'%';
            $query->where(fn ($q) => $q->where('products.product_name', 'ilike', $term)->orWhere('product_skus.option_name', 'ilike', $term)->orWhere('product_skus.sku_code', 'ilike', $term));
        }

        $list = AdminPage::paginate($query, fn ($s) => [
            'id' => $s->id, 'seller' => $s->seller_name, 'sellerHref' => "/admin/sellers/{$s->seller_id}", 'product' => $s->product_name, 'productHref' => "/admin/products/{$s->product_id}",
            'option' => $s->option_name, 'sku_code' => $s->sku_code, 'stock' => $s->stock_quantity,
            'status' => $this->badge($s),
            '_actions' => [
                ['label' => '재고 수정', 'url' => "/admin/inventory/{$s->id}", 'reason' => true, 'fields' => [['name' => 'stock_quantity', 'label' => '바꿀 재고 수량', 'type' => 'number', 'value' => $s->stock_quantity, 'required' => true]]],
                ['label' => '변경 이력', 'url' => "/admin/inventory/{$s->id}/history", 'method' => 'get'],
            ],
        ]);
        // 변경 이력은 링크로 연다.
        foreach ($list['rows'] as &$row) {
            $row['_actions'] = [$row['_actions'][0]];
            $row['history'] = '이력 보기';
            $row['historyHref'] = "/admin/inventory/{$row['id']}";
        }
        unset($row);

        return AdminPage::render('AdminList', [
            'section' => 'inventory', 'title' => '재고 관리', 'tabs' => $tabs,
            'subtitle' => '전체 판매자의 옵션별 재고입니다. 수정하면 변경 이력에 사유와 함께 남습니다.',
            'filters' => [['name' => 'q', 'label' => '검색', 'placeholder' => '상품, 옵션, SKU'], ['name' => 'seller', 'label' => '판매자', 'type' => 'select', 'options' => AdminPage::options(DB::table('sellers')->orderBy('seller_name')->pluck('seller_name', 'id')->all())]],
            'query' => $request->only(['tab', 'q', 'seller']),
            'columns' => [['key' => 'seller', 'label' => '판매자', 'type' => 'link'], ['key' => 'product', 'label' => '상품', 'type' => 'link'], ['key' => 'option', 'label' => '옵션'], ['key' => 'sku_code', 'label' => 'SKU'], ['key' => 'stock', 'label' => '재고'], ['key' => 'status', 'label' => '상태', 'type' => 'badge'], ['key' => 'history', 'label' => '이력', 'type' => 'link']],
            'exportUrl' => '/admin/inventory/export?'.http_build_query($request->only(['tab', 'q', 'seller'])),
        ] + $list);
    }

    public function history(int $sku)
    {
        $s = DB::table('product_skus')->join('products', 'products.id', '=', 'product_skus.product_id')->where('product_skus.id', $sku)->select('product_skus.*', 'products.product_name')->first() ?? abort(404);
        $logs = DB::table('stock_histories')->leftJoin('seller_members', 'seller_members.id', '=', 'stock_histories.seller_member_id')->where('product_sku_id', $sku)
            ->orderByDesc('stock_histories.id')->limit(100)->get(['stock_histories.*', 'seller_members.member_name']);

        return AdminPage::render('AdminDetail', [
            'section' => 'inventory', 'title' => "{$s->product_name} / {$s->option_name}", 'back' => ['label' => '재고 목록', 'href' => '/admin/inventory'],
            'sections' => [
                ['title' => '현재 재고', 'kv' => [['label' => '재고', 'value' => $s->stock_quantity.'개'], ['label' => '상태', 'value' => self::SKU_STATUS[$s->status] ?? $s->status], ['label' => 'SKU', 'value' => $s->sku_code]]],
                ['title' => '재고 변경 이력 (최근 100건)', 'columns' => [['key' => 'at', 'label' => '일시'], ['key' => 'change', 'label' => '변경'], ['key' => 'balance', 'label' => '변경 후'], ['key' => 'who', 'label' => '변경자'], ['key' => 'reason', 'label' => '사유']],
                    'rows' => $logs->map(fn ($l) => ['id' => $l->id, 'at' => AdminPage::date($l->created_at, 'Y-m-d H:i:s'), 'change' => ($l->change_quantity > 0 ? '+' : '').$l->change_quantity, 'balance' => $l->balance, 'who' => $l->member_name ?? (str_starts_with($l->reason, '관리자') ? '관리자' : '시스템'), 'reason' => $l->reason])->all()],
            ],
        ]);
    }

    public function update(Request $request, ProductSku $sku)
    {
        $data = $request->validate(['stock_quantity' => ['required', 'integer', 'min:0', 'max:1000000']], ['stock_quantity.required' => '재고 수량을 입력해 주세요.', 'stock_quantity.min' => '재고는 0개 이상이어야 합니다.']);
        $before = (int) $sku->stock_quantity;
        $sku->stock_quantity = (int) $data['stock_quantity'];
        if ($before <= 0 && $sku->stock_quantity > 0 && $sku->status === 'SOLD_OUT') {
            $sku->status = 'ON_SALE';
        }
        $sku->save();
        StockLedger::write($sku, $before, '관리자 수정: '.(AdminLog::reason() ?? '사유 없음'));
        AdminLog::record('PRODUCT', '재고 수량 수정', $sku, "{$before} → {$sku->stock_quantity}", AdminLog::reason());

        return response()->json(['message' => '재고를 바꿨습니다.']);
    }

    public function export(Request $request)
    {
        $request->query->set('page', 1);
        $rows = DB::table('product_skus')->join('products', 'products.id', '=', 'product_skus.product_id')->join('stores', 'stores.id', '=', 'products.store_id')->join('sellers', 'sellers.id', '=', 'stores.seller_id')
            ->whereNull('product_skus.deleted_at')->whereNull('products.deleted_at')->orderBy('sellers.seller_name')->limit(10000)
            ->get(['sellers.seller_name', 'products.product_name', 'product_skus.option_name', 'product_skus.sku_code', 'product_skus.stock_quantity', 'product_skus.status'])
            ->map(fn ($r) => [$r->seller_name, $r->product_name, $r->option_name, $r->sku_code, $r->stock_quantity, self::SKU_STATUS[$r->status] ?? $r->status]);

        return AdminPage::csv('inventory.csv', ['판매자', '상품', '옵션', 'SKU', '재고', '상태'], $rows);
    }

    private function badge(object $s): array
    {
        if ($s->product_status === 'STOPPED' || $s->status === 'STOPPED') {
            return AdminPage::badge('판매 중지', 'info');
        }
        if ($s->stock_quantity <= 0 || $s->status === 'SOLD_OUT') {
            return AdminPage::badge('품절', 'bad');
        }
        if ($s->stock_quantity <= self::LOW_STOCK) {
            return AdminPage::badge('재고 부족', 'warn');
        }

        return AdminPage::badge('판매 중', 'ok');
    }
}
