<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 판매자별·카테고리별 수수료율(%). 비어 있으면 상위 설정을 따른다.
        Schema::table('sellers', function (Blueprint $table) {
            $table->decimal('commission_rate', 5, 2)->nullable()->after('settlement_account_holder')->comment('판매자별 수수료율(%). 비우면 카테고리·기본 수수료를 따른다');
        });
        Schema::table('categories', function (Blueprint $table) {
            $table->decimal('commission_rate', 5, 2)->nullable()->after('display_order')->comment('카테고리별 수수료율(%). 비우면 기본 수수료를 따른다');
        });
        Schema::table('settlements', function (Blueprint $table) {
            $table->string('hold_reason', 300)->nullable()->comment('보류 사유');
            $table->string('failure_reason', 300)->nullable()->comment('지급 실패 사유');
            $table->string('memo', 500)->nullable()->comment('관리자 메모');
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique()->comment('할인 코드');
            $table->string('name', 100)->comment('쿠폰명');
            $table->foreignId('seller_id')->nullable()->constrained()->nullOnDelete()->comment('비우면 전체(쇼핑몰) 쿠폰, 값이 있으면 그 판매자 상품에만');
            $table->string('discount_type', 10)->comment('RATE(정률 %) / AMOUNT(정액 원)');
            $table->decimal('discount_value', 12, 2);
            $table->decimal('min_order_amount', 12, 2)->default(0)->comment('최소 주문 금액');
            $table->decimal('max_discount_amount', 12, 2)->nullable()->comment('정률 쿠폰의 최대 할인 금액');
            $table->unsignedInteger('total_quantity')->nullable()->comment('발급 수량. 비우면 무제한');
            $table->unsignedInteger('used_count')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('status', 10)->default('ACTIVE')->comment('ACTIVE / STOPPED');
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admin_accounts')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('coupon_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('buyer_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->timestamp('used_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coupon_usages');
        Schema::dropIfExists('coupons');
        Schema::table('settlements', fn (Blueprint $t) => $t->dropColumn(['hold_reason', 'failure_reason', 'memo']));
        Schema::table('categories', fn (Blueprint $t) => $t->dropColumn('commission_rate'));
        Schema::table('sellers', fn (Blueprint $t) => $t->dropColumn('commission_rate'));
    }
};
