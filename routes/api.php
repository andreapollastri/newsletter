<?php

use App\Http\Controllers\Api\AutomationController;
use App\Http\Controllers\Api\CampaignController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\FieldController;
use App\Http\Controllers\Api\MessageActionController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\NewsletterReportController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SegmentController;
use App\Http\Controllers\Api\SubscriberController;
use App\Http\Controllers\Api\SuppressionController;
use App\Http\Controllers\Api\TagController;
use App\Http\Controllers\Api\TemplateController;
use App\Http\Middleware\MarkDeprecatedApi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| What 2.x had, at /api/v1 and — for the whole 3.x line — at /api too
|--------------------------------------------------------------------------
|
| The unversioned addresses answer as before, with a `Deprecation` header and a link to their
| successor. Route names carry an `api.` prefix: the web interface owns the bare ones.
*/

$inherited = function (): void {
    Route::get('/user', fn (Request $request) => $request->user());

    Route::get('/reports/newsletter', NewsletterReportController::class);

    Route::apiResource('tags', TagController::class);
    Route::apiResource('subscribers', SubscriberController::class);
    Route::apiResource('templates', TemplateController::class);

    Route::scopeBindings()->group(function (): void {
        Route::apiResource('campaigns', CampaignController::class);
        Route::apiResource('campaigns.messages', MessageController::class);
    });
};

Route::middleware(['auth:sanctum', 'abilities:api', 'throttle:api', MarkDeprecatedApi::class])->name('api.')->group($inherited);

Route::middleware(['auth:sanctum', 'abilities:api', 'throttle:api'])->prefix('v1')->name('api.v1.')->group(function () use ($inherited): void {
    $inherited();

    // New in version 3
    Route::get('/reports/overview', [ReportController::class, 'overview'])->name('reports.overview');

    Route::get('/subscribers/{subscriber}/personal-data', [SubscriberController::class, 'personalData'])->name('subscribers.personal-data');
    Route::post('/subscribers/{subscriber}/erase', [SubscriberController::class, 'erase'])->name('subscribers.erase');

    Route::apiResource('fields', FieldController::class);

    Route::get('/segments/fields', [SegmentController::class, 'catalogue'])->name('segments.fields');
    Route::post('/segments/preview', [SegmentController::class, 'preview'])->name('segments.preview');
    Route::apiResource('segments', SegmentController::class);

    Route::post('/automations/{automation}/activate', [AutomationController::class, 'activate'])->name('automations.activate');
    Route::post('/automations/{automation}/pause', [AutomationController::class, 'pause'])->name('automations.pause');
    Route::apiResource('automations', AutomationController::class);

    // What other systems tell us happened to a subscriber: automations can start from it.
    Route::get('/events', [EventController::class, 'index'])->name('events.index');
    Route::post('/events', [EventController::class, 'store'])->name('events.store');
    Route::get('/automations/{automation}/deliveries', [AutomationController::class, 'deliveries'])->name('automations.deliveries');

    Route::get('/suppression', [SuppressionController::class, 'index'])->name('suppression.index');
    Route::post('/suppression', [SuppressionController::class, 'store'])->name('suppression.store');

    Route::scopeBindings()->prefix('/campaigns/{campaign}/messages/{message}')->name('messages.')->controller(MessageActionController::class)->group(function (): void {
        Route::get('/report', 'report')->name('report');
        Route::get('/checklist', 'checklist')->name('checklist');
        Route::get('/versions', 'versions')->name('versions');
        Route::post('/versions/{number}/restore', 'restore')->name('versions.restore')->whereNumber('number');
        Route::post('/pause', 'pause')->name('pause');
        Route::post('/resume', 'resume')->name('resume');
    });
});
