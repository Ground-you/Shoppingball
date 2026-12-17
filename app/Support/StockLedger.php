<?php

namespace App\Support;

use App\Models\ProductSku;
use Illuminate\Support\Facades\DB;

class StockLedger
{
    public static function write(ProductSku $sku, int $before, string $reason, ?int $memberId = null): void
    {
        $change = (int) $sku->stock_quantity - $before;

        if ($change === 0) {
            return;
        }

        DB::table('stock_histories')->insert([
            'product_sku_id' => $sku->id,
            'seller_member_id' => $memberId,
            'change_quantity' => $change,
            'balance' => (int) $sku->stock_quantity,
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }
}
