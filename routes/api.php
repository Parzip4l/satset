<?php

use App\Http\Controllers\Api\Intranet\SatsetApprovalController;
use App\Http\Controllers\Api\Mobile\Satset\MobileSatsetAuthController;
// Import Controller yang baru dibuat
use App\Http\Controllers\Api\Mobile\Satset\MobileSatsetTicketController;
use App\Http\Controllers\Api\V1\BumAnalyticsApiController;
use App\Http\Controllers\Api\V1\MasterApiController;
use App\Http\Controllers\Api\V1\TicketApiController;
use App\Http\Controllers\Master\TicketFormSchemaController;
use App\Http\Middleware\RestrictSppdOperator;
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

Route::prefix('/bum/analytics')->group(function () {
    Route::get('/summary', [BumAnalyticsApiController::class, 'summary']);
    Route::get('/usage-trend', [BumAnalyticsApiController::class, 'usageTrend']);
    Route::get('/usage-forecast', [BumAnalyticsApiController::class, 'usageForecast']);
    Route::get('/stock-forecast', [BumAnalyticsApiController::class, 'stockForecast']);
    Route::get('/request-trend', [BumAnalyticsApiController::class, 'requestTrend']);
    Route::get('/meeting-consumption-trend', [BumAnalyticsApiController::class, 'meetingConsumptionTrend']);
    Route::get('/receiving-trend', [BumAnalyticsApiController::class, 'receivingTrend']);
    Route::get('/procurement-recommendation', [BumAnalyticsApiController::class, 'procurementRecommendation']);
});

Route::prefix('mobile/v1/satset')->group(function () {
    Route::post('/auth/sso-exchange', [MobileSatsetAuthController::class, 'exchange']);

    Route::middleware(['satset.mobile', RestrictSppdOperator::class])->group(function () {
        Route::post('/auth/logout', [MobileSatsetAuthController::class, 'logout'])->name('mobile.satset.logout');
        Route::get('/me', [MobileSatsetTicketController::class, 'me'])->name('mobile.satset.me');
        Route::get('/bootstrap', [MobileSatsetTicketController::class, 'bootstrap'])->name('mobile.satset.bootstrap');
        Route::post('/tickets/{ticket}/cancel', \App\Http\Controllers\RequesterTicketCancellationController::class)->name('mobile.satset.requests.cancel');
        Route::post('/it/configuration/versions/{version}/sla-preview', \App\Http\Controllers\It\SlaPreviewController::class);
        Route::post('/it/configuration/versions/{version}/preview', [\App\Http\Controllers\It\ConfigurationController::class, 'preview']);
        Route::prefix('it')->controller(\App\Http\Controllers\It\WorkflowController::class)->group(function () {
            Route::get('/practices', [\App\Http\Controllers\It\PracticeController::class,'index']);
            Route::post('/practices', [\App\Http\Controllers\It\PracticeController::class,'store']);
            Route::get('/practices/{record}', [\App\Http\Controllers\It\PracticeController::class,'show']);
            Route::post('/practices/{record}/{action}', [\App\Http\Controllers\It\PracticeController::class,'action']);
            Route::get('/operations', [\App\Http\Controllers\It\OperationsController::class,'index']);
            Route::get('/operations/health', [\App\Http\Controllers\It\OperationsController::class,'health']);
            Route::post('/operations/notifications/{notification}/read', [\App\Http\Controllers\It\OperationsController::class,'read']);
            Route::get('/tickets', 'index')->name('mobile.satset.requests.it.index');
            Route::get('/catalog', 'create')->name('mobile.satset.requests.it.create');
            Route::post('/form', 'form')->name('mobile.satset.requests.it.form');
            Route::post('/tickets', 'store')->name('mobile.satset.requests.it.store');
            Route::get('/tickets/{ticket}', 'show')->name('mobile.satset.requests.it.show');
            Route::post('/tickets/{ticket}/form', 'reviseForm')->name('mobile.satset.requests.it.revise');
            Route::post('/tickets/{ticket}/actions/{action}', 'action')->name('mobile.satset.requests.it.action');
            Route::get('/tickets/{ticket}/attachments/{attachment}', 'attachment')->name('mobile.satset.requests.it.attachment');
            Route::get('/approvals', 'approvals');
            Route::get('/approvals/{approval}', 'approval');
            Route::post('/approvals/{approval}/decision', 'decide');
            Route::get('/notifications', 'notifications')->name('mobile.satset.requests.it.notifications');
            Route::post('/notifications/{notification}/read', 'readNotification')->name('mobile.satset.requests.it.notifications.read');
        });
        Route::get('/tickets', [MobileSatsetTicketController::class, 'index'])->name('mobile.satset.requests.index');
        Route::get('/tickets/{ticket}', [MobileSatsetTicketController::class, 'show'])->name('mobile.satset.requests.show');
        Route::get('/tickets/{ticket}/history', [MobileSatsetTicketController::class, 'history'])->name('mobile.satset.requests.history');
        Route::post('/tickets/general', [MobileSatsetTicketController::class, 'storeGeneral'])->name('mobile.satset.requests.general');
        Route::post('/tickets/consumption', [MobileSatsetTicketController::class, 'storeConsumption'])
            ->middleware(\App\Http\Middleware\TraceGaSubmission::class.':consumption')->name('mobile.satset.requests.consumption');
        Route::post('/tickets/atk-rtk', [MobileSatsetTicketController::class, 'storeAtkRtk'])
            ->middleware(\App\Http\Middleware\TraceGaSubmission::class.':atk_rtk')->name('mobile.satset.requests.atk-rtk');
        Route::post('/tickets/ga-request-finding', [MobileSatsetTicketController::class, 'storeGaRequestFinding'])->name('mobile.satset.requests.ga-request-finding');
        Route::post('/tickets/{ticket}/comments', [MobileSatsetTicketController::class, 'comment'])->name('mobile.satset.requests.comment');
        Route::post('/tickets/{ticket}/attachments', [MobileSatsetTicketController::class, 'uploadAttachment'])->name('mobile.satset.requests.attachments');
        Route::post('/tickets/{ticket}/approvals/{approval}', [MobileSatsetTicketController::class, 'approve']);
    });
});

Route::prefix('intranet/v1/satset')
    ->middleware('satset.intranet')
    ->group(function () {
        Route::get('/request-types', [SatsetApprovalController::class, 'requestTypes']);
        Route::get('/approvals', [SatsetApprovalController::class, 'index']);
        Route::get('/approvals/{approval}', [SatsetApprovalController::class, 'show']);
        Route::post('/approvals/{approval}/decision', [SatsetApprovalController::class, 'decide']);
    });

// ========================================================================
// API V1 ROUTES
// ========================================================================

Route::prefix('v1')->group(function () {

    // --------------------------------------------------------------------
    // MASTER DATA (Public / No Auth for Testing)
    // --------------------------------------------------------------------
    // URL: GET /api/v1/master/problem-categories
    Route::get('/master/problem-categories', [MasterApiController::class, 'getProblemCategories']);
    Route::get('/master/ticket-categories', [MasterApiController::class, 'getTicketCategories']);
    Route::get('/master/ticket-status', [MasterApiController::class, 'getTicketStatus']);
    Route::get('/master/ticket-priorities', [MasterApiController::class, 'getTicketPriorities']);
    Route::get('/master/impacts', [MasterApiController::class, 'getImpacts']);
    Route::get('/master/urgencies', [MasterApiController::class, 'getUrgencies']);

    // --------------------------------------------------------------------
    // TICKET MODULE
    // --------------------------------------------------------------------
    Route::get('/tickets', [TicketApiController::class, 'index']);
    Route::get('/tickets/{id}/history', [TicketApiController::class, 'history']);
    Route::post('/tickets', [TicketApiController::class, 'store']);
    Route::put('/tickets/{id}', [TicketApiController::class, 'update']);
    Route::get('/tickets/{id}', [TicketApiController::class, 'show']);

    Route::get('/ticket-form-schema/{category}', [TicketFormSchemaController::class, 'getSchemaApi']);

    Route::prefix('/bum/analytics')->group(function () {
        Route::get('/summary', [BumAnalyticsApiController::class, 'summary']);
        Route::get('/usage-trend', [BumAnalyticsApiController::class, 'usageTrend']);
        Route::get('/usage-forecast', [BumAnalyticsApiController::class, 'usageForecast']);
        Route::get('/stock-forecast', [BumAnalyticsApiController::class, 'stockForecast']);
        Route::get('/request-trend', [BumAnalyticsApiController::class, 'requestTrend']);
        Route::get('/meeting-consumption-trend', [BumAnalyticsApiController::class, 'meetingConsumptionTrend']);
        Route::get('/receiving-trend', [BumAnalyticsApiController::class, 'receivingTrend']);
        Route::get('/procurement-recommendation', [BumAnalyticsApiController::class, 'procurementRecommendation']);
    });

    /*
    Route::middleware('auth:sanctum')->group(function () {
        // Route yang butuh token taruh sini
    });
    */
});
