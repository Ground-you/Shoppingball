<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Models\ProductSku;
use App\Support\ProductView;
use App\Support\SellerContext;
use App\Support\SellerPage;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InventoryController extends Controller
{
    public function index()
    {
        $store = SellerContext::store();
        $rows = ProductSku::query()
            ->with(['product'])
            ->whereHas('product', fn ($query) => $query->where('store_id', $store->id))
            ->get()
            ->sortBy(fn (ProductSku $sku) => sprintf('%s-%04d', $sku->product?->product_name, $sku->sort_order))
            ->map(fn (ProductSku $sku) => $this->present($sku))
            ->values()
            ->all();

        return SellerPage::render('SellerInventory', [
            'section' => 'inventory',
            'rows' => $rows,
            'history' => \Illuminate\Support\Facades\DB::table('stock_histories')
                ->join('product_skus', 'product_skus.id', '=', 'stock_histories.product_sku_id')
                ->join('products', 'products.id', '=', 'product_skus.product_id')
                ->where('products.store_id', $store->id)
                ->orderByDesc('stock_histories.id')
                ->limit(20)
                ->get(['products.product_name as product', 'product_skus.option_name as option', 'stock_histories.change_quantity as change', 'stock_histories.balance', 'stock_histories.reason', 'stock_histories.created_at as at'])
                ->map(fn ($row) => [
                    'product' => $row->product,
                    'option' => $row->option,
                    'change' => (int) $row->change,
                    'balance' => (int) $row->balance,
                    'reason' => $row->reason,
                    'at' => \Illuminate\Support\Carbon::parse($row->at)->format('m-d H:i'),
                ])
                ->all(),
            'low' => collect($rows)->filter(fn ($row) => $row['low'])->count(),
        ]);
    }

    public function update(Request $request, ProductSku $sku)
    {
        $store = SellerContext::store();
        $sku->load('product');
        abort_unless($sku->product && $sku->product->store_id === $store->id, 404);

        $data = $request->validate([
            'action' => ['required', Rule::in(['set', 'add', 'subtract', 'sold_out', 'restock'])],
            'quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ], [
            'quantity.min' => '재고는 0 이상이어야 합니다.',
        ]);

        $quantity = (int) ($data['quantity'] ?? 1);
        $before = (int) $sku->stock_quantity;
        $wasEmpty = $sku->stock_quantity < 1;

        if ($data['action'] === 'set') {
            if (! $request->exists('quantity')) {
                return response()->json(['message' => '재고 수량을 입력해 주세요.'], 422);
            }
            $sku->stock_quantity = $quantity;
        } elseif ($data['action'] === 'add') {
            $sku->stock_quantity += max($quantity, 1);
        } elseif ($data['action'] === 'subtract') {
            $sku->stock_quantity = max(0, $sku->stock_quantity - max($quantity, 1));
        } elseif ($data['action'] === 'sold_out') {
            $sku->status = 'SOLD_OUT';
        } elseif ($data['action'] === 'restock') {
            if ($sku->stock_quantity < 1) {
                return response()->json(['message' => '재고가 0개라 판매를 다시 시작할 수 없습니다. 재고를 먼저 채워 주세요.'], 422);
            }

            $sku->status = 'ON_SALE';
        }

        // 재고가 0이어서 자동으로 품절이 된 옵션에 재고를 채우면 다시 판매중으로 되돌린다.
        if ($wasEmpty && $sku->stock_quantity > 0 && $sku->status === 'SOLD_OUT' && in_array($data['action'], ['set', 'add'], true)) {
            $sku->status = 'ON_SALE';
        }

        $sku->save();
        \App\Support\StockLedger::write($sku, $before, '판매자 재고 수정', \App\Support\SellerContext::member()->id);

        return response()->json(['sku' => $this->present($sku)]);
    }

    private function present(ProductSku $sku): array
    {
        $soldOut = $sku->status === 'SOLD_OUT';

        return [
            'id' => $sku->id,
            'productId' => $sku->product_id,
            'productName' => $sku->product?->product_name,
            'optionName' => $sku->option_name,
            'skuCode' => $sku->sku_code,
            'stock' => $sku->stock_quantity,
            'soldOut' => $soldOut,
            'salePrice' => ProductView::skuSale($sku->product, $sku),
            'low' => $sku->stock_quantity <= 5 && ! $soldOut,
        ];
    }
}
