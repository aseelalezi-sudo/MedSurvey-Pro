<?php

namespace App\Support;

use App\Models\Settings;
use App\Models\Survey;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Model;

final class DashboardDataObserver
{
    public function saved(Model $model): void
    {
        $this->invalidate($model);
    }

    public function deleted(Model $model): void
    {
        $this->invalidate($model);
    }

    public function restored(Model $model): void
    {
        $this->invalidate($model);
    }

    private function invalidate(Model $model): void
    {
        $shared = $model instanceof Survey || $model instanceof Settings;
        $globalFallback = $model instanceof Settings;
        $tenant = $model->tenantId;
        if ($model instanceof Ticket && $tenant === null) {
            $tenant = $model->response()->value('tenantId');
        }
        $department = $shared ? null : $model->department;
        $previousTenant = $model->getRawOriginal('tenantId');
        $previousDepartment = $shared ? null : $model->getRawOriginal('department');
        $moved = $model->wasChanged('tenantId') || (! $shared && $model->wasChanged('department'));
        $model->getConnection()->afterCommit(static function () use ($tenant, $department, $previousTenant, $previousDepartment, $shared, $globalFallback, $moved): void {
            DashboardUpdates::changed($tenant, $department, $shared, $globalFallback);
            if ($moved && [$tenant, $department] !== [$previousTenant, $previousDepartment]) {
                DashboardUpdates::changed($previousTenant, $previousDepartment, $shared, $globalFallback);
            }
        });
    }
}
