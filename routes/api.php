<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// Paystack posts every successful charge here (signature-checked).
Route::post('/paystack/webhook', \App\Http\Controllers\PaystackWebhookController::class)
    ->withoutMiddleware('throttle:api')
    ->name('paystack.webhook');
