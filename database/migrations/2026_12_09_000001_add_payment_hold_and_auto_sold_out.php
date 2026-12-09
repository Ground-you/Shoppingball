<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // 결제 진행 중(PENDING_PAYMENT)인 주문이 재고를 잡아 두는 마감 시각
            $table->timestamp('payment_expires_at')->nullable()->after('ordered_at');
        });

        // 재고가 0인데 판매중으로 남아 있던 옵션은 품절로 맞춘다.
        DB::table('product_skus')
            ->where('stock_quantity', '<=', 0)
            ->where('status', 'ON_SALE')
            ->update(['status' => 'SOLD_OUT']);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('payment_expires_at');
        });
    }
};
