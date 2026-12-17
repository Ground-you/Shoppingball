<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('buyers', function (Blueprint $table) {
            $table->string('profile_image_url', 500)->nullable()->after('phone');
            $table->date('birth_date')->nullable()->after('profile_image_url');
            $table->timestamp('phone_verified_at')->nullable()->after('email_verified_at');
            $table->string('remember_token', 100)->nullable();
        });

        Schema::table('seller_members', function (Blueprint $table) {
            $table->timestamp('email_verified_at')->nullable()->after('status');
            $table->string('remember_token', 100)->nullable();
        });

        Schema::table('buyer_addresses', function (Blueprint $table) {
            $table->string('entrance_note', 100)->nullable()->after('address_line2');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->timestamp('discount_starts_at')->nullable()->after('sale_price');
            $table->timestamp('discount_ends_at')->nullable()->after('discount_starts_at');
        });

        Schema::table('product_skus', function (Blueprint $table) {
            $table->string('option_group', 50)->nullable()->after('option_name');
            $table->string('image_url', 500)->nullable()->after('option_group');
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->string('delay_reason', 200)->nullable()->after('tracking_number');
        });

        Schema::create('wishlists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('buyer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['buyer_id', 'product_id']);
        });

        Schema::create('review_helpfuls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_id')->constrained()->cascadeOnDelete();
            $table->foreignId('buyer_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['review_id', 'buyer_id']);
        });

        Schema::create('stock_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_sku_id')->constrained()->cascadeOnDelete();
            $table->foreignId('seller_member_id')->nullable()->constrained('seller_members')->nullOnDelete();
            $table->integer('change_quantity');
            $table->integer('balance');
            $table->string('reason', 100);
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('verification_codes', function (Blueprint $table) {
            $table->id();
            $table->string('channel', 20);
            $table->string('target', 150);
            $table->string('purpose', 30);
            $table->string('code', 6);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verification_codes');
        Schema::dropIfExists('stock_histories');
        Schema::dropIfExists('review_helpfuls');
        Schema::dropIfExists('wishlists');

        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn('delay_reason');
        });
        Schema::table('product_skus', function (Blueprint $table) {
            $table->dropColumn(['option_group', 'image_url']);
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['discount_starts_at', 'discount_ends_at']);
        });
        Schema::table('buyer_addresses', function (Blueprint $table) {
            $table->dropColumn('entrance_note');
        });
        Schema::table('seller_members', function (Blueprint $table) {
            $table->dropColumn(['email_verified_at', 'remember_token']);
        });
        Schema::table('buyers', function (Blueprint $table) {
            $table->dropColumn(['profile_image_url', 'birth_date', 'phone_verified_at', 'remember_token']);
        });
    }
};
