<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\BlockController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\ReelRequestController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\AdminAuthController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\MentionController;
use App\Http\Controllers\SearchConsoleController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\BlogImageController;
use App\Http\Controllers\LineNotificationController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\LineAuthController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\AiRecommendController;
use App\Http\Controllers\DopaChatController;
use App\Http\Controllers\DopaController;
use App\Http\Controllers\BlogViewController;
use App\Http\Controllers\AiFetchController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PlaylistController;
use App\Http\Controllers\ParkController;
use App\Http\Controllers\DopaTalkController;
use App\Http\Controllers\BookmarkController;
use App\Http\Controllers\FeedController;
use App\Http\Controllers\KnowledgeMapController;
use App\Http\Controllers\TiktokLinkController;
use Illuminate\Http\Request;

Route::get('/test', function () {
    return response()->json([
        'message' => 'Laravel connected!'
    ]);
});

Route::get('/test', function () {
    return response()->json([
        'message' => 'Hello Laravel!'
    ]);
});
// Route::get('/clothes', [ClothController::class, 'index']);
Route::get('/users', [UserController::class, 'index']);
Route::get('/users/{user}', [UserController::class, 'show']);
Route::get('/users/{user}/profile', [ProfileController::class, 'show']);
Route::get('/playlists', [PlaylistController::class, 'index']);

// ログイン系
Route::post('/register', [UserController::class, 'register']);
Route::post('/login', [UserController::class, 'login']);

Route::get('/line/callback', [LineAuthController::class, 'callback']);
Route::get('/search-console/callback', [SearchConsoleController::class, 'callback']);

Route::get('/categories', [CategoryController::class, 'index']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/users', [UserController::class, 'store']);
    Route::put('/users/{user}', [UserController::class, 'update']);
    Route::delete('/users/{user}', [UserController::class, 'destroy']);
    Route::patch('/admin/users/{user}/visitor-access', [UserController::class, 'updateVisitorAccess']);

    Route::post('/line/test', [LineNotificationController::class, 'test']);
    Route::get('/line/connect', [LineAuthController::class, 'connect']);

    Route::post('/blogs', [BlogController::class, 'store']);
    Route::post('/logout', [UserController::class, 'logout']);
    Route::get('/user', [UserController::class, 'me']);
    Route::delete('/user', [AccountController::class, 'destroy'])->middleware('throttle:5,1');

    Route::get('/user/blocks', [BlockController::class, 'index']);
    Route::post('/users/{user}/block', [BlockController::class, 'store']);
    Route::delete('/users/{user}/block', [BlockController::class, 'destroy']);

    Route::post('/reports', [ReportController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/admin/reports', [ReportController::class, 'index']);
    Route::patch('/admin/reports/{report}', [ReportController::class, 'update']);

    Route::get('/blogs/{blog}/reel-request', [ReelRequestController::class, 'show']);
    Route::post('/blogs/{blog}/reel-request', [ReelRequestController::class, 'store'])
        ->middleware('throttle:10,1,reel-request');
    Route::delete('/blogs/{blog}/reel-request', [ReelRequestController::class, 'destroy']);
    Route::get('/admin/reel-requests', [ReelRequestController::class, 'index']);
    Route::patch('/admin/reel-requests/{reelRequest}', [ReelRequestController::class, 'update']);
    Route::post('/admin/reel-requests/{reelRequest}/video', [ReelRequestController::class, 'storeVideo']);
    Route::delete('/admin/reel-requests/{reelRequest}/video', [ReelRequestController::class, 'destroyVideo']);
    Route::post('/admin/reel-requests/{reelRequest}/publish', [ReelRequestController::class, 'publish']);

    Route::patch('/user/profile-settings', [ProfileController::class, 'updateSettings']);

    Route::post('/blogs/{blog}/favorite', [FavoriteController::class, 'store']);
    Route::delete('/blogs/{blog}/favorite', [FavoriteController::class, 'destroy']);

    Route::get('/blogs/{blog}/comments', [CommentController::class, 'index']);
    // ほかの回数制限と数が混ざらないように、名前を付ける
    Route::get('/blogs/{blog}/mention-candidates', [MentionController::class, 'index'])
        ->middleware('throttle:120,1,mentions');
    Route::post('/blogs/{blog}/comments', [CommentController::class, 'store']);
    Route::delete('/comments/{comment}', [CommentController::class, 'destroy']);

    Route::post('/push/subscriptions', [PushSubscriptionController::class, 'store']);
    Route::delete('/push/subscriptions', [PushSubscriptionController::class, 'destroy']);
    Route::post('/push/test', [PushSubscriptionController::class, 'test'])->middleware('throttle:5,1');

    Route::get('/notifications', function (Request $request) {
        return $request->user()
            ->notifications()
            ->latest()
            ->get();
    });

    Route::get('/notifications/unread', function (Request $request) {
        return $request->user()
            ->unreadNotifications()
            ->latest()
            ->get();
    });

    Route::post('/notifications/read-all', function (Request $request) {
        $request->user()
            ->unreadNotifications
            ->markAsRead();

        return response()->json([
            'message' => '通知を既読にしました。',
        ]);
    });

    Route::post('/blog-images', [BlogImageController::class, 'store']);
    Route::get('/tiktok-link', [TiktokLinkController::class, 'show'])
        ->middleware('throttle:20,1');

    Route::post('/categories', [CategoryController::class, 'store']);
    Route::put('/categories/{category}', [CategoryController::class, 'update']);
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);

    Route::get('/dopa', [DopaController::class, 'show']);
    Route::patch('/dopa', [DopaController::class, 'update']);
    Route::get('/dopa/chat', [DopaChatController::class, 'show']);
    Route::post('/dopa/chat', [DopaChatController::class, 'store'])->middleware('throttle:10,1,dopa-chat');
    Route::delete('/dopa/chat', [DopaChatController::class, 'destroy']);

    Route::post('/users/{user}/dopa-talk', [DopaTalkController::class, 'store'])
        ->middleware('throttle:5,1');
    Route::delete('/dopa-talks/{dopaTalk}', [DopaTalkController::class, 'destroy']);

    Route::get('/blogs/{blog}/views/stats', [BlogViewController::class, 'stats']);
    Route::get('/blogs/{blog}/views/visitors', [BlogViewController::class, 'visitors']);

    Route::get('/admin/analytics', [AnalyticsController::class, 'index']);
    Route::get('/admin/analytics/search', [AnalyticsController::class, 'search']);
    Route::get('/admin/analytics/insights', [AnalyticsController::class, 'insights']);

    Route::post('/admin/search-console/connect', [SearchConsoleController::class, 'connect']);
    Route::delete('/admin/search-console', [SearchConsoleController::class, 'disconnect']);

    Route::get('/user/drafts', [BlogController::class, 'drafts']);
    Route::get('/user/bookmarks', [BookmarkController::class, 'index']);
    Route::post('/blogs/{blog}/bookmark', [BookmarkController::class, 'store']);
    Route::delete('/blogs/{blog}/bookmark', [BookmarkController::class, 'destroy']);
});

Route::get('/blogs', [BlogController::class, 'index']);
Route::get('/blogs/texts', [BlogController::class, 'texts']);
Route::get('/blogs/{blog}', [BlogController::class, 'show']);
// Route::post('/blogs', [BlogController::class, 'store']);
Route::put('/blogs/{blog}', [BlogController::class, 'update']);
Route::delete('/blogs/{blog}', [BlogController::class, 'destroy']);

Route::get('/feed', [FeedController::class, 'index']);

Route::get('/dopa-talks', [DopaTalkController::class, 'index']);
Route::get('/dopa-talks/{id}', [DopaTalkController::class, 'show'])->whereNumber('id');

Route::get('/sitemap-routes', [SitemapController::class, 'index']);

Route::post(
    '/ai/recommend',
    [AiRecommendController::class, 'recommend']
)->middleware('throttle:5,1');

Route::post('/ai-fetches', [AiFetchController::class, 'store'])
    ->middleware('throttle:120,1');

Route::post('/blogs/{blog}/views', [BlogViewController::class, 'store'])
    ->middleware('throttle:60,1');

Route::get('/knowledge-map', [KnowledgeMapController::class, 'index']);
Route::get('/park/dopas', [ParkController::class, 'dopas']);
Route::get('/push/key', [PushSubscriptionController::class, 'key']);

Route::get('/thumbnails/{filename}', function (string $filename) {
    $path = "blogs/{$filename}";
    abort_unless(Storage::disk('public')->exists($path), 404);

    return Storage::disk('public')->response($path, null, [
        'Cache-Control' => 'public, max-age=86400',
    ]);
});
// Route::post('/admin/login', [AdminAuthController::class, 'login']);
?>