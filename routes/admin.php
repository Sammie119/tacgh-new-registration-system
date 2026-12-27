<?php

use App\Enums\RolesEnum;
use App\Http\Controllers\Admin\AccommodationBlockController;
use App\Http\Controllers\Admin\AccommodationController;
use App\Http\Controllers\Admin\AccommodationRoomController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\AssignedRoomEpisodeController;
use App\Http\Controllers\Admin\AttendanceController;
use App\Http\Controllers\Admin\CashPaymentController;
use App\Http\Controllers\Admin\ChooseEventController;
use App\Http\Controllers\Admin\DownloadController;
use App\Http\Controllers\Admin\DropdownController;
use App\Http\Controllers\Admin\EventController;
use App\Http\Controllers\Admin\EventFeesController;
use App\Http\Controllers\Admin\EventVenueController;
use App\Http\Controllers\Admin\FinanceController;
use App\Http\Controllers\Admin\FormController;
use App\Http\Controllers\Admin\MessageController;
use App\Http\Controllers\Admin\NotificationLogController;
use App\Http\Controllers\Admin\PaymentAttemptController;
use App\Http\Controllers\Admin\PaymentTransferController;
use App\Http\Controllers\Admin\PaystackReconciliationController;
use App\Http\Controllers\Admin\PromotionController;
use App\Http\Controllers\Admin\RegistrantUpdateController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\RegistrantController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'write'])->group(function () {
    // Picking an active event must work while the user has none.
    Route::get('/admin/choose_event', [ChooseEventController::class, 'show'])->name('event.choose');
    Route::post('/admin/choose_event', [ChooseEventController::class, 'store'])->name('event.choose.store');

    Route::prefix('admin')->group(function () {
        Route::controller(AdminController::class)->group(function () {
            Route::get('/dashboard', 'index')->middleware(['verified'])->name('dashboard');
        });

        // System Admin menu (setup): System Admin only - not Super Admin.
        Route::group(['middleware' => ['role:'.RolesEnum::SYSTEMADMIN->value]], function () {
            Route::controller(DropdownController::class)->group(function () {
                Route::get('/categories', 'indexCategory')->name('categories');
                Route::post('/category', 'storeCategory')->name('category');
                Route::put('/category', 'updateCategory')->name('category');

                Route::get('/dropdowns', 'index')->name('dropdowns');
                Route::post('/dropdown', 'store')->name('dropdown');
            });

            Route::controller(EventController::class)->group(function () {
                Route::get('/events', 'index')->name('events');
                Route::post('/event', 'store')->name('event');
                Route::put('/event', 'update')->name('event');
            });

            Route::controller(EventVenueController::class)->group(function () {
                Route::get('/venues', 'index')->name('venues');
                Route::post('/venue', 'store')->name('venue');
                Route::put('/venue', 'update')->name('venue');
            });

            Route::controller(EventFeesController::class)->group(function () {
                Route::post('/fees', 'store')->name('fees');
            });

            Route::controller(PromotionController::class)->group(function () {
                Route::post('/promotions', 'store')->name('promotions');
            });

            Route::controller(DownloadController::class)->group(function () {
                Route::get('/downloads', 'index')->name('downloads');
                Route::post('/download', 'store')->name('download');
                Route::put('/download', 'update')->name('download');
            });

        });

        Route::group(['middleware' => ['role:'.RolesEnum::SYSTEMADMIN->value.'|'.RolesEnum::SUPERADMIN->value]], function () {
            Route::post('/event/switch', [EventController::class, 'switch'])->name('event.switch');

            Route::controller(FormController::class)->group(function () {
                Route::get('/forms', 'index')->name('forms');
                Route::post('/forms', 'store')->name('forms.store');
                Route::put('/forms', 'update')->name('forms.store');
                Route::get('/forms/{form}/report', 'report')->name('forms.report');
                Route::get('/forms/{form}/export', 'export')->name('forms.export');
            });

            Route::controller(ReportController::class)->group(function () {
                Route::get('/tokens_report', 'tokens')->name('tokens_report');
            });

            // Custom SMS / WhatsApp messages to registrants.
            Route::controller(MessageController::class)->group(function () {
                Route::get('/messages', 'index')->name('messages');
                Route::get('/messages/create', 'create')->name('messages.create');
                Route::get('/messages/people', 'people')->name('messages.people');
                Route::post('/messages/preview', 'preview')->name('messages.preview');
                Route::post('/messages', 'store')->name('messages.store');
                Route::get('/messages/{campaign}', 'show')->whereNumber('campaign')->name('messages.show');
                Route::post('/messages/{campaign}/send_next', 'sendNext')->whereNumber('campaign')->name('messages.send_next');
                Route::post('/messages/{campaign}/retry_failed', 'retryFailed')->whereNumber('campaign')->name('messages.retry_failed');
                Route::post('/messages/{campaign}/cancel', 'cancel')->whereNumber('campaign')->name('messages.cancel');
            });
        });

        // Registrars can look up registrants, but have no room or money actions.
        Route::group(['middleware' => ['role:'.RolesEnum::SYSTEMADMIN->value.'|'.RolesEnum::ROOMALLOCATOR->value.'|'.RolesEnum::SUPERADMIN->value.'|'.RolesEnum::REGISTRAR->value]], function () {
            Route::controller(RegistrantController::class)->group(function () {
                Route::get('/all_registrant', 'index')->name('all_registrant');
                Route::get('/all_registrant/export', 'export')->name('all_registrant.export');
            });
        });

        // Correcting a registrant's details: admins and Registrars (not room staff).
        Route::group(['middleware' => ['role:'.RolesEnum::SYSTEMADMIN->value.'|'.RolesEnum::SUPERADMIN->value.'|'.RolesEnum::REGISTRAR->value]], function () {
            Route::put('/registrants/{stage}', [RegistrantUpdateController::class, 'update'])->whereNumber('stage')->name('registrants.update');
        });

        Route::group(['middleware' => ['role:'.RolesEnum::SYSTEMADMIN->value.'|'.RolesEnum::ROOMALLOCATOR->value.'|'.RolesEnum::SUPERADMIN->value]], function () {

            Route::controller(AccommodationController::class)->group(function () {
                Route::get('/accommodations/{id}', 'index')->name('accommodations');
                Route::post('/accommodation', 'store')->name('accommodation');
                Route::put('/accommodation_single', 'update')->name('accommodation_single');

                Route::get('allocate_room', 'allocateRoomsSingle')->name('allocate_room');
                Route::get('occupancy_report', 'occupancyReport')->name('occupancy_report');
                Route::get('occupancy_report/export', 'exportOccupancyReport')->name('occupancy_report.export');
                Route::get('batch_room_allocation', 'batchRoomAllocationIndex')->name('batch_room_allocation');
                Route::post('batch_room_allocation', 'assignRoomsForBatch')->name('batch_room_allocation.assign');
            });

            Route::controller(AccommodationBlockController::class)->group(function () {
                Route::post('/blocks', 'store')->name('blocks');
            });

            Route::controller(AccommodationRoomController::class)->group(function () {
                Route::post('/rooms', 'store')->name('rooms');
                Route::get('/room/{id}', 'show')->name('room');
                Route::post('/room/{id}', 'update')->name('room');
            });

            Route::controller(AssignedRoomEpisodeController::class)->group(function () {
                Route::post('/add_roommate', 'addRoomMate')->name('add_roommate');
                Route::post('/transfer_roommate', 'transferRoomMate')->name('transfer_roommate');
            });

            Route::post('/registrants/{stage}/attendance', [AttendanceController::class, 'update'])->name('registrant.attendance');
        });

        Route::group(['middleware' => ['role:'.RolesEnum::SYSTEMADMIN->value.'|'.RolesEnum::FINANCE->value.'|'.RolesEnum::SUPERADMIN->value]], function () {
            Route::controller(FinanceController::class)->group(function () {
                Route::get('/payments', 'index')->name('payments');
                Route::get('/payments/export', 'export')->name('payments.export');
                Route::get('/outstanding_balances', 'outstandingBalances')->name('outstanding_balances');
            });
            Route::controller(CashPaymentController::class)->group(function () {
                Route::get('/cash_payments', 'index')->name('cash_payments');
                Route::get('/cash_payments/export', 'export')->name('cash_payments.export');
                Route::post('/cash_payment', 'store')->name('cash_payment');
                Route::post('/cash_payment/batch', 'storeBatch')->name('cash_payment.batch');
                Route::post('/cash_payment/{receipt}/void', 'void')->name('cash_payment.void');
            });
            Route::controller(PaymentTransferController::class)->group(function () {
                Route::get('/payments/{payment}/transfer', 'create')->whereNumber('payment')->name('payment_transfer.create');
                Route::post('/payments/{payment}/transfer/review', 'review')->whereNumber('payment')->name('payment_transfer.review');
                Route::post('/payments/{payment}/transfer', 'store')->whereNumber('payment')->name('payment_transfer.store');
            });
            Route::controller(PaymentAttemptController::class)->group(function () {
                Route::get('/payment_attempts', 'index')->name('payment_attempts');
                Route::get('/payment_attempts/export', 'export')->name('payment_attempts.export');
                Route::post('/payment_attempts/{attempt}/check', 'check')->name('payment_attempts.check');
            });
            Route::controller(PaystackReconciliationController::class)->group(function () {
                Route::get('/paystack_reconciliation', 'index')->name('paystack_reconciliation');
                Route::get('/paystack_reconciliation/export', 'export')->name('paystack_reconciliation.export');
                Route::post('/paystack_reconciliation/record', 'record')->name('paystack_reconciliation.record');
            });
            Route::controller(FinanceController::class)->group(function () {
                Route::post('/financial_clearance', 'financialClearance')->name('financial_clearance');
                Route::post('/financial_clearance/no_fee', 'clearAllNoFee')->name('financial_clearance.no_fee');
                Route::get('/financial_entries', 'financialEntryIndex')->name('financial_entries');
                Route::post('/financial_entry', 'financialEntry')->name('financial_entry');
                Route::put('/financial_entry', 'financialEntryUpdate')->name('financial_entry');
                Route::get('/financial_report', 'financialReport')->name('financial_report');
                Route::get('/print_financial_report/{report}', 'printFinancialReport')->name('print_financial_report');

                Route::post('/store_online_payment_correction', 'onlinePaymentCorrectionStore')->name('store_online_payment_correction');
                Route::post('/check_payment_confirmation', 'checkPaymentConfirmation')->name('check_payment_confirmation');
            });
        });

        Route::group(['middleware' => ['role:'.RolesEnum::SYSTEMADMIN->value.'|'.RolesEnum::ROOMALLOCATOR->value.'|'.RolesEnum::FINANCE->value.'|'.RolesEnum::SUPERADMIN->value]], function () {
            Route::controller(ReportController::class)->group(function () {
                Route::get('/demographics_report', 'demographics')->name('demographics_report');
                Route::get('/demographics_report/registrants', 'demographicRegistrants')->name('demographics_report.registrants');
                Route::get('/demographics_report/registrants/print', 'printDemographicRegistrants')->name('demographics_report.registrants.print');
            });

            Route::get('/notification_log', [NotificationLogController::class, 'index'])->name('notification_log');
        });

    });
});
