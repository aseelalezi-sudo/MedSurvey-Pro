<?php

namespace App\Http\Middleware;

use App\Support\DashboardUpdates;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class PrepareDashboardUpdates
{
    public function __construct(private readonly AuthenticateSession $authenticateSession) {}

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        if ($request->session()->get($guard->getName()) === $request->user()->getAuthIdentifier() || $guard->viaRemember()) {
            return $this->authenticateSession->handle($request, fn (Request $request) => $this->prepare($request, $next));
        }

        return $this->prepare($request, $next);
    }

    private function prepare(Request $request, Closure $next): Response
    {
        $page = str($request->route()->getName())->after('dashboard.')->toString();
        $user = $request->user();
        if (isset(DashboardUpdates::ABILITIES[$page]) || in_array($page, ['responses.filter', 'responses.json', 'tickets.filter', 'tickets.update', 'tickets.destroy'], true)) {
            abort_if($user->role === 'head_of_department' && $user->restrictedDepartment() === null, 403);
        }
        if (config('medsurvey.dashboard_polling.enabled') && isset(DashboardUpdates::ABILITIES[$page]) && DashboardUpdates::allowed($user)) {
            try {
                $revision = DashboardUpdates::version($user);
                $request->attributes->set('dashboard_data_revision', $revision);
                if (! $request->expectsJson() && ! $request->query('export')) {
                    $scope = DashboardUpdates::scope($user, $request->session()->getId());
                    $request->attributes->set('dashboard_updates', [
                        'url' => route('dashboard.version', ['page' => $page], absolute: false),
                        'scope' => $scope,
                        'etag' => '"'.DashboardUpdates::etag($scope, $page, $revision).'"',
                    ]);
                }
            } catch (Throwable $e) {
                Log::warning('Dashboard version unavailable', ['type' => $e::class]);
            }
        }

        return $next($request);
    }
}
