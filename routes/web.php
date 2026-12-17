<?php

use App\Http\Controllers\Admin\DownloadController;
use App\Http\Controllers\Admin\ResponseController;
use App\Http\Controllers\RegistrantController;
use App\Models\Admin\Event;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return view('welcome', ['flyerUrl' => Event::landingFlyerUrl()]);
});

Route::get('/registrant_login', function () {
    return view('login');
})->name('registrant_login');

Route::controller(RegistrantController::class)->group(function () {
    Route::get('/registration', 'register')->name('registrant.registration');
    Route::post('/registration', 'store')->name('registrant.store')->middleware('throttle:registrant-forms');
    Route::post('/registration/resend_token', 'resendToken')->name('registrant.resend_token')->middleware('throttle:registrant-forms');
    Route::post('/registration_lookup', 'lookupPreviousRegistrant')->name('registrant.lookup')->middleware('throttle:registrant-lookup');
    Route::post('/registration_confirm', 'individualRegistrationConfirm')->name('registrant.confirm')->middleware('throttle:registrant-forms');
    Route::post('/registration_update', 'individualRegistrationUpdate')->name('registrant.update')->middleware('throttle:registrant-forms');
    Route::post('/registration_batch', 'batchRegistrationStage')->name('registrant.batch')->middleware('throttle:registrant-batch');
    Route::get('/registrant_download', 'exportRegistrationStage')->name('registrant_download');

    Route::post('/registrant_login', 'registrationLogin')->name('registrant_login')->middleware('throttle:registrant-login');
    Route::get('/registrant_page', 'individualLogin')->name('registrant_page');
    Route::get('/registrant/slip', 'slip')->name('registrant.slip');
    Route::get('/registrant_page_batch', 'batchLogin')->name('registrant_page_batch');

    Route::post('/make_payment', 'registrantMakePayment')->name('make_payment')->middleware('throttle:registrant-forms');

    Route::get('/registrant/batch/confirmation/{id}', 'batchRegistrationConfirm');
    Route::get('/registrant/batch/new_member', 'batchNewMember')->name('batch.new_member');
    Route::post('/batch_add_member', 'batchAddMember')->name('batch.add_member')->middleware('throttle:registrant-forms');
    Route::post('/batch_confirm', 'batchRegistrationConfirmation')->name('batch.confirm')->middleware('throttle:registrant-forms');
    Route::post('/batch_payment', 'batchPayment')->name('batch_payment')->middleware('throttle:registrant-forms');
    Route::post('/batch_include_member/{match}', 'batchIncludeMember')->name('batch.include_member')->middleware('throttle:registrant-forms');
    Route::post('/batch_include_all', 'batchIncludeAll')->name('batch.include_all')->middleware('throttle:registrant-forms');
    Route::post('/batch_exclude_member/{match}', 'batchExcludeMember')->name('batch.exclude_member')->middleware('throttle:registrant-forms');

    Route::post('/registrant_logout', 'registrantLogout')->name('registrant_logout');

    Route::get('/remove_registrant_from_batch/{id}', 'removeFromBatch')->name('remove_registrant_from_batch');
});

Route::get('/download.file/{file_path}', [DownloadController::class, 'downloadFile'])->name('registrant.download.file');

Route::controller(ResponseController::class)->group(function () {
    Route::get('/forms/{slug}', 'showForm')->name('forms.public');
    Route::post('/forms/{slug}', 'storeResponse')->name('forms.submit');
});
