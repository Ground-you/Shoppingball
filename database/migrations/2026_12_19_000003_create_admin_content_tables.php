<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banners', function (Blueprint $table) {
            $table->id();
            $table->string('placement', 20)->default('MAIN')->comment('MAIN(메인 배너) / POPUP(팝업)');
            $table->string('title', 200);
            $table->string('image_url', 500);
            $table->string('link_url', 500)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_public')->default(true);
            $table->integer('display_order')->default(0);
            $table->timestamps();
            $table->index(['placement', 'is_public']);
        });

        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20)->default('EVENT')->comment('EVENT(이벤트) / EXHIBITION(기획전)');
            $table->string('title', 200);
            $table->string('summary', 300)->nullable();
            $table->text('content')->nullable();
            $table->string('image_url', 500)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_public')->default(true);
            $table->timestamp('ended_at')->nullable()->comment('관리자가 직접 종료한 일시');
            $table->timestamps();
        });

        Schema::create('content_images', function (Blueprint $table) {
            $table->id();
            $table->string('image_url', 500);
            $table->string('name', 200)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_images');
        Schema::dropIfExists('events');
        Schema::dropIfExists('banners');
    }
};
