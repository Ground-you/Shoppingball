<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 구매자가 "구매하기"를 눌러 결제 화면에 들어간 순간부터 결제가 끝나거나 취소될 때까지 재고를 잡아 두는 표
        Schema::create('stock_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('buyer_id')->constrained('buyers')->cascadeOnDelete();
            $table->foreignId('product_sku_id')->constrained('product_skus')->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['buyer_id', 'product_sku_id']);
            $table->index(['product_sku_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_holds');
    }
};
