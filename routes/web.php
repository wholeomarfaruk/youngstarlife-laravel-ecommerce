<?php
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\StorefrontCartController;

     Route::get('/optimize', function () {
            Artisan::call('optimize:clear');
            Artisan::call('optimize');
            return '<h3>✅ Application optimized successfully!</h3>';
        });

Auth::routes();
// second sign-in step for accounts with two-factor on (Ops → My profile → Security)
Route::middleware('guest')->group(function () {
    Route::get('/two-factor-challenge', [\App\Http\Controllers\Auth\TwoFactorChallengeController::class, 'show'])->name('two-factor.challenge');
    Route::post('/two-factor-challenge', [\App\Http\Controllers\Auth\TwoFactorChallengeController::class, 'store'])->middleware('throttle:6,1');
});

// Route::get('/', function () {
//     // return redirect()->away('https://seldomfashion.com/');
//     return view('home');

// });
Route::get('/', [HomeController::class, 'index'])->name('home');


Route::get('/shop', [HomeController::class, 'shop'])->name('shop');   // ?q= → search results
Route::get('/search/suggest', [HomeController::class, 'searchSuggest'])->name('search.suggest')->middleware('throttle:90,1');   // header search modal
Route::get('/reviews', [HomeController::class, 'reviews'])->name('reviews');
Route::get('/category/{slug}', [HomeController::class, 'categoryShow'])->name('category.show');
Route::get('/product/{slug}', [HomeController::class, 'productShow'])->name('product.show');
Route::get('/facebook-product-feed.xml', [HomeController::class, 'facebookProductFeed'])->name('facebook.product.feed');
Route::get('/sitemap.xml', [HomeController::class, 'sitemap'])->name('sitemap');



// Storefront cart + checkout — everything keyed by the visitor's device (App\Http\Middleware\RegisterDevice); orders go to Ops (ops_orders)
Route::get('/checkout', [CheckoutController::class, 'show'])->name('checkout');
Route::post('/checkout', [CheckoutController::class, 'place'])->name('checkout.place')->middleware('throttle:20,1');
Route::post('/checkout/autosave', [CheckoutController::class, 'autosave'])->name('checkout.autosave')->middleware('throttle:60,1');
Route::get('/checkout/order/{order}', [CheckoutController::class, 'order'])->name('checkout.order')->whereNumber('order');
Route::post('/cart/items', [StorefrontCartController::class, 'store'])->name('cart.items.store')->middleware('throttle:60,1');
Route::patch('/cart/items/{item}', [StorefrontCartController::class, 'update'])->name('cart.items.update')->whereNumber('item');
Route::delete('/cart/items/{item}', [StorefrontCartController::class, 'destroy'])->name('cart.items.destroy')->whereNumber('item');
Route::get('/cart/summary', [StorefrontCartController::class, 'summary'])->name('cart.summary');
Route::post('/device/fingerprint', \App\Http\Controllers\DeviceFingerprintController::class)->name('device.fingerprint')->middleware('throttle:10,1');
// old URLs → the checkout page
Route::redirect('/cart', '/checkout')->name('cart.index');
Route::redirect('/cart/checkout', '/checkout')->name('cart.checkout');
Route::get('/order-received', [CheckoutController::class, 'legacyReceived'])->name('order.received');



// the old /admin panel is gone — the admin panel is Ops (/ops); old bookmarks land there
Route::redirect('/admin/login', '/login');
Route::redirect('/admin', '/ops');
Route::get('/admin/{any}', fn () => redirect('/ops'))->where('any', '.*');
