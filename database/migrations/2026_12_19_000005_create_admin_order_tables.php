<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 관리자 메모. 주문·구매자·클레임 등 어느 대상에나 남길 수 있다.
        Schema::create('admin_memos', function (Blueprint $table) {
            $table->id();
            $table->string('target_type', 30)->comment('Order / Buyer / OrderClaim / Report 등');
            $table->unsignedBigInteger('target_id');
            $table->text('memo');
            $table->foreignId('admin_account_id')->nullable()->constrained('admin_accounts')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['target_type', 'target_id']);
        });

        // 배송 사고(분실·파손·배송 실패·오배송) 접수
        Schema::create('shipment_incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20)->comment('LOST(분실) / DAMAGED(파손) / FAILED(배송 실패) / WRONG(오배송)');
            $table->string('detail', 500)->nullable();
            $table->string('status', 20)->default('OPEN')->comment('OPEN(접수) / RESOLVED(처리 완료)');
            $table->string('resolution', 500)->nullable();
            $table->foreignId('admin_account_id')->nullable()->constrained('admin_accounts')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_incidents');
        Schema::dropIfExists('admin_memos');
    }
};
