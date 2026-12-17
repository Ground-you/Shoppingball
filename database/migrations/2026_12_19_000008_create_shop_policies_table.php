<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_policies', function (Blueprint $table) {
            $table->id();
            $table->string('policy_key', 50)->unique();
            $table->text('policy_value')->nullable();
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admin_accounts')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_policies');
    }
};
