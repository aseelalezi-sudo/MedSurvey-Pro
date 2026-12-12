<?php

use App\Http\Controllers\Web\AccountController;
use App\Http\Controllers\Web\AnalyticsController;
use App\Http\Controllers\Web\AuthSessionController;
use App\Http\Controllers\Web\BackupController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\DashboardVersionController;
use App\Http\Controllers\Web\HomeController;
use App\Http\Controllers\Web\OperationsController;
use App\Http\Controllers\Web\PublicSurveyController;
use App\Http\Controllers\Web\ResponseController;
use App\Http\Controllers\Web\SettingsController;
use App\Http\Controllers\Web\SurveyController;
use App\Http\Controllers\Web\SurveyRealtimeAuthController;
use App\Http\Controllers\Web\TenantController;
use App\Http\Controllers\Web\TicketController;
use App\Http\Controllers\Web\UserManagementController;
use App\Http\Middleware\EnsureTenantIsActive;
use App\Http\Middleware\PrepareDashboardUpdates;
use App\Http\Middleware\RequireSystemAdmin;
use App\Http\Middleware\SetLocale;
use App\Support\DashboardUpdates;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', HomeController::class)->name('home');

// Web manifest endpoints (fallback if Nginx forwards request)
Route::get('/manifest.webmanifest', function () {
    $path = public_path('manifest.webmanifest');
    if (! file_exists($path)) {
        $path = public_path('build/manifest.webmanifest');
    }
    if (file_exists($path)) {
        return response()->file($path, [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
    abort(404);
});
Route::get('/build/manifest.webmanifest', function () {
    $path = public_path('build/manifest.webmanifest');
    if (! file_exists($path)) {
        $path = public_path('manifest.webmanifest');
    }
    if (file_exists($path)) {
        return response()->file($path, [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
    abort(404);
});

// Legacy location redirect (RFC 9116 primary path is /.well-known/security.txt)
Route::redirect('/security.txt', '/.well-known/security.txt', 301);

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthSessionController::class, 'store'])->middleware('throttle:login')->name('login.store');
});

Route::post('/logout', [AuthSessionController::class, 'destroy'])
    ->middleware('auth')
    ->block(10, 5)
    ->name('logout');

Route::post('/broadcasting/auth', SurveyRealtimeAuthController::class)
    ->middleware('throttle:60,1')
    ->block(10, 5);

Route::get('/survey-selection', [PublicSurveyController::class, 'selection'])->name('survey.selection');
Route::get('/survey/info', [PublicSurveyController::class, 'info'])->name('survey.info');
Route::get('/survey/take', [PublicSurveyController::class, 'take'])->name('survey.take');
Route::get('/survey/thanks', [PublicSurveyController::class, 'thanks'])->name('survey.thanks');
Route::post('/survey/responses', [PublicSurveyController::class, 'store'])->middleware('throttle:10,1')->name('survey.responses');

Route::get('/dashboard/_version/{page}', DashboardVersionController::class)
    ->whereIn('page', array_keys(DashboardUpdates::ABILITIES))
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, SetLocale::class, EnsureTenantIsActive::class, ValidateCsrfToken::class])
    ->name('dashboard.version');

Route::middleware(['auth', 'audit.mutations', PrepareDashboardUpdates::class])->prefix('dashboard')->name('dashboard.')->group(function (): void {
    Route::get('/', [DashboardController::class, 'index'])->name('index')->middleware('can:'.DashboardUpdates::ABILITIES['index']);
    Route::post('/change-password', [AccountController::class, 'changePassword'])->name('change-password');
    Route::get('/responses', [ResponseController::class, 'responses'])->name('responses')->middleware('can:'.DashboardUpdates::ABILITIES['responses']);
    Route::get('/responses/filter', [ResponseController::class, 'filterResponses'])->name('responses.filter')->middleware('can:responses.view');
    Route::get('/responses/{id}/json', [ResponseController::class, 'showResponseJson'])->name('responses.json')->middleware('can:responses.view');

    Route::get('/kiosk/enter', [DashboardController::class, 'enterKioskMode'])->name('kiosk.enter');
    Route::get('/kiosk/exit', [DashboardController::class, 'exitKioskMode'])->name('kiosk.exit');

    Route::group([], function (): void {
        Route::get('/reports', [AnalyticsController::class, 'reports'])->name('reports')->middleware('can:'.DashboardUpdates::ABILITIES['reports']);
        Route::get('/predictive', [AnalyticsController::class, 'predictive'])->name('predictive')->middleware('can:'.DashboardUpdates::ABILITIES['predictive']);
        Route::post('/predictive/toggle', [AnalyticsController::class, 'togglePredictivePlan'])->name('predictive.toggle')->middleware('can:predictive.manage');
        Route::post('/audit/events', [OperationsController::class, 'recordEvent'])->name('audit.events')->middleware('can:operations.audit-logs.view');
        Route::get('/tickets', [TicketController::class, 'tickets'])->name('tickets')->middleware('can:'.DashboardUpdates::ABILITIES['tickets']);
        Route::get('/tickets/filter', [TicketController::class, 'filterTickets'])->name('tickets.filter')->middleware('can:tickets.view');
        Route::patch('/tickets/{id}', [TicketController::class, 'updateTicket'])->name('tickets.update')->middleware('can:tickets.update');
        Route::delete('/tickets/{id}', [TicketController::class, 'destroyTicket'])->name('tickets.destroy')->middleware('can:tickets.delete');
        Route::get('/hall-of-fame', [AnalyticsController::class, 'hallOfFame'])->name('hall-of-fame')->middleware('can:'.DashboardUpdates::ABILITIES['hall-of-fame']);
    });

    Route::group([], function (): void {
        Route::get('/surveys', [SurveyController::class, 'surveys'])->name('surveys')->middleware('can:'.DashboardUpdates::ABILITIES['surveys']);
        Route::post('/surveys', [SurveyController::class, 'storeSurvey'])->name('surveys.store')->middleware('can:surveys.create');
        Route::post('/surveys/{id}/duplicate', [SurveyController::class, 'duplicateSurvey'])->name('surveys.duplicate')->middleware('can:surveys.duplicate');
        Route::put('/surveys/{id}', [SurveyController::class, 'updateSurvey'])->name('surveys.update')->middleware('can:surveys.update');
        Route::delete('/surveys/{id}', [SurveyController::class, 'destroySurvey'])->name('surveys.destroy')->middleware('can:surveys.delete');
        Route::patch('/surveys/{id}/toggle', [SurveyController::class, 'toggleSurvey'])->name('surveys.toggle')->middleware('can:surveys.toggle-status');

        Route::get('/users', [UserManagementController::class, 'users'])->name('users')->middleware('can:users.view');
        Route::post('/users', [UserManagementController::class, 'storeUser'])->name('users.store')->middleware('can:users.create');
        Route::put('/users/{id}', [UserManagementController::class, 'updateUser'])->name('users.update')->middleware('can:users.update');
        Route::patch('/users/{id}/toggle', [UserManagementController::class, 'toggleUser'])->name('users.toggle')->middleware('can:users.update');
        Route::delete('/users/{id}', [UserManagementController::class, 'destroyUser'])->name('users.destroy')->middleware('can:users.delete');

        Route::get('/tenants', [TenantController::class, 'index'])->name('tenants')->middleware('can:tenants.manage');
        Route::post('/tenants', [TenantController::class, 'store'])->name('tenants.store')->middleware('can:tenants.manage');
        Route::put('/tenants/{id}', [TenantController::class, 'update'])->name('tenants.update')->middleware('can:tenants.manage');
        Route::patch('/tenants/{id}/toggle', [TenantController::class, 'toggle'])->name('tenants.toggle')->middleware('can:tenants.manage');
        Route::delete('/tenants/{id}', [TenantController::class, 'destroy'])->name('tenants.destroy')->middleware('can:tenants.manage');
        Route::post('/tenants/{id}/admins', [TenantController::class, 'storeAdmin'])->name('tenants.admins.store')->middleware('can:tenants.manage');

        Route::get('/settings', [SettingsController::class, 'settings'])->name('settings')->middleware('can:settings.view');
        Route::put('/settings', [SettingsController::class, 'updateSettings'])->name('settings.update')->middleware('can:settings.update');
        Route::post('/settings/usage-check', [SettingsController::class, 'usageCheck'])->name('settings.usage-check')->middleware('can:settings.view');

        Route::get('/audit', [OperationsController::class, 'audit'])->name('audit')->middleware('can:operations.audit-logs.view');
        Route::get('/monitoring', [OperationsController::class, 'monitoring'])->name('monitoring')->middleware('can:operations.monitoring.view');
        Route::get('/error-logs', [OperationsController::class, 'errorLogs'])->name('error-logs')->middleware('can:operations.error-logs.view');
        Route::post('/error-logs/clear', [OperationsController::class, 'clearErrorLogs'])->name('error-logs.clear')->middleware('can:operations.error-logs.delete');
        Route::post('/error-logs/{id}/update', [OperationsController::class, 'updateErrorLog'])->name('error-logs.update')->middleware('can:operations.error-logs.delete');
        Route::post('/error-logs/{id}/delete', [OperationsController::class, 'deleteErrorLog'])->name('error-logs.delete')->middleware('can:operations.error-logs.delete');

    });

    Route::middleware(RequireSystemAdmin::class)->group(function (): void {
        Route::get('/backups', [BackupController::class, 'backups'])->name('backups')->middleware('can:operations.backups.view');
        Route::post('/backups', [BackupController::class, 'createBackup'])->name('backups.create')->middleware('can:operations.backups.create');
        Route::post('/backups/{filename}/verify', [BackupController::class, 'verifyBackup'])->name('backups.verify')->middleware('can:operations.backups.view');
        Route::get('/backups/{filename}/download', [BackupController::class, 'downloadBackup'])->name('backups.download')->middleware('can:operations.backups.download');
        Route::delete('/backups/{filename}', [BackupController::class, 'destroyBackup'])->name('backups.destroy')->middleware('can:operations.backups.delete');
    });
});

Route::post('/set-locale/{locale}', function (string $locale) {
    if (in_array($locale, ['ar', 'en'])) {
        session()->put('locale', $locale);
    }

    return redirect()->back();
})->name('set-locale');

// Unknown paths fall back to the home page, but asset-like paths (a file
// extension such as .js, .css or .webmanifest) must answer with a real 404.
// Redirecting them to the HTML app makes browsers try to parse HTML as the
// requested resource, which surfaces as "Manifest: ... Syntax error" or
// "Unexpected token '<'".
Route::fallback(function (Request $request) {
    // API clients must receive JSON, not an HTML redirect to the web app. A
    // 302 makes the phone treat a removed endpoint as success and then fail
    // while parsing HTML as JSON.
    if ($request->is('api/*') || $request->expectsJson()) {
        return response()->json(['message' => 'المسار المطلوب غير موجود.'], 404);
    }

    $path = trim($request->path(), '/');

    if ($path !== '' && preg_match('/\.[a-z0-9]{2,8}$/i', $path) === 1) {
        abort(404);
    }

    return redirect()->route('home');
});
