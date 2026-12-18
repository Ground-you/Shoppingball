<?php

use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\BuyerController;
use App\Http\Controllers\Admin\ClaimController;
use App\Http\Controllers\Admin\ContentController;
use App\Http\Controllers\Admin\CouponController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\EventController;
use App\Http\Controllers\Admin\InquiryController;
use App\Http\Controllers\Admin\InventoryController;
use App\Http\Controllers\Admin\LogController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\PolicyController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ReviewModerationController;
use App\Http\Controllers\Admin\SellerController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\SettlementController;
use App\Http\Controllers\Admin\ShipmentController;
use App\Http\Controllers\Admin\StatsController;
use App\Http\Controllers\PublicContentController;
use Illuminate\Support\Facades\Route;

// 구매자에게 보이는 공지·FAQ·이벤트 (관리자가 올린 내용)
Route::get('/notices', [PublicContentController::class, 'notices'])->name('notices');
Route::get('/faq', [PublicContentController::class, 'faq'])->name('faq');
Route::get('/events', [PublicContentController::class, 'events'])->name('events');

// 관리자 화면 라우트. bootstrap/app.php 에서 /admin 으로 불러온다.
Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.store');

    Route::middleware('admin.auth')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('/', [DashboardController::class, 'index'])->name('home');

        Route::get('/me', [AccountController::class, 'me'])->name('me');
        Route::post('/me/password', [AccountController::class, 'changeOwnPassword'])->name('me.password');
        Route::post('/me/logout-others', [AccountController::class, 'logoutOthers'])->name('me.logout-others');
    });

    Route::middleware('admin.auth:accounts')->group(function () {
        Route::get('/accounts', [AccountController::class, 'index'])->name('accounts');
        Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
        Route::post('/accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
        Route::post('/accounts/{account}/password', [AccountController::class, 'password'])->name('accounts.password');
        Route::post('/accounts/{account}/lock', [AccountController::class, 'lock'])->name('accounts.lock');
        Route::post('/accounts/{account}/unlock', [AccountController::class, 'unlock'])->name('accounts.unlock');
        Route::post('/accounts/{account}/delete', [AccountController::class, 'destroy'])->name('accounts.destroy');
        Route::get('/logs', [LogController::class, 'index'])->name('logs');
        Route::get('/logs/export', [LogController::class, 'export'])->name('logs.export');
    });

    Route::middleware('admin.auth:sellers')->group(function () {
        Route::get('/sellers', [SellerController::class, 'index'])->name('sellers');
        Route::post('/sellers/notice', [SellerController::class, 'sendNotice'])->name('sellers.notice');
        Route::get('/sellers/{seller}', [SellerController::class, 'show'])->name('sellers.show');
        Route::post('/sellers/{seller}/approve', [SellerController::class, 'approve'])->name('sellers.approve');
        Route::post('/sellers/{seller}/reject', [SellerController::class, 'reject'])->name('sellers.reject');
        Route::post('/sellers/{seller}/suspend', [SellerController::class, 'suspend'])->name('sellers.suspend');
        Route::post('/sellers/{seller}/restore', [SellerController::class, 'restore'])->name('sellers.restore');
        Route::post('/sellers/{seller}/stop-sales', [SellerController::class, 'stopSales'])->name('sellers.stop-sales');
        Route::post('/sellers/{seller}/resume-sales', [SellerController::class, 'resumeSales'])->name('sellers.resume-sales');
        Route::post('/sellers/{seller}/terminate', [SellerController::class, 'terminate'])->name('sellers.terminate');
    });

    Route::middleware('admin.auth:content')->group(function () {
        Route::get('/banners', [BannerController::class, 'index'])->name('banners');
        Route::post('/banners', [BannerController::class, 'store'])->name('banners.store');
        Route::post('/banners/{banner}', [BannerController::class, 'update'])->name('banners.update');
        Route::post('/banners/{banner}/toggle', [BannerController::class, 'toggle'])->name('banners.toggle');
        Route::post('/banners/{banner}/delete', [BannerController::class, 'destroy'])->name('banners.destroy');

        Route::get('/events', [EventController::class, 'index'])->name('events');
        Route::post('/events', [EventController::class, 'store'])->name('events.store');
        Route::post('/events/{event}', [EventController::class, 'update'])->name('events.update');
        Route::post('/events/{event}/end', [EventController::class, 'end'])->name('events.end');
        Route::post('/events/{event}/toggle', [EventController::class, 'toggle'])->name('events.toggle');
        Route::post('/events/{event}/delete', [EventController::class, 'destroy'])->name('events.destroy');

        Route::get('/contents', [ContentController::class, 'index'])->name('contents');
        Route::post('/contents/notices', [ContentController::class, 'storeNotice']);
        Route::post('/contents/notices/{notice}', [ContentController::class, 'updateNotice']);
        Route::post('/contents/notices/{notice}/toggle', [ContentController::class, 'toggleNotice']);
        Route::post('/contents/notices/{notice}/delete', [ContentController::class, 'destroyNotice']);
        Route::post('/contents/faqs', [ContentController::class, 'storeFaq']);
        Route::post('/contents/faqs/{faq}', [ContentController::class, 'updateFaq']);
        Route::post('/contents/faqs/{faq}/toggle', [ContentController::class, 'toggleFaq']);
        Route::post('/contents/faqs/{faq}/delete', [ContentController::class, 'destroyFaq']);
        Route::post('/contents/terms', [ContentController::class, 'storeTerm']);
        Route::post('/contents/terms/{term}', [ContentController::class, 'updateTerm']);
        Route::post('/contents/terms/{term}/delete', [ContentController::class, 'destroyTerm']);
        Route::post('/contents/images', [ContentController::class, 'storeImage']);
        Route::post('/contents/images/{image}/delete', [ContentController::class, 'destroyImage']);
    });

    Route::middleware('admin.auth:catalog')->group(function () {
        Route::get('/products', [ProductController::class, 'index'])->name('products');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::post('/products/bulk', [ProductController::class, 'bulk'])->name('products.bulk');
        Route::get('/products/{product}', [ProductController::class, 'show'])->name('products.show');
        Route::post('/products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::post('/products/{product}/approve', [ProductController::class, 'approve']);
        Route::post('/products/{product}/reject', [ProductController::class, 'reject']);
        Route::post('/products/{product}/stop', [ProductController::class, 'stop']);
        Route::post('/products/{product}/resume', [ProductController::class, 'resume']);
        Route::post('/products/{product}/hide', [ProductController::class, 'hide']);
        Route::post('/products/{product}/show', [ProductController::class, 'unhide']);
        Route::post('/products/{product}/order', [ProductController::class, 'order']);
        Route::post('/products/{product}/delete', [ProductController::class, 'destroy']);

        Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory');
        Route::get('/inventory/export', [InventoryController::class, 'export'])->name('inventory.export');
        Route::get('/inventory/{sku}', [InventoryController::class, 'history'])->name('inventory.history');
        Route::post('/inventory/{sku}', [InventoryController::class, 'update'])->name('inventory.update');
    });
    Route::middleware('admin.auth:orders')->group(function () {
        Route::get('/orders', [OrderController::class, 'index'])->name('orders');
        Route::get('/orders/export', [OrderController::class, 'export']);
        Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::post('/orders/{order}/progress', [OrderController::class, 'progress']);
        Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);
        Route::post('/orders/{order}/refund', [OrderController::class, 'refund']);
        Route::post('/orders/{order}/memo', [OrderController::class, 'memo']);

        Route::get('/shipments', [ShipmentController::class, 'index'])->name('shipments');
        Route::post('/shipments/{shipment}/update', [ShipmentController::class, 'update']);
        Route::post('/shipments/{shipment}/incident', [ShipmentController::class, 'incident']);
        Route::post('/shipment-incidents/{incident}/resolve', [ShipmentController::class, 'resolve']);

        Route::get('/claims', [ClaimController::class, 'index'])->name('claims');
        Route::get('/claims/{claim}', [ClaimController::class, 'show'])->name('claims.show');
        Route::post('/claims/{claim}/decide', [ClaimController::class, 'decide']);
        Route::post('/claims/{claim}/note', [ClaimController::class, 'note']);

        Route::get('/payments', [PaymentController::class, 'index'])->name('payments');
        Route::get('/payments/export', [PaymentController::class, 'export']);
        Route::post('/refunds/{refund}/retry', [PaymentController::class, 'retry']);
    });
    Route::middleware('admin.auth:money')->group(function () {
        Route::get('/settlements', [SettlementController::class, 'index'])->name('settlements');
        Route::get('/settlements/export', [SettlementController::class, 'export']);
        Route::post('/settlements/generate', [SettlementController::class, 'generate']);
        Route::post('/settlements/rates/sellers/{seller}', [SettlementController::class, 'setSellerRate']);
        Route::post('/settlements/rates/categories/{category}', [SettlementController::class, 'setCategoryRate']);
        Route::get('/settlements/{settlement}', [SettlementController::class, 'show'])->name('settlements.show');
        Route::get('/settlements/{settlement}/statement', [SettlementController::class, 'statement']);
        Route::post('/settlements/{settlement}/approve', [SettlementController::class, 'approve']);
        Route::post('/settlements/{settlement}/hold', [SettlementController::class, 'hold']);
        Route::post('/settlements/{settlement}/pay', [SettlementController::class, 'pay']);
        Route::post('/settlements/{settlement}/fail', [SettlementController::class, 'fail']);
        Route::post('/settlements/{settlement}/retry', [SettlementController::class, 'retry']);
        Route::post('/settlements/{settlement}/refresh', [SettlementController::class, 'refresh']);

        Route::get('/coupons', [CouponController::class, 'index'])->name('coupons');
        Route::post('/coupons', [CouponController::class, 'store']);
        Route::post('/coupons/{coupon}', [CouponController::class, 'update']);
        Route::post('/coupons/{coupon}/stop', [CouponController::class, 'stop']);
        Route::post('/coupons/{coupon}/resume', [CouponController::class, 'resume']);
        Route::post('/coupons/{coupon}/delete', [CouponController::class, 'destroy']);
    });
    Route::middleware('admin.auth:community')->group(function () {
        Route::get('/buyers', [BuyerController::class, 'index'])->name('buyers');
        Route::get('/buyers/export', [BuyerController::class, 'export']);
        Route::get('/buyers/{buyer}', [BuyerController::class, 'show'])->name('buyers.show');
        Route::post('/buyers/{buyer}/suspend', [BuyerController::class, 'suspend']);
        Route::post('/buyers/{buyer}/dormant', [BuyerController::class, 'dormant']);
        Route::post('/buyers/{buyer}/restore', [BuyerController::class, 'restore']);
        Route::post('/buyers/{buyer}/withdraw', [BuyerController::class, 'withdraw']);
        Route::post('/buyers/{buyer}/notice', [BuyerController::class, 'notice']);
        Route::post('/buyers/{buyer}/memo', [BuyerController::class, 'memo']);

        Route::get('/reviews', [ReviewModerationController::class, 'index'])->name('reviews');
        Route::post('/reviews/{review}/hide', [ReviewModerationController::class, 'hide']);
        Route::post('/reviews/{review}/show', [ReviewModerationController::class, 'show']);
        Route::post('/reviews/{review}/delete', [ReviewModerationController::class, 'destroy']);
        Route::post('/reviews/{review}/reply', [ReviewModerationController::class, 'reply']);

        Route::get('/inquiries', [InquiryController::class, 'index'])->name('inquiries');
        Route::post('/inquiries', [InquiryController::class, 'store']);
        Route::post('/inquiries/{inquiry}/answer', [InquiryController::class, 'answer']);
        Route::post('/inquiries/{inquiry}/close', [InquiryController::class, 'close']);

        Route::get('/reports', [ReportController::class, 'index'])->name('reports');
        Route::post('/reports', [ReportController::class, 'store']);
        Route::post('/reports/{report}/resolve', [ReportController::class, 'resolve']);
        Route::post('/reports/{report}/dismiss', [ReportController::class, 'dismiss']);
    });
    Route::middleware('admin.auth:stats')->group(function () {
        Route::get('/stats', [StatsController::class, 'index'])->name('stats');
        Route::get('/stats/export', [StatsController::class, 'export']);
    });

    Route::middleware('admin.auth:settings')->group(function () {
        Route::get('/settings', [SettingController::class, 'index'])->name('settings');
        Route::post('/settings', [SettingController::class, 'update']);

        Route::get('/policies', [PolicyController::class, 'index'])->name('policies');
        Route::post('/policies', [PolicyController::class, 'save']);
        Route::post('/policies/carriers', [PolicyController::class, 'storeCarrier']);
        Route::post('/policies/carriers/{carrier}', [PolicyController::class, 'updateCarrier']);
        Route::post('/policies/carriers/{carrier}/toggle', [PolicyController::class, 'toggleCarrier']);
        Route::post('/policies/carriers/{carrier}/delete', [PolicyController::class, 'destroyCarrier']);
    });
});
