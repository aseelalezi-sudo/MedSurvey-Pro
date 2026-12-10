<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class DashboardUpdates
{
    public const ABILITIES = [
        'index' => 'dashboard.view',
        'reports' => 'reports.view',
        'predictive' => 'predictive.view',
        'hall-of-fame' => 'hall-of-fame.view',
        'responses' => 'responses.view',
        'surveys' => 'surveys.view',
        'tickets' => 'tickets.view',
    ];

    public static function allowed(User $user): bool
    {
        return $user->isActive && ($user->isSystemAdmin() || ($user->tenantId && $user->tenant?->isActive))
            && ($user->role !== 'head_of_department' || $user->restrictedDepartment() !== null);
    }

    public static function scope(User $user, string $sessionId): string
    {
        $permissions = $user->isSystemAdmin() ? [] : $user->getAllPermissions()->pluck('name')->sort()->values()->all();

        return self::digest([$sessionId, $user->id, $user->tenantId, $user->role, $user->restrictedDepartment(), $user->name, $user->avatar, $permissions]);
    }

    public static function version(User $user): string
    {
        $keys = ['dashboard_updates:shared'];
        if ($user->isSystemAdmin()) {
            $keys[] = 'dashboard_updates:system';
        } else {
            $keys[] = self::tenantKey($user->tenantId).':shared';
            $keys[] = self::dataKey($user->tenantId, $user->restrictedDepartment());
        }

        $versions = Cache::many($keys);
        foreach ($keys as $key) {
            if (! is_string($versions[$key] ?? null)) {
                Cache::add($key, (string) Str::uuid(), now()->addDays(30));
                $versions[$key] = Cache::get($key);
                abort_unless(is_string($versions[$key]), 503);
            }
        }

        return self::digest([$versions, now()->toDateString()]);
    }

    public static function etag(string $scope, string $page, string $revision): string
    {
        return self::digest([$scope, $page, $revision]);
    }

    public static function changed(?string $tenant, ?string $department = null, bool $shared = false, bool $globalFallback = false): void
    {
        $keys = ['dashboard_updates:system'];
        if ($shared && $tenant !== null) {
            $keys[] = self::tenantKey($tenant).':shared';
        } elseif ($shared && $globalFallback) {
            $keys[] = 'dashboard_updates:shared';
        } elseif ($tenant !== null) {
            $keys[] = self::dataKey($tenant, null);
            if (filled($department)) {
                $keys[] = self::dataKey($tenant, $department);
            }
        }

        try {
            if (! Cache::putMany(array_fill_keys($keys, (string) Str::uuid()), now()->addDays(30))) {
                Log::warning('Dashboard version could not be advanced');
            }
        } catch (Throwable $e) {
            Log::warning('Dashboard version could not be advanced', ['type' => $e::class]);
        }
    }

    private static function tenantKey(string $tenant): string
    {
        return 'dashboard_updates:tenant:'.$tenant;
    }

    private static function dataKey(string $tenant, ?string $department): string
    {
        return self::tenantKey($tenant).($department === null ? ':all' : ':department:'.hash('sha256', $department));
    }

    private static function digest(array $state): string
    {
        return hash_hmac('sha256', json_encode($state, JSON_THROW_ON_ERROR), config('app.key'));
    }
}
