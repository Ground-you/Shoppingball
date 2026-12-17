<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_accounts', function (Blueprint $table) {
            $table->string('role', 20)->default('MANAGER')->after('email')->comment('SUPER(최고 관리자) / MANAGER(일반 관리자)');
            $table->json('permissions')->nullable()->after('role')->comment('접근 가능한 메뉴 키 목록');
            $table->unsignedSmallInteger('failed_logins')->default(0)->after('status');
            $table->timestamp('locked_at')->nullable()->after('failed_logins');
            $table->timestamp('password_changed_at')->nullable()->after('last_login_at');
            $table->string('remember_token', 100)->nullable();
        });

        Schema::create('admin_login_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('admin_account_id')->nullable()->constrained('admin_accounts')->nullOnDelete();
            $table->string('login_id', 50);
            $table->boolean('success')->default(false);
            $table->string('failure_reason', 100)->nullable();
            $table->string('session_id', 100)->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->string('device', 200)->nullable();
            $table->timestamp('revoked_at')->nullable()->comment('다른 기기 로그아웃 처리 일시');
            $table->timestamp('logged_out_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('admin_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('admin_account_id')->nullable()->constrained('admin_accounts')->nullOnDelete();
            $table->string('admin_name', 50)->nullable();
            $table->string('category', 30)->comment('ACCOUNT / SELLER / PRODUCT / ORDER / REFUND / MEMBER / SETTLEMENT / SETTING / CONTENT 등');
            $table->string('action', 100);
            $table->string('target_type', 50)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->text('detail')->nullable();
            $table->string('reason', 200)->nullable()->comment('작업 사유');
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['category', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_activity_logs');
        Schema::dropIfExists('admin_login_logs');
        Schema::table('admin_accounts', function (Blueprint $table) {
            $table->dropColumn(['role', 'permissions', 'failed_logins', 'locked_at', 'password_changed_at', 'remember_token']);
        });
    }
};
