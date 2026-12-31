<?php

use App\Events\CallSignal;
use App\Http\Controllers\Admin\AdminLiveRequestController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AstrologerController;
use App\Http\Controllers\AstroToolController;
use App\Http\Controllers\MainController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WebRTCController;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', [MainController::class, 'index'])->name('index');
Route::get('/about-us', [MainController::class, 'about'])->name('about-us');
Route::get('/services', [MainController::class, 'services'])->name('services');
Route::get('/blog', [MainController::class, 'blog'])->name('blog');
Route::get('/blog/category/{slug}', [MainController::class, 'categoryBlogs'])->name('category-blog');
Route::get('/blog/{slug}', [MainController::class, 'blogDetails'])->name('blog-details');
Route::get('/horoscope/{type}-horoscope/{sign}', [MainController::class, 'horoscope'])->name('horoscope');
Route::get('/horoscope/{type}-horoscope', [MainController::class, 'horoscopeType'])->name('horoscope-type');
Route::get('/terms-conditions', [MainController::class, 'terms'])->name('terms');
Route::get('/privacy-policy', [MainController::class, 'privacy'])->name('privacy');
Route::get('/refund-policy', [MainController::class, 'refund'])->name('refund');
Route::get('/contact', [MainController::class, 'contact'])->name('contact');

Route::get('/tools/kundli', [AstroToolController::class, 'kundli'])->name('tools.kundli');
Route::post('/tools/kundli', [AstroToolController::class, 'kundli'])->name('tools.kundli.generate');
Route::get('/tools/matchmaking', [AstroToolController::class, 'matchMaking'])->name('tools.matchmaking');
Route::post('/tools/matchmaking', [AstroToolController::class, 'matchMaking'])->name('tools.matchmaking.generate');
Route::get('/tools/panchang', [AstroToolController::class, 'panchang'])->name('tools.panchang');
Route::get('/tools/compatibility', [AstroToolController::class, 'zodiacCompatibility'])->name('tools.compatibility');
Route::get('/tools/tarot-reading', [AstroToolController::class, 'tarotReading'])->name('tools.tarot');
Route::get('/tools/numerology', [AstroToolController::class, 'numerology'])->name('tools.numerology');
Route::get('/tools/baby-names', [AstroToolController::class, 'babyNames'])->name('tools.baby-names');
Route::get('/tools/love-calculator', [AstroToolController::class, 'loveCalculator'])->name('tools.love-calculator');
Route::get('/tools/sun-sign', [AstroToolController::class, 'sunSignCalculator'])->name('tools.sun-sign');
Route::get('/tools/rising-sign-calculator', [AstroToolController::class, 'risingSignCalculator'])->name('tools.rising-sign');
Route::get('/tools/rashi-calculator', [AstroToolController::class, 'rashiCalculator'])->name('tools.rashi');
Route::get('/tools/atmakaraka-darakaraka', [AstroToolController::class, 'atmakarakaDarakaraka'])->name('tools.karakas');
Route::get('/tools/dasha-calculator', [AstroToolController::class, 'dashaCalculator'])->name('tools.dasha');
Route::get('/tools/nakshatra-calculator', [AstroToolController::class, 'nakshatraCalculator'])->name('tools.nakshatra');
Route::get('/tools/manglik-dosha-calculator', [AstroToolController::class, 'manglikCalculator'])->name('tools.manglik');
Route::get('/tools/sade-sati-calculator', [AstroToolController::class, 'sadeSatiCalculator'])->name('tools.sade-sati');
Route::get('/tools/choghadiya', [AstroToolController::class, 'choghadiya'])->name('tools.choghadiya');
Route::get('/tools/muhurat-finder', [AstroToolController::class, 'muhuratFinder'])->name('tools.muhurat');
Route::get('/ai-astrologer/chat', [AstroToolController::class, 'aiAstrologerChat'])->name('ai.astrologer.chat')->middleware(['auth', 'verified']);
Route::get('/ai-astrologer/init', [AstroToolController::class, 'aiAstrologerInit'])->name('ai.astrologer.init')->middleware(['auth', 'verified']);
Route::post('/ai-astrologer/send', [AstroToolController::class, 'aiAstrologerSend'])->name('ai.astrologer.send')->middleware(['auth', 'verified']);
Route::post('/ai-astrologer/settle', [AstroToolController::class, 'aiAstrologerSettle'])->name('ai.astrologer.settle')->middleware(['auth', 'verified']);
Route::get('/api/cities/autocomplete', [AstroToolController::class, 'searchCities'])->name('api.cities.autocomplete');

Route::middleware(['auth', 'verified', 'role:Admin'])->group(function () {
    Route::get('/dashboard', [AdminController::class, 'dashboard'])->name('dashboard');
    Route::get('/blogs', [AdminController::class, 'blogs'])->name('blogs');

    Route::post('/blog-category', [AdminController::class, 'blogCategoryStore'])->name('blog-category.store');
    Route::post('/blogs', [AdminController::class, 'blogStore'])->name('blogs.store');
    Route::post('/blogs/{id}', [AdminController::class, 'blogUpdate'])->name('blogs.update');
    Route::delete('/blogs/{id}', [AdminController::class, 'blogDelete'])->name('blogs.delete');

    Route::get('/admin/horoscopes', [AdminController::class, 'horoscopes'])->name('admin.horoscopes');
    Route::post('/admin/horoscopes', [AdminController::class, 'storeHoroscope'])->name('admin.horoscopes.store');

    Route::get('/admin/banners', [AdminController::class, 'banners'])->name('admin.banners');
    Route::post('/admin/banners', [AdminController::class, 'bannerStore'])->name('admin.banners.store');
    Route::post('/admin/banners/{id}', [AdminController::class, 'updateBanner'])->name('admin.banners.edit');
    Route::delete('/admin/banners/{id}', [AdminController::class, 'deleteBanner'])->name('admin.banners.destroy');
    Route::patch('/admin/banners/{id}', [AdminController::class, 'activeBanner'])->name('admin.banners.toggle');

    Route::get('/admin/recharge-packages', [AdminController::class, 'rechargePackages'])->name('admin.recharge-packages');
    Route::post('/admin/recharge-packages', [AdminController::class, 'rechargePackageStore'])->name('admin.recharge-packages.store');
    Route::post('/admin/recharge-packages/{id}', [AdminController::class, 'updateRechargePackage'])->name('admin.recharge-packages.edit');
    Route::delete('/admin/recharge-packages/{id}', [AdminController::class, 'deleteRechargePackage'])->name('admin.recharge-packages.destroy');

    Route::get('/astrologers', [AdminController::class, 'astrologers'])->name('admin.astrologers');
    Route::post('/astrologers/{astrologer}/status', [AdminController::class, 'updateStatus'])->name('admin.astrologers.updateStatus');
    Route::post('/astrologers/{astrologer}/pricing', [AdminController::class, 'updatePricing'])->name('admin.astrologers.updatePricing');
    Route::get('/astrologers/{astrologer}/wallet-history', [AdminController::class, 'astrologerWalletHistory'])->name('admin.astrologers.wallet-history');
    Route::get('/admin/transactions', [AdminController::class, 'transactions'])->name('admin.transactions.index');
    Route::post('/admin/transactions', [AdminController::class, 'transactionStore'])->name('admin.transactions.store');

    Route::get('/users', [AdminController::class, 'users'])->name('admin.users');
    Route::get('/admin/whatsapp-otp-recipients', [AdminController::class, 'whatsappOtpRecipients'])->name('admin.whatsapp-otp-recipients');
    Route::get('/admin/user-recharges', [AdminController::class, 'userRecharges'])->name('admin.user-recharges.index');

    // Live chat & call request tracking (real-time admin portal)
    Route::get('/admin/live-requests', [AdminLiveRequestController::class, 'index'])->name('admin.live-requests.index');
    Route::post('/admin/live-requests/{liveRequest}/respond', [AdminLiveRequestController::class, 'respond'])->name('admin.live-requests.respond');
    Route::post('/admin/live-requests/{liveRequest}/reject', [AdminLiveRequestController::class, 'reject'])->name('admin.live-requests.reject');
    Route::post('/admin/live-requests/{liveRequest}/end', [AdminLiveRequestController::class, 'end'])->name('admin.live-requests.end');
    Route::post('/admin/live-requests/{liveRequest}/notify', [AdminLiveRequestController::class, 'notify'])->name('admin.live-requests.notify');
});

Route::middleware(['auth', 'verified', 'role:Astrologer'])->group(function () {
    Route::get('/astrologer/dashboard', [AstrologerController::class, 'dashboard'])->name('astrologer.dashboard');
    Route::post('/astrologer/status', [AstrologerController::class, 'status'])->name('astrologer.status');
    Route::get('/astrologer/status/{id?}', [AstrologerController::class, 'getStatus'])->name('astrologer.status.get');
    Route::get('/astrologer/chats/{id?}', [AstrologerController::class, 'chats'])->middleware('astrologer.status')->name('astrologer.chats');
    Route::post('/astrologer/chats/{chatId}/reject', [AstrologerController::class, 'rejectChat'])->name('astrologer.chats.reject');
    Route::post('/astrologer/chats/{id}/messages', [AstrologerController::class, 'storeMessage'])->name('astrologer.chats.storeMessage');

    Route::get('/astrologer/profile', [AstrologerController::class, 'edit'])->name('astrologer.profile.edit');
    Route::patch('/astrologer/profile', [AstrologerController::class, 'update'])->name('astrologer.profile.update');
    Route::post('/astrologer/astrologer', [AstrologerController::class, 'updateAstrologer'])->name('astrologer.astrologer.update');
    Route::delete('/astrologer/profile', [AstrologerController::class, 'destroy'])->name('astrologer.profile.destroy');

    Route::get('/astrologer/calls/{id?}', [AstrologerController::class, 'calls'])->middleware('astrologer.status')->name('astrologer.calls');
});

Route::middleware(['auth', 'verified', 'role:User'])->group(function () {
    Route::get('/user/chat-with-astrologers', [UserController::class, 'chatWithAstrologers'])->name('user.chat-with-astrologers');
    Route::get('/user/chat/start/{astrologer}', [UserController::class, 'startChat'])->name('user.chat.start');
    Route::get('/user/chats/{id}', action: [UserController::class, 'showChat'])->name('user.chat.show');
    Route::post('/user/chats/{chatId}/start', [UserController::class, 'startChatSession'])->name('user.chat.start-notification');
    Route::post('/user/chats/{id}/message', [UserController::class, 'storeMessage'])->name('user.chat.storeMessage');
    Route::get('/user/chat-sessions', [UserController::class, 'chatSessions'])->name('user.chat.sessions');
    Route::get('/user/recharge', [UserController::class, 'recharge'])->name('user.recharge');
    Route::post('/user/razorpay/create-order', [UserController::class, 'razorpayCreateOrder'])->name('user.razorpay.create');
    Route::post('/user/razorpay/verify', [UserController::class, 'razorpayVerifyPayment'])->name('user.razorpay.verify');

    Route::get('/user/talk-to-astrologers', [UserController::class, 'talkToAstrologers'])->name('user.talk-to-astrologers');
    Route::get('/user/call/{id}', [UserController::class, 'showCall'])->name('user.call.show');
    Route::get('/user/call-history', [UserController::class, 'callHistory'])->name('user.call.history');
    Route::get('/user/transactions', [UserController::class, 'transactions'])->name('user.transactions');
    Route::post('/call/start', [UserController::class, 'start'])->name('call');

    Route::get('/user/profile', [UserController::class, 'editProfile'])->name('user.profile.edit');
    Route::patch('/user/profile', [UserController::class, 'updateProfile'])->name('user.profile.update');
    Route::delete('/user/profile', [UserController::class, 'destroyProfile'])->name('user.profile.destroy');
    Route::post('/user/astrologers/{astrologer}/reviews', [UserController::class, 'storeReview'])->name('user.astrologer.review');
    
});
Route::get('user-call-web-view/{astrologer_id}/{user_id}', [MainController::class, 'callWebView']);
Route::get('astrologer-call-web-view/{astrologer_id}/{user_id}', [MainController::class, 'astrologerCallWebView']);

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::post('/chat/{chat}/typing', [ProfileController::class, 'typing'])->name('chat.typing');

    Route::post('/call/signal', [ProfileController::class, 'signal'])->name('signal');
    Route::post('/user/chats/{id}/end', [ProfileController::class, 'chatEnd'])->name('user.chat.end');
    Route::post('/user/calls/{id}/end', [ProfileController::class, 'callEnd'])->name('user.call.end');
    Route::post('/call/update-status', [ProfileController::class, 'updateCallStatus'])->name('call.update-status');

    Route::get('/beams-auth', [ProfileController::class, 'beamAuth'])->name('beam.auth');

    Route::post('/astrologers/{id}/busy', [ProfileController::class, 'setBusy'])->name('astrologers.set-busy');
});

// routes/web.php
Broadcast::routes(['middleware' => ['auth']]);



require __DIR__ . '/auth.php';
