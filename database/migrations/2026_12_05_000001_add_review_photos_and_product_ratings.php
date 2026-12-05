<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->json('photos')->nullable()->after('content')->comment('후기 사진 URL 목록(최대 3장)');
        });

        // 목록에서 별점·후기 수를 빠르게 보여 주기 위해 상품에 집계 값을 둔다. (후기를 쓰거나 지울 때 갱신)
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('rating', 3, 1)->default(0)->after('sale_price')->comment('평균 별점(후기에서 집계)');
            $table->unsignedInteger('review_count')->default(0)->after('rating')->comment('후기 수(후기에서 집계)');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['rating', 'review_count']);
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropColumn('photos');
        });
    }
};
