<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SurveyRealtime
{
    private const GRANT_SECONDS = 30;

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

    public static function grant(Request $request): array
    {
        return [
            'user_id' => self::sessionIdentifier($request),
            'expires_at' => now()->getTimestamp() + self::GRANT_SECONDS,
        ];
    }

    public static function maySubscribe(string $identifier, int $expiresAt): bool
    {
        try {
            return $expiresAt > now()->getTimestamp() && ! Cache::has('realtime:revoked:'.$identifier);
        } catch (Throwable) {
            return false;
        }
    }

    public static function disconnect(string $identifier): void
    {
        if (config('broadcasting.default') !== 'reverb') {
            return;
        }

        try {
            Cache::put('realtime:revoked:'.$identifier, true, self::GRANT_SECONDS);
        } catch (Throwable $e) {
            Log::warning('Realtime grant revocation could not be recorded', ['exception_type' => $e::class]);
        }

        try {
            Broadcast::connection('reverb')->getPusher()->terminateUserConnections($identifier);
        } catch (Throwable $e) {
            Log::warning('Realtime session disconnect failed', ['exception_type' => $e::class]);
        }
    }
}
