<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 이전 버전에서 잠깐 쓰던 컬럼. 이미 마이그레이션을 실행한 환경에서만 지운다.
    public function up(): void
    {
        if (Schema::hasColumn('orders', 'payment_expires_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('payment_expires_at');
            });
        }
    }

    public function down(): void {}
};
