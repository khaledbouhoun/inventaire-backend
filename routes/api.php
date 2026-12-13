<?php

use App\Http\Controllers\ApiRootController;
use App\Http\Controllers\PointageController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\UserController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\LemplacementController;
use App\Http\Controllers\GestQrController;
use App\Http\Controllers\InvontaieController;
use App\Http\Controllers\SettingsController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| api.key   shared X-API-KEY: filters casual traffic only, it is NOT an
|           identity (it is extractable from the APK).
| employee  personal Sanctum token (Authorization: Bearer); identifies the
|           employee. Without a token: 401, unless the legacy transition
|           switch (ALLOW_LEGACY_CLIENTS) is on.
| admin     administrator role required.
|
| Ownership (an employee only reads/writes their own lines and QR records)
| is enforced in the controllers. See docs/AUTH.md.
*/

// Public API landing page (GET /api): no key, discloses nothing sensitive.
Route::get('/', ApiRootController::class);

Route::middleware('api.key')->group(function () {

  // Health check
  Route::get('/test', function () {
    return response()->json(['message' => 'API is working!']);
  });

  // -------------------------------
  // Login screen (no token yet)
  // -------------------------------
  Route::post('/user/login', [UserController::class, 'login'])->middleware('throttle:login');
  Route::get('/user/directory', [UserController::class, 'directory']);
  // Windows back-office login dropdown: administrator names only.
  Route::get('/user/admins', [UserController::class, 'admins']);

  Route::middleware('employee')->group(function () {

    // -------------------------------
    // User Routes
    // -------------------------------
    Route::prefix('user')->group(function () {
      Route::get('/me', [UserController::class, 'me']);
      Route::post('/logout', [UserController::class, 'logout']);
      Route::middleware('admin')->group(function () {
        Route::get('/', [UserController::class, 'index']);
        Route::post('/register', [UserController::class, 'register']);
        Route::post('/update', [UserController::class, 'updateuser']);
        Route::delete('/{usr_no}', [UserController::class, 'destroy'])->whereNumber('usr_no');
      });
    });

    // -------------------------------
    // Client settings (client_mode: qr | barcode)
    // -------------------------------
    Route::get('/settings', [SettingsController::class, 'show']);
    Route::post('/settings', [SettingsController::class, 'update'])->middleware('admin');

    // -------------------------------
    // Product Routes
    // -------------------------------
    Route::prefix('products')->group(function () {
      // Registered before /{prd_no} so "import" is never taken for a product number.
      Route::post('/import', [ProductController::class, 'import'])->middleware('admin');
      Route::get('/limit', [ProductController::class, 'limit']);
      Route::get('/', [ProductController::class, 'index']);
      Route::post('/', [ProductController::class, 'store'])->middleware('admin');
      Route::get('/search/{searchQuery}', [ProductController::class, 'search']);
      Route::get('/{prd_no}', [ProductController::class, 'show']);
      // Employees: QR value only (checked in the controller).
      Route::post('/{prd_no}', [ProductController::class, 'update']);
      Route::delete('/{prd_no}', [ProductController::class, 'destroy'])->middleware('admin');
    });

    // -------------------------------
    // Lemplacement Routes
    // -------------------------------
    Route::prefix('lemplacements')->group(function () {
      Route::get('/', [LemplacementController::class, 'index']);
      Route::get('/{id}', [LemplacementController::class, 'show']);
      Route::middleware('admin')->group(function () {
        Route::post('/', [LemplacementController::class, 'store']);
        Route::post('/{id}', [LemplacementController::class, 'update']);
        Route::delete('/{id}', [LemplacementController::class, 'destroy']);
      });
    });

    // -------------------------------
    // Gestqr Routes (Composite Key) — scoped to the employee
    // -------------------------------
    Route::prefix('gestqr')->group(function () {
      Route::get('/', [GestQrController::class, 'index']);
      Route::post('/', [GestQrController::class, 'store']);
      // One QR generation = product prd_qr + QR record, atomically (newer phones; older ones keep the two requests).
      Route::post('/generate', [GestQrController::class, 'generate']);
      // Products that already have a QR record at an emplacement (any employee).
      Route::get('/generated', [GestQrController::class, 'generated']);
      Route::delete('/{lemp}/{usr}/{no}', [GestQrController::class, 'destroy']);
      Route::get('/{lemp}/{usr}', [GestQrController::class, 'show']);
    });

    // -------------------------------
    // Pointage Routes
    // -------------------------------
    Route::prefix('pointages')->group(function () {
      Route::get('/', [PointageController::class, 'index']);
      Route::get('/{id}', [PointageController::class, 'show']);
      Route::middleware('admin')->group(function () {
        Route::post('/', [PointageController::class, 'store']);
        Route::post('/{id}', [PointageController::class, 'update']);
        Route::delete('/{id}', [PointageController::class, 'destroy']);
      });
    });

    // -------------------------------
    // Invontaie Routes — scoped to the employee
    // -------------------------------
    Route::prefix('invontaies')->group(function () {
      Route::get('/', [InvontaieController::class, 'index']);
      Route::get('/changes', [InvontaieController::class, 'changes']);
      Route::post('/', [InvontaieController::class, 'store']);
      Route::get('/{id}', [InvontaieController::class, 'show']);
      Route::middleware('admin')->group(function () {
        Route::post('/{id}', [InvontaieController::class, 'update']);
        Route::post('/{id}/restore', [InvontaieController::class, 'restore']);
        Route::delete('/{id}', [InvontaieController::class, 'destroy']);
      });
    });
  });
});
