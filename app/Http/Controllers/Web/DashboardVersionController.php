<?php

namespace App\Http\Controllers\Web;

use App\Models\User;
use App\Support\DashboardUpdates;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

final class DashboardVersionController
{
    public function __invoke(Request $request, SessionManager $sessions, string $page): Response
    {
        abort_unless(config('medsurvey.dashboard_polling.enabled') && isset(DashboardUpdates::ABILITIES[$page]), 404);

        // A background version check must never renew a login or an expired session.
        $session = $sessions->driver();
        $id = $request->cookies->get($session->getName());
        abort_unless(is_string($id) && preg_match('/\A[a-zA-Z0-9]{40}\z/', $id), 401);
        $session->flush();
        $session->setId($id);
        $session->start();
        $guard = Auth::guard('web');
        $userId = $session->get($guard->getName());
        abort_unless(is_string($userId), 401);
        $user = User::query()->useWritePdo()->with('tenant')->find($userId);
        abort_unless($user && DashboardUpdates::allowed($user), 403);

        $password = $session->get('password_hash_web');
        abort_unless(is_string($password) && hash_equals($guard->hashPasswordForCookie($user->getAuthPassword()), $password), 401);
        Gate::forUser($user)->authorize(DashboardUpdates::ABILITIES[$page]);

        $scope = DashboardUpdates::scope($user, $id);
        $response = response()->noContent(headers: ['Cache-Control' => 'private, no-store', 'X-Dashboard-Scope' => $scope]);
        $response->setEtag(DashboardUpdates::etag($scope, $page, DashboardUpdates::version($user)));
        $response->isNotModified($request);

        return $response;
    }
}
