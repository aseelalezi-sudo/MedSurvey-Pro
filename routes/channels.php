<?php

use App\Models\User;
use App\Support\SurveyRealtime;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', fn (User $user, string $id) => $user->id === $id);

Broadcast::channel('surveys.system', fn (User $user) => SurveyRealtime::channel($user) === 'surveys.system');

Broadcast::channel('surveys.tenant.{tenantId}', fn (User $user, string $tenantId) => SurveyRealtime::channel($user) === 'surveys.tenant.'.$tenantId);

Broadcast::channel('surveys.tenant.{tenantId}.department.{department}', fn (User $user, string $tenantId, string $department) => SurveyRealtime::channel($user) === 'surveys.tenant.'.$tenantId.'.department.'.$department);
