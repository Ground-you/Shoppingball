<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('buyers', function (Blueprint $table) {
            $table->string('status_reason', 300)->nullable()->after('status')->comment('정지·휴면 처리 사유');
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->timestamp('hidden_at')->nullable()->comment('관리자가 숨긴 일시. 값이 있으면 쇼핑몰에 보이지 않는다');
            $table->string('hidden_reason', 300)->nullable();
        });

        Schema::create('buyer_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('buyer_id')->constrained()->cascadeOnDelete();
            $table->string('title', 100);
            $table->text('body');
            $table->foreignId('admin_account_id')->nullable()->constrained('admin_accounts')->nullOnDelete();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('inquiries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('buyer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('seller_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category', 20)->default('ETC')->comment('ORDER / DELIVERY / REFUND / PRODUCT / ACCOUNT / ETC');
            $table->string('channel', 20)->default('ADMIN')->comment('접수 경로: SITE / PHONE / EMAIL / ADMIN');
            $table->string('title', 200);
            $table->text('content');
            $table->string('status', 20)->default('OPEN')->comment('OPEN(접수) / ANSWERED(답변 완료) / CLOSED(종료)');
            $table->text('answer')->nullable();
            $table->foreignId('answered_by_admin_id')->nullable()->constrained('admin_accounts')->nullOnDelete();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
            $table->index('status');
        });

        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->string('target_type', 20)->comment('REVIEW / PRODUCT / SELLER / BUYER / ORDER');
            $table->unsignedBigInteger('target_id');
            $table->string('kind', 20)->comment('ABUSE(욕설·비방) / FRAUD(사기·부정행위) / DISPUTE(분쟁) / ETC');
            $table->foreignId('reporter_buyer_id')->nullable()->constrained('buyers')->nullOnDelete();
            $table->string('detail', 1000)->nullable();
            $table->string('status', 20)->default('OPEN')->comment('OPEN(접수) / RESOLVED(조치 완료) / DISMISSED(기각)');
            $table->string('resolution', 500)->nullable();
            $table->foreignId('handled_by_admin_id')->nullable()->constrained('admin_accounts')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
            $table->index(['target_type', 'target_id']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
        Schema::dropIfExists('inquiries');
        Schema::dropIfExists('buyer_notices');
        Schema::table('reviews', fn (Blueprint $t) => $t->dropColumn(['hidden_at', 'hidden_reason']));
        Schema::table('buyers', fn (Blueprint $t) => $t->dropColumn('status_reason'));
    }
};
