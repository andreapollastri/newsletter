<?php

use App\Http\Controllers\Auth\EmailCodeController;
use App\Http\Controllers\Auth\PasskeyChallengeController;
use App\Http\Controllers\AutomationWebhookController;
use App\Http\Controllers\MailWebhookController;
use App\Http\Controllers\PreferencesController;
use App\Http\Controllers\SharedReportController;
use App\Http\Controllers\SubscribeController;
use App\Http\Controllers\TrackingController;
use App\Http\Controllers\Web\AccountController;
use App\Http\Controllers\Web\ApiTokenController;
use App\Http\Controllers\Web\AuditLogController;
use App\Http\Controllers\Web\AutomationController;
use App\Http\Controllers\Web\BrandController;
use App\Http\Controllers\Web\BundleController;
use App\Http\Controllers\Web\CampaignController;
use App\Http\Controllers\Web\ContentVersionController;
use App\Http\Controllers\Web\CustomFieldController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\ImportController;
use App\Http\Controllers\Web\InvitationController;
use App\Http\Controllers\Web\MediaController;
use App\Http\Controllers\Web\MessageController;
use App\Http\Controllers\Web\NotificationController;
use App\Http\Controllers\Web\ReportController;
use App\Http\Controllers\Web\RoleController;
use App\Http\Controllers\Web\SavedBlockController;
use App\Http\Controllers\Web\SearchController;
use App\Http\Controllers\Web\SegmentController;
use App\Http\Controllers\Web\SenderIdentityController;
use App\Http\Controllers\Web\SendingController;
use App\Http\Controllers\Web\SettingsController;
use App\Http\Controllers\Web\SsoController;
use App\Http\Controllers\Web\SsoProviderController;
use App\Http\Controllers\Web\SubscriberController;
use App\Http\Controllers\Web\SuppressionController;
use App\Http\Controllers\Web\TagController;
use App\Http\Controllers\Web\TemplateController;
use App\Http\Controllers\Web\UpdateController;
use App\Http\Controllers\Web\UserController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public pages: sign-up, confirmation, unsubscribe, tracking
|--------------------------------------------------------------------------
*/

Route::get('/subscribe', [SubscribeController::class, 'showForm'])->name('subscribe.form');
Route::post('/subscribe', [SubscribeController::class, 'subscribe'])->name('subscribe.store')->middleware('throttle:subscribe');
// The same sign-up for a form pasted into another site, which has no token of ours to send.
Route::post('/subscribe/embedded', [SubscribeController::class, 'subscribe'])->name('subscribe.embedded')->middleware('throttle:subscribe')->withoutMiddleware([ValidateCsrfToken::class]);
Route::get('/subscribe/confirm/{token}', [SubscribeController::class, 'confirm'])->name('subscribe.confirm');

Route::post('/unsubscribe/test', [SubscribeController::class, 'testUnsubscribe'])->name('unsubscribe.test')->withoutMiddleware([ValidateCsrfToken::class]);
Route::get('/unsubscribe/{subscriber}', [SubscribeController::class, 'unsubscribe'])->name('unsubscribe');
Route::post('/unsubscribe/{subscriber}', [SubscribeController::class, 'oneClickUnsubscribe'])->name('unsubscribe.oneClick')->withoutMiddleware([ValidateCsrfToken::class]);
Route::post('/unsubscribe/{subscriber}/confirm', [SubscribeController::class, 'confirmUnsubscribe'])->name('unsubscribe.confirm');
Route::post('/unsubscribe/{subscriber}/topics', [SubscribeController::class, 'leaveTopics'])->name('unsubscribe.topics')->middleware('throttle:subscribe');
Route::post('/unsubscribe/{subscriber}/reason', [SubscribeController::class, 'reason'])->name('unsubscribe.reason')->middleware('throttle:subscribe');

// Signed links from the emails: the person's own choices, and a message read on the web.
Route::get('/preferences/{subscriber}', [PreferencesController::class, 'show'])->name('preferences.show');
Route::post('/preferences/{subscriber}', [PreferencesController::class, 'update'])->name('preferences.update');
Route::post('/preferences', [PreferencesController::class, 'sendLink'])->name('preferences.link')->middleware('throttle:subscribe');
Route::get('/view/{messageSend}', [PreferencesController::class, 'message'])->name('messages.view');
Route::get('/senders/{sender}/verify/{token}', [SenderIdentityController::class, 'verify'])->name('senders.verify');

// A report shared with someone who has no account: read-only, expiring, revocable.
Route::get('/r/{token}', [SharedReportController::class, 'show'])->name('reports.shared')->middleware('throttle:60,1');
Route::get('/r/{token}/pdf', [SharedReportController::class, 'pdf'])->name('reports.shared.pdf')->middleware('throttle:10,1');

// What mail providers report about emails already sent. Each call is verified by its own endpoint.
// The actions name their controller: "resend" alone would be taken for the Resend class of its SDK.
Route::prefix('/webhooks/mail')->name('webhooks.mail.')->middleware('throttle:600,1')->withoutMiddleware([ValidateCsrfToken::class])->group(function (): void {
    Route::post('/resend', [MailWebhookController::class, 'resend'])->name('resend');
    Route::post('/postmark', [MailWebhookController::class, 'postmark'])->name('postmark');
    Route::post('/mailgun', [MailWebhookController::class, 'mailgun'])->name('mailgun');
    Route::post('/ses', [MailWebhookController::class, 'ses'])->name('ses');
    // One address for each provider of Settings → Sending that reports by webhook.
    Route::post('/{driver}/{token}', [MailWebhookController::class, 'provider'])->name('provider')->where(['driver' => 'ses|ses-v2|resend|postmark|mailgun|brevo', 'token' => '[A-Za-z0-9]{40,64}']);
});

// The incoming webhook of an automation: another system says its event happened to somebody.
// The secret is the address; one address may be called 600 times a minute.
Route::post('/hooks/automations/{token}', AutomationWebhookController::class)->name('automations.webhook')->middleware('throttle:automation-webhooks')->withoutMiddleware([ValidateCsrfToken::class]);

Route::get('/track/open/{messageSend}', [TrackingController::class, 'open'])->name('tracking.open');
Route::get('/track/click/{messageSend}', [TrackingController::class, 'click'])->name('tracking.click');

/*
|--------------------------------------------------------------------------
| Invitations (the link in the email is signed and expires)
|--------------------------------------------------------------------------
*/

Route::middleware('guest')->group(function (): void {
    Route::get('/invitations/{user}/{token}', [InvitationController::class, 'show'])->name('invitations.show')->middleware('signed');
    Route::post('/invitations/{user}/{token}', [InvitationController::class, 'accept'])->name('invitations.accept')->middleware(['signed', 'throttle:6,1']);

    // The code sent by email after the password, for whoever uses it as second factor.
    Route::get('/email-code', [EmailCodeController::class, 'show'])->name('email-code.show');
    Route::post('/email-code', [EmailCodeController::class, 'store'])->name('email-code.store');
    Route::post('/email-code/resend', [EmailCodeController::class, 'resend'])->name('email-code.resend');

    // A passkey or a security key of the same account as the second factor, after the password.
    Route::middleware('throttle:two-factor')->group(function (): void {
        Route::get('/two-factor-challenge/passkey/options', [PasskeyChallengeController::class, 'options'])->name('two-factor.passkey.options');
        Route::post('/two-factor-challenge/passkey', [PasskeyChallengeController::class, 'store'])->name('two-factor.passkey');
    });
});

/*
|--------------------------------------------------------------------------
| Single sign-on (also used by someone already signed in, to confirm it is still them)
|--------------------------------------------------------------------------
*/

Route::middleware('throttle:30,1')->group(function (): void {
    Route::get('/auth/sso/{provider}', [SsoController::class, 'redirect'])->name('sso.redirect');
    Route::get('/auth/sso/{provider}/callback', [SsoController::class, 'callback'])->name('sso.callback');
});

/*
|--------------------------------------------------------------------------
| The application
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'usable'])->group(function (): void {
    Route::get('/', DashboardController::class)->name('dashboard');

    // Audience
    Route::get('/subscribers/export', [SubscriberController::class, 'export'])->name('subscribers.export')->middleware('password.confirm');
    Route::post('/imports/{import}/start', [ImportController::class, 'start'])->name('imports.start');
    Route::post('/imports/{import}/undo', [ImportController::class, 'undo'])->name('imports.undo');
    Route::get('/imports/{import}/left-out', [ImportController::class, 'leftOut'])->name('imports.left-out');
    Route::resource('imports', ImportController::class)->only(['index', 'store', 'show', 'update', 'destroy']);
    Route::post('/subscribers/bulk', [SubscriberController::class, 'bulk'])->name('subscribers.bulk');
    Route::get('/subscribers/{subscriber}/personal-data', [SubscriberController::class, 'personalData'])->name('subscribers.personal-data');
    Route::post('/subscribers/{subscriber}/erase', [SubscriberController::class, 'erase'])->name('subscribers.erase');
    Route::put('/suppression/coming-back', [SuppressionController::class, 'policy'])->name('suppression.policy');
    Route::resource('suppression', SuppressionController::class)->only(['index', 'store', 'destroy']);
    Route::resource('fields', CustomFieldController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::post('/segments/preview', [SegmentController::class, 'preview'])->name('segments.preview');
    Route::resource('segments', SegmentController::class)->except(['show']);

    // What the search field suggests among the records, as somebody types.
    Route::get('/search', SearchController::class)->name('search')->middleware('throttle:120,1');

    Route::post('/automations/{automation}/activate', [AutomationController::class, 'activate'])->name('automations.activate');
    Route::post('/automations/{automation}/pause', [AutomationController::class, 'pause'])->name('automations.pause');
    Route::post('/automations/{automation}/rotate', [AutomationController::class, 'rotate'])->name('automations.rotate');
    Route::resource('automations', AutomationController::class)->except(['show']);
    Route::resource('subscribers', SubscriberController::class)->only(['index', 'store', 'show', 'update', 'destroy']);
    Route::resource('tags', TagController::class)->only(['index', 'store', 'update', 'destroy']);

    // Campaigns and messages
    Route::resource('campaigns', CampaignController::class)->only(['index', 'store', 'show', 'update', 'destroy']);
    Route::post('/messages/audience', [MessageController::class, 'audience'])->name('messages.audience');
    Route::post('/messages/images', [MessageController::class, 'uploadImage'])->name('messages.images');
    Route::post('/messages/blocks/preview', [MessageController::class, 'blocksPreview'])->name('messages.blocks.preview');
    Route::post('/saved-blocks', [SavedBlockController::class, 'store'])->name('saved-blocks.store');
    Route::delete('/saved-blocks/{savedBlock}', [SavedBlockController::class, 'destroy'])->name('saved-blocks.destroy');
    Route::get('/messages/{message}/preview', [MessageController::class, 'preview'])->name('messages.preview');
    Route::post('/messages/{message}/send', [MessageController::class, 'send'])->name('messages.send');
    Route::post('/messages/{message}/test', [MessageController::class, 'test'])->name('messages.test');
    Route::post('/messages/{message}/duplicate', [MessageController::class, 'duplicate'])->name('messages.duplicate');
    Route::post('/messages/plain-text', [MessageController::class, 'plainText'])->name('messages.plain-text');
    Route::post('/messages/{message}/pause', [MessageController::class, 'pause'])->name('messages.pause');
    Route::post('/messages/{message}/resume', [MessageController::class, 'resume'])->name('messages.resume');
    Route::post('/messages/{message}/cancel', [MessageController::class, 'cancel'])->name('messages.cancel');
    Route::post('/messages/{message}/ab-winner', [MessageController::class, 'pickWinner'])->name('messages.ab-winner');
    Route::resource('messages', MessageController::class);

    // Content
    Route::get('/templates/starters', [TemplateController::class, 'starters'])->name('templates.starters');
    Route::get('/templates/starters/{starter}/preview', [TemplateController::class, 'starterPreview'])->name('templates.starters.preview');
    Route::post('/templates/starters/{starter}', [TemplateController::class, 'useStarter'])->name('templates.starters.use');
    Route::post('/templates/preview', [TemplateController::class, 'preview'])->name('templates.preview');
    Route::post('/templates/design', [TemplateController::class, 'design'])->name('templates.design');
    Route::post('/templates/{template}/duplicate', [TemplateController::class, 'duplicate'])->name('templates.duplicate');
    Route::resource('templates', TemplateController::class)->except(['show']);

    // Pictures, and the look shared by blocks and starter templates
    Route::get('/media', [MediaController::class, 'index'])->name('media.index');
    Route::post('/media', [MediaController::class, 'store'])->name('media.store');
    Route::delete('/media/{name}', [MediaController::class, 'destroy'])->name('media.destroy');
    Route::get('/brand', [BrandController::class, 'edit'])->name('brand.edit');
    Route::put('/brand', [BrandController::class, 'update'])->name('brand.update');
    Route::post('/brand/preview', [BrandController::class, 'preview'])->name('brand.preview');

    // Version history of draft messages and of templates
    foreach (['message', 'template'] as $kind) {
        Route::prefix("/{$kind}s/{subject}/versions")->name("{$kind}s.versions.")->controller(ContentVersionController::class)->group(function () use ($kind): void {
            Route::get('/', 'index')->name('index')->defaults('kind', $kind);
            Route::get('/{number}/preview', 'preview')->name('preview')->defaults('kind', $kind)->whereNumber('number');
            Route::put('/{number}', 'update')->name('update')->defaults('kind', $kind)->whereNumber('number');
            Route::post('/{number}/restore', 'restore')->name('restore')->defaults('kind', $kind)->whereNumber('number');
            Route::post('/{number}/duplicate', 'duplicate')->name('duplicate')->defaults('kind', $kind)->whereNumber('number');
        });
    }

    // Developers
    Route::resource('api-tokens', ApiTokenController::class)->only(['index', 'store', 'destroy'])->parameters(['api-tokens' => 'token']);

    // Administration
    Route::post('/users/{user}/suspend', [UserController::class, 'suspend'])->name('users.suspend');
    Route::post('/users/{user}/resume', [UserController::class, 'resume'])->name('users.resume');
    Route::post('/users/{user}/invitation', [UserController::class, 'resendInvitation'])->name('users.invitation');
    Route::post('/users/{user}/second-factor/reset', [UserController::class, 'resetSecondFactor'])->name('users.second-factor.reset')->middleware('password.confirm');
    Route::resource('users', UserController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::resource('roles', RoleController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::get('/audit-log', [AuditLogController::class, 'index'])->name('audit.index');
    Route::get('/audit-log/export', [AuditLogController::class, 'export'])->name('audit.export');

    Route::get('/updates', [UpdateController::class, 'index'])->name('updates.index');
    Route::get('/updates/status', [UpdateController::class, 'status'])->name('updates.status');
    Route::post('/updates/check', [UpdateController::class, 'check'])->name('updates.check');
    Route::post('/updates/apply', [UpdateController::class, 'apply'])->name('updates.apply');
    Route::put('/updates/channel', [UpdateController::class, 'channel'])->name('updates.channel');
    Route::put('/updates/automatic', [UpdateController::class, 'automatic'])->name('updates.automatic');

    // Reports
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/download', [ReportController::class, 'download'])->name('reports.download');
    Route::get('/messages/{message}/report', [ReportController::class, 'message'])->name('messages.report');
    Route::post('/reports/shares', [ReportController::class, 'share'])->name('reports.shares.store');
    Route::delete('/reports/shares/{share}', [ReportController::class, 'revoke'])->name('reports.shares.destroy');
    Route::post('/reports/schedules', [ReportController::class, 'schedule'])->name('reports.schedules.store');
    Route::delete('/reports/schedules/{schedule}', [ReportController::class, 'unschedule'])->name('reports.schedules.destroy');

    Route::post('/senders/{sender}/verification', [SenderIdentityController::class, 'resend'])->name('senders.resend')->middleware('throttle:6,1');
    Route::resource('senders', SenderIdentityController::class)->only(['index', 'store', 'update', 'destroy']);

    Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::get('/settings/upgrade', [SettingsController::class, 'upgrade'])->name('settings.upgrade');
    Route::get('/settings/transfer', [BundleController::class, 'index'])->name('settings.transfer');
    Route::get('/settings/transfer/export', [BundleController::class, 'export'])->name('settings.transfer.export');
    Route::post('/settings/transfer', [BundleController::class, 'upload'])->name('settings.transfer.upload');
    Route::post('/settings/transfer/apply', [BundleController::class, 'apply'])->name('settings.transfer.apply');
    Route::delete('/settings/transfer', [BundleController::class, 'discard'])->name('settings.transfer.discard');
    Route::controller(SendingController::class)->prefix('/settings/sending')->name('settings.sending')->group(function (): void {
        Route::get('/', 'index')->middleware('password.confirm');
        Route::put('/', 'options')->name('.options');
        Route::put('/order', 'order')->name('.order');
        Route::post('/providers', 'store')->name('.store');
        Route::put('/providers/{provider}', 'update')->name('.update');
        Route::delete('/providers/{provider}', 'destroy')->name('.destroy');
        Route::get('/providers/{provider}/usage', 'usage')->name('.usage')->middleware(['password.confirm', 'throttle:60,1']);
        Route::post('/providers/{provider}/test', 'test')->name('.test')->middleware('throttle:10,1');
        Route::post('/providers/{provider}/mailbox', 'mailbox')->name('.mailbox')->middleware('throttle:10,1');
        Route::post('/providers/{provider}/resume', 'resume')->name('.resume');
        Route::post('/providers/{provider}/credits', 'credits')->name('.credits');
        Route::post('/providers/{provider}/webhook', 'rotate')->name('.rotate');
    });
    Route::get('/settings/sso', [SsoProviderController::class, 'index'])->name('settings.sso')->middleware('password.confirm');
    Route::put('/settings/sso/only', [SsoProviderController::class, 'only'])->name('settings.sso.only');
    Route::post('/settings/sso', [SsoProviderController::class, 'store'])->name('settings.sso.store');
    Route::post('/settings/sso/{slug}/test', [SsoProviderController::class, 'test'])->name('settings.sso.test');
    Route::put('/settings/sso/{provider}', [SsoProviderController::class, 'update'])->name('settings.sso.update');
    Route::delete('/settings/sso/{provider}', [SsoProviderController::class, 'destroy'])->name('settings.sso.destroy');

    // Account
    Route::redirect('/account', '/account/profile');
    Route::get('/account/profile', [AccountController::class, 'profile'])->name('account.profile');
    Route::put('/account/profile', [AccountController::class, 'updateProfile'])->name('account.profile.update');
    Route::get('/account/security', [AccountController::class, 'security'])->name('account.security')->middleware('password.confirm');
    Route::put('/account/password', [AccountController::class, 'updatePassword'])->name('account.password')->middleware('throttle:6,1');
    Route::post('/account/email-codes', [AccountController::class, 'sendEmailCode'])->name('account.email-codes.send')->middleware('password.confirm');
    Route::put('/account/email-codes', [AccountController::class, 'enableEmailCodes'])->name('account.email-codes.enable')->middleware('password.confirm');
    Route::delete('/account/email-codes', [AccountController::class, 'disableEmailCodes'])->name('account.email-codes.disable')->middleware('password.confirm');
    Route::delete('/account/passkeys/{passkey}', [AccountController::class, 'destroyPasskey'])->name('account.passkeys.destroy')->middleware('password.confirm');
    Route::delete('/account/sessions', [AccountController::class, 'logoutOtherSessions'])->name('account.sessions.destroy');
    Route::delete('/account/sign-ins/{identity}', [AccountController::class, 'destroyIdentity'])->name('account.identities.destroy');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read', [NotificationController::class, 'read'])->name('notifications.read');
});

Route::get('/.well-known/passkey-endpoints', fn () => response()->json([
    'enroll' => route('account.security'),
    'manage' => route('account.security'),
]))->name('well-known.passkeys');
