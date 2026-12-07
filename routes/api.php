<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\CafeController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\TipeRoomController;
use App\Http\Controllers\Api\BannerController;
use App\Http\Controllers\Api\ConsoleController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\TransactionDocController;
use App\Http\Controllers\Api\AppDocController;
use App\Http\Controllers\Api\AccountLinkController;

/*
|--------------------------------------------------------------------------
| GAMING ZONE REST API ROUTES
|--------------------------------------------------------------------------
*/

// Health check: cek server & koneksi database (tanpa login)
Route::get('/ping', function () {
    $start = microtime(true);
    try {
        \Illuminate\Support\Facades\DB::select('select 1');
        $db = 'terhubung';
    } catch (\Throwable $e) {
        $db = 'gagal terhubung';
    }
    $ok = $db === 'terhubung';

    return response()->json([
        'status' => $ok ? 'success' : 'error',
        'message' => $ok ? 'Gaming Zone API aktif' : 'Gaming Zone API aktif, tetapi database tidak bisa diakses',
        'database' => $db,
        'waktu_db_ms' => round((microtime(true) - $start) * 1000),
        'server_time' => now()->timezone('Asia/Jakarta')->toDateTimeString(),
    ], $ok ? 200 : 503);
});

// Public Authentication
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

// Katalog: LIHAT terbuka untuk semua orang
Route::get('/rooms', [RoomController::class, 'index']);
Route::get('/rooms/{id}', [RoomController::class, 'show']);
Route::get('/tipe-rooms', [TipeRoomController::class, 'index']);
Route::get('/banners', [BannerController::class, 'index']);
Route::get('/consoles', [ConsoleController::class, 'index']);
Route::get('/settings/{key}', [SettingController::class, 'show']);
Route::get('/menus', [MenuController::class, 'index']);
Route::get('/menus/{id}', [MenuController::class, 'show']);

// Beri rating room: wajib login (token Laravel atau Firebase)
Route::middleware('admin.any:login')->post('/rooms/{id}/rating', [RoomController::class, 'rate']);

// Katalog: TAMBAH / UBAH / HAPUS khusus admin
// (token Laravel admin dari POST /login, atau token Firebase admin dari web & aplikasi)
Route::middleware('admin.any')->group(function () {
    Route::post('/rooms', [RoomController::class, 'store']);
    Route::match(['put', 'patch'], '/rooms/{id}', [RoomController::class, 'update']);
    Route::delete('/rooms/{id}', [RoomController::class, 'destroy']);
    Route::post('/tipe-rooms', [TipeRoomController::class, 'store']);
    Route::match(['put', 'patch'], '/tipe-rooms/{id}', [TipeRoomController::class, 'update']);
    Route::delete('/tipe-rooms/{id}', [TipeRoomController::class, 'destroy']);
    Route::post('/banners', [BannerController::class, 'store']);
    Route::match(['put', 'patch'], '/banners/{id}', [BannerController::class, 'update']);
    Route::delete('/banners/{id}', [BannerController::class, 'destroy']);
    Route::post('/consoles', [ConsoleController::class, 'store']);
    Route::match(['put', 'patch'], '/consoles/{id}', [ConsoleController::class, 'update']);
    Route::delete('/consoles/{id}', [ConsoleController::class, 'destroy']);
    Route::match(['put', 'patch'], '/settings/{key}', [SettingController::class, 'update']);
    Route::post('/menus', [MenuController::class, 'store']);
    Route::match(['put', 'patch'], '/menus/{id}', [MenuController::class, 'update']);
    Route::delete('/menus/{id}', [MenuController::class, 'destroy']);

    // Ubah status booking & pesanan cafe
    Route::patch('/bookings/{id}/status', [BookingController::class, 'updateStatus']);
    Route::patch('/orders/{id}/status', [CafeController::class, 'updateOrderStatus']);

    // Notifikasi lama (tabel notifications) untuk admin
    Route::get('/public/notifications', [NotificationController::class, 'index']);
});

// Midtrans Payment APIs
Route::post('/payments/create-transaction', [PaymentController::class, 'createTransaction']);
Route::post('/payments/webhook', [PaymentController::class, 'handleWebhook']);

// Protected & Customer/Admin Routes
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Bookings
    Route::get('/bookings', [BookingController::class, 'index']);
    Route::post('/bookings', [BookingController::class, 'store']);
    Route::get('/bookings/{id}', [BookingController::class, 'show']);

    // Orders Cafe
    Route::get('/orders', [CafeController::class, 'getOrders']);
    Route::post('/orders', [CafeController::class, 'storeOrder']);

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
});

// Fallback guest bookings & orders (if user not logged in via bearer token)
Route::post('/public/bookings', [BookingController::class, 'store']);
Route::get('/public/orders', [CafeController::class, 'getOrders']);
Route::post('/public/orders', [CafeController::class, 'storeOrder']);

// Users Management APIs
// Daftar akun baru: terbuka (registrasi)
Route::post('/users', [UserController::class, 'store']);
// Lihat / ubah / hapus user: KHUSUS ADMIN (token Laravel admin dari POST /login, atau token Firebase admin)
Route::middleware('admin.any')->group(function () {
    Route::get('/users', [UserController::class, 'index']);
    Route::get('/users/{id}', [UserController::class, 'show']);
    Route::match(['put', 'patch'], '/users/{id}', [UserController::class, 'update']);
    Route::delete('/users/{id}', [UserController::class, 'destroy']);
});

// ── API v2: booking room & pesanan cafe (data pelanggan, wajib login Firebase) ──
Route::get('/v2/bookings-public', [TransactionDocController::class, 'publicBookings']);
Route::middleware('firebase.auth')->prefix('v2')->group(function () {
    Route::post('/payments/sync', [TransactionDocController::class, 'syncPayment']);
    Route::post('/link-account', [AccountLinkController::class, 'link']);
    Route::patch('/me/profile', [AccountLinkController::class, 'updateProfile']);
    Route::patch('/me/password', [AccountLinkController::class, 'updatePassword']);
    Route::get('/{type}', [TransactionDocController::class, 'index'])->where('type', 'bookings|cafe-orders');
    Route::post('/{type}', [TransactionDocController::class, 'store'])->where('type', 'bookings|cafe-orders');
    Route::get('/{type}/{id}', [TransactionDocController::class, 'show'])->where('type', 'bookings|cafe-orders');
    Route::match(['put', 'patch'], '/{type}/{id}', [TransactionDocController::class, 'update'])->where('type', 'bookings|cafe-orders');
    Route::delete('/{type}/{id}', [TransactionDocController::class, 'destroy'])->where('type', 'bookings|cafe-orders');

    // Notifikasi pelanggan & admin, favorit, rating
    $docTypes = 'notifikasi|notifikasi-admin|favorites|ratings';
    Route::get('/docs/{type}', [AppDocController::class, 'index'])->where('type', $docTypes);
    Route::post('/docs/{type}', [AppDocController::class, 'store'])->where('type', $docTypes);
    Route::patch('/docs/{type}', [AppDocController::class, 'bulkUpdate'])->where('type', $docTypes);
    Route::get('/docs/{type}/{id}', [AppDocController::class, 'show'])->where('type', $docTypes);
    Route::put('/docs/{type}/{id}', [AppDocController::class, 'upsert'])->where('type', $docTypes);
    Route::patch('/docs/{type}/{id}', [AppDocController::class, 'update'])->where('type', $docTypes);
    Route::delete('/docs/{type}/{id}', [AppDocController::class, 'destroy'])->where('type', $docTypes);
});

// Cek login Firebase -> uid, email, role (dipakai web & Flutter)
Route::middleware('firebase.auth')->get('/firebase/me', function (\Illuminate\Http\Request $request) {
    return response()->json([
        'success' => true,
        'data' => [
            'uid' => $request->attributes->get('firebase_uid'),
            'email' => $request->attributes->get('firebase_email'),
            'role' => $request->attributes->get('firebase_role'),
        ],
    ]);
});

// QA & Testing Endpoint for 500 Internal Server Error
Route::get('/test-500', function () {
    return response()->json([
        'success' => false,
        'message' => 'Simulasi Internal Server Error 500 untuk Pengujian REST API GamingZone'
    ], 500);
});


