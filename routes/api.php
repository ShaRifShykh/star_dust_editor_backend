<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\PublicGalleryController;
use App\Http\Controllers\EffectController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\AdminAuthController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});
Route::post('admin/login', [AdminAuthController::class, 'login']);


Route::post('/contact', [ContactController::class, 'send']);

// Payment routes
Route::get('/stripe/key', [PaymentController::class, 'getPublishableKey']);
Route::post('/create-payment-intent', [PaymentController::class, 'createPaymentIntent']);
Route::post('/confirm-payment', [PaymentController::class, 'confirmPayment']);

Route::post('/export-video', [ExportController::class, 'exportVideo']);
Route::post('/export-gif', [ExportController::class, 'exportGif']);

Route::post('/public-gallery', [PublicGalleryController::class, 'store']);

Route::prefix('effects')->group(function () {
    Route::get('/', [EffectController::class, 'index']);
    Route::get('/getEffects', [EffectController::class, 'getCategoryEffects']);
    Route::get('/stats', [EffectController::class, 'stats']);
    Route::get('/{id}', [EffectController::class, 'show'])->whereNumber('id');
    Route::post('/', [EffectController::class, 'store']);
    Route::delete('/{id}', [EffectController::class, 'destroy']);
});
Route::post('register', [AdminAuthController::class, 'register']);

Route::get('/categories', [CategoryController::class, 'index']);
Route::post('/categories', [CategoryController::class, 'AddCategories']);
Route::put('/categories/{category}', [CategoryController::class, 'update']);
Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);
