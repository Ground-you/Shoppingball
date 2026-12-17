<?php

use App\Http\Controllers\AccountRecoveryController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\WishlistController;
use App\Http\Controllers\BuyerOrderController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InfoController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\Seller\AccountController;
use App\Http\Controllers\Seller\AuthController as SellerAuthController;
use App\Http\Controllers\Seller\DashboardController;
use App\Http\Controllers\Seller\InventoryController;
use App\Http\Controllers\Seller\OrderController as SellerOrderController;
use App\Http\Controllers\Seller\ProductController as SellerProductController;
use App\Http\Controllers\Seller\ReviewController as SellerReviewController;
use App\Http\Controllers\Seller\SettlementController;
use App\Http\Controllers\Seller\StaffController;
use App\Http\Controllers\Seller\StatsController;
use App\Http\Controllers\Seller\StoreController;
use App\Http\Controllers\StorefrontProductController;
use Illuminate\Support\Facades\Route;

// 홈 인덱스
Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/about', [InfoController::class, 'show'])->defaults('page', 'about')->name('about');
Route::get('/terms', [InfoController::class, 'show'])->defaults('page', 'terms')->name('terms');
Route::get('/privacy', [InfoController::class, 'show'])->defaults('page', 'privacy')->name('privacy');
Route::get('/support', [InfoController::class, 'show'])->defaults('page', 'support')->name('support');
Route::get('/products', [CatalogController::class, 'index'])->name('catalog');

Route::middleware('guest:buyer')->group(function () {
    Route::get('/account/{mode}', [AccountRecoveryController::class, 'show'])->name('account.recovery');
    Route::post('/account/find', [AccountRecoveryController::class, 'find'])->name('account.find');
    Route::post('/account/reset-code', [AccountRecoveryController::class, 'sendReset'])->name('account.reset-code');
    Route::post('/account/reset', [AccountRecoveryController::class, 'reset'])->name('account.reset');
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.store');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->name('register.store');
});

Route::middleware('auth:buyer')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/mypage', [ProfileController::class, 'show'])->name('mypage');
    Route::patch('/mypage', [ProfileController::class, 'update'])->name('mypage.update');
    Route::post('/mypage/password', [ProfileController::class, 'password'])->name('mypage.password');
    Route::post('/mypage/photo', [ProfileController::class, 'photo'])->name('mypage.photo');
    Route::post('/mypage/email-code', [AccountRecoveryController::class, 'sendEmailCode'])->name('mypage.email-code');
    Route::post('/mypage/email-confirm', [AccountRecoveryController::class, 'confirmEmail'])->name('mypage.email-confirm');
    Route::post('/mypage/phone-code', [AccountRecoveryController::class, 'sendPhoneCode'])->name('mypage.phone-code');
    Route::post('/mypage/phone-confirm', [AccountRecoveryController::class, 'confirmPhone'])->name('mypage.phone-confirm');
    Route::post('/wishes', [WishlistController::class, 'toggle'])->name('wishes.toggle');
    Route::get('/wishes', [CatalogController::class, 'wishes'])->name('wishes');
    Route::post('/mypage/addresses', [ProfileController::class, 'storeAddress'])->name('mypage.addresses.store');
    Route::patch('/mypage/addresses/{address}/default', [ProfileController::class, 'setDefaultAddress'])->name('mypage.addresses.default');
    Route::patch('/mypage/addresses/{address}', [ProfileController::class, 'updateAddress'])->name('mypage.addresses.update');
    Route::delete('/mypage/addresses/{address}', [ProfileController::class, 'destroyAddress'])->name('mypage.addresses.destroy');
    Route::post('/mypage/payment-methods', [ProfileController::class, 'storePaymentMethod'])->name('mypage.payments.store');
    Route::patch('/mypage/payment-methods/{paymentMethod}', [ProfileController::class, 'updatePaymentMethod'])->name('mypage.payments.update');
    Route::delete('/mypage/payment-methods/{paymentMethod}', [ProfileController::class, 'destroyPaymentMethod'])->name('mypage.payments.destroy');
    Route::post('/withdraw', [AuthController::class, 'withdraw'])->name('withdraw.store');

    Route::get('/cart', [CartController::class, 'show'])->name('cart');
    Route::get('/cart/count', [CartController::class, 'count'])->name('cart.count');
    Route::post('/cart', [CartController::class, 'store'])->name('cart.store');
    Route::patch('/cart/{cartItem}', [CartController::class, 'update'])->name('cart.update');
    Route::delete('/cart/{cartItem}', [CartController::class, 'destroy'])->name('cart.destroy');

    Route::get('/checkout', [CheckoutController::class, 'show'])->name('checkout');
    Route::post('/checkout', [CheckoutController::class, 'store'])->name('checkout.store');
    Route::post('/checkout/reserve', [CheckoutController::class, 'reserve'])->name('checkout.reserve');
    Route::post('/checkout/release', [CheckoutController::class, 'release'])->name('checkout.release');
    Route::get('/checkout/success', [CheckoutController::class, 'success'])->name('checkout.success');
    Route::get('/checkout/fail', [CheckoutController::class, 'fail'])->name('checkout.fail');
    Route::get('/orders/{order}', [BuyerOrderController::class, 'show'])->name('orders.show');
    Route::post('/orders/{order}/confirm', [BuyerOrderController::class, 'confirm'])->name('orders.confirm');
    Route::post('/orders/{order}/cancel', [BuyerOrderController::class, 'cancel'])->name('orders.cancel');
    Route::post('/orders/{order}/exchange', [BuyerOrderController::class, 'exchange'])->name('orders.exchange');
    Route::post('/orders/{order}/return', [BuyerOrderController::class, 'returnOrder'])->name('orders.return');
    Route::delete('/orders/{order}', [BuyerOrderController::class, 'destroy'])->name('orders.destroy');

    Route::post('/order-items/{item}/review', [ReviewController::class, 'store'])->name('reviews.store');
    Route::post('/reviews/{review}/helpful', [ReviewController::class, 'helpful'])->name('reviews.helpful');
    Route::post('/reviews/{review}', [ReviewController::class, 'update'])->name('reviews.update');
    Route::delete('/reviews/{review}', [ReviewController::class, 'destroy'])->name('reviews.destroy');
});

Route::get('/products/{product}', [StorefrontProductController::class, 'show'])->name('products.show');
Route::get('/products/{product}/reviews', [ReviewController::class, 'index'])->name('products.reviews');

Route::prefix('seller')->name('seller.')->group(function () {
    Route::middleware('guest:seller')->group(function () {
        Route::get('/login', [SellerAuthController::class, 'showLogin'])->name('login');
        Route::post('/login', [SellerAuthController::class, 'login'])->name('login.store');
        Route::get('/register', [SellerAuthController::class, 'showRegister'])->name('register');
        Route::post('/register', [SellerAuthController::class, 'register'])->name('register.store');
    });

    Route::middleware('auth:seller')->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('home');
        Route::post('/logout', [SellerAuthController::class, 'logout'])->name('logout');

        Route::get('/profile', [AccountController::class, 'edit'])->name('profile');
        Route::patch('/profile', [AccountController::class, 'update'])->name('profile.update');
        Route::patch('/password', [AccountController::class, 'password'])->name('password');
        Route::post('/withdraw', [AccountController::class, 'withdraw'])->name('withdraw');

        Route::get('/store', [StoreController::class, 'edit'])->name('store');
        Route::post('/store', [StoreController::class, 'update'])->name('store.update');

        Route::get('/products', [SellerProductController::class, 'index'])->name('products.index');
        Route::get('/products/create', [SellerProductController::class, 'create'])->name('products.create');
        Route::post('/products', [SellerProductController::class, 'store'])->name('products.store');
        Route::post('/products/autosave', [SellerProductController::class, 'autosave'])->name('products.autosave');
        Route::post('/products/detail-images', [SellerProductController::class, 'detailImage'])->name('products.detail-images');
        Route::post('/products/bulk', [SellerProductController::class, 'bulk'])->name('products.bulk');
        Route::post('/products/{product}/autosave', [SellerProductController::class, 'autosaveExisting'])->name('products.autosave.existing');
        Route::get('/products/{product}/edit', [SellerProductController::class, 'edit'])->name('products.edit');
        Route::post('/products/{product}', [SellerProductController::class, 'update'])->name('products.update');
        Route::delete('/products/{product}', [SellerProductController::class, 'destroy'])->name('products.destroy');
        Route::get('/products/{product}/preview', [SellerProductController::class, 'preview'])->name('products.preview');

        Route::get('/orders', [SellerOrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/{order}', [SellerOrderController::class, 'show'])->name('orders.show');
        Route::post('/orders/{order}/progress', [SellerOrderController::class, 'progress'])->name('orders.progress');
        Route::post('/orders/{order}/claims/{claim}', [SellerOrderController::class, 'claim'])->name('orders.claims');

        Route::get('/reviews', [SellerReviewController::class, 'index'])->name('reviews.index');
        Route::post('/reviews/{review}/reply', [SellerReviewController::class, 'reply'])->name('reviews.reply');
        Route::delete('/reviews/{review}/reply', [SellerReviewController::class, 'destroyReply'])->name('reviews.reply.destroy');

        Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory');
        Route::get('/settlement', [SettlementController::class, 'index'])->name('settlement.index');
        Route::get('/stats', [StatsController::class, 'index'])->name('stats');
        Route::get('/staff', [StaffController::class, 'index'])->name('staff.index');
        Route::post('/staff', [StaffController::class, 'store'])->name('staff.store');
        Route::patch('/staff/{member}', [StaffController::class, 'update'])->name('staff.update');
        Route::patch('/inventory/{sku}', [InventoryController::class, 'update'])->name('inventory.update');
    });
});
