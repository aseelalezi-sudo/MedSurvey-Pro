<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;
use Throwable;

class SurveyRealtime
{
    public static function channel(User $user): ?string
    {
        if (! $user->isActive || ! $user->can('responses.view')) {
            return null;
        }

        if ($user->isSystemAdmin()) {
            return 'surveys.system';
        }

        if (! $user->tenantId || ! $user->tenant?->isActive) {
            return null;
        }

        $tenant = 'surveys.tenant.'.$user->tenantId;
        if (in_array($user->role, ['head_of_department', 'staff'], true)) {
            return filled($user->department) ? $tenant.'.department.'.hash('sha256', $user->department) : null;
        }

        return $tenant;
    }

    public static function sessionIdentifier(Request $request): string
    {
        return hash_hmac('sha256', 'survey-realtime:'.$request->session()->getId(), config('app.key'));
    }

    public static function disconnect(string $identifier): void
    {
        if (config('broadcasting.default') !== 'reverb') {
            return;
        }

        try {
            Broadcast::connection('reverb')->getPusher()->terminateUserConnections($identifier);
        } catch (Throwable $e) {
            Log::warning('Realtime session disconnect failed', ['exception_type' => $e::class]);
        }
    }
}
