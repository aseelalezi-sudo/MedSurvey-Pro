<?php

namespace App\Http\Controllers\Web;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\AuditRequestContext;
use App\Support\SurveyRealtime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthSessionController
{
    public function create(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('dashboard.index');
        }

        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $remember = $request->boolean('remember');

        $attempted = Auth::attempt([...$credentials, 'isActive' => true], $remember);

        // A deactivated tenant cannot sign in, even with valid credentials.
        if ($attempted && Auth::user()?->tenantId && Auth::user()->tenant && ! Auth::user()->tenant->isActive) {
            Auth::logout();
            $attempted = false;
        }

        if (! $attempted) {
            $attemptedUser = User::query()
                ->where('username', $credentials['username'])
                ->first(['id', 'tenantId']);

            // Record failed login attempt for security auditing
            AuditLog::query()->create([
                'userId' => $attemptedUser?->id,
                'tenantId' => $attemptedUser?->tenantId,
                'action' => 'login_failed',
                'details' => json_encode([
                    'messageKey' => 'audit.details.login_failed',
                    'params' => [
                        'username' => $credentials['username'],
                    ],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'ipAddress' => AuditRequestContext::ipAddress($request),
                'userAgent' => AuditRequestContext::userAgent($request),
                'deviceName' => AuditRequestContext::deviceName($request),
            ]);

            throw ValidationException::withMessages([
                'username' => __('بيانات الدخول غير صحيحة أو أن الحساب غير نشط.'),
            ]);
        }

        $request->session()->regenerate();

        /** @var User $user */
        $user = Auth::user();
        $user->forceFill(['lastLogin' => now()])->save();

        // Record successful login for security auditing
        AuditLog::query()->create([
            'userId' => $user->id,
            'tenantId' => $user->tenantId,
            'action' => 'login',
            'details' => json_encode([
                'messageKey' => 'audit.details.login',
                'params' => [
                    'username' => $user->username,
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ipAddress' => AuditRequestContext::ipAddress($request),
            'userAgent' => AuditRequestContext::userAgent($request),
            'deviceName' => AuditRequestContext::deviceName($request),
        ]);

        return redirect()->intended(route('dashboard.index'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = Auth::user();
        if ($user) {
            // Record successful logout for security auditing
            AuditLog::query()->create([
                'userId' => $user->id,
                'tenantId' => $user->tenantId,
                'action' => 'logout',
                'details' => json_encode([
                    'messageKey' => 'audit.details.logout',
                    'params' => [],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'ipAddress' => AuditRequestContext::ipAddress($request),
                'userAgent' => AuditRequestContext::userAgent($request),
                'deviceName' => AuditRequestContext::deviceName($request),
            ]);
        }

        $realtimeSession = SurveyRealtime::sessionIdentifier($request);
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        SurveyRealtime::disconnect($realtimeSession);

        return redirect()->route('login');
    }
}
