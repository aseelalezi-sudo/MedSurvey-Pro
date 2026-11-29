<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('e2e') || ! str_ends_with(DB::connection()->getDatabaseName(), '_e2e')) {
    throw new RuntimeException('Realtime metrics require an isolated E2E database.');
}

echo json_encode(DB::table('jobs')->where('queue', 'medsurvey-live')
    ->selectRaw('COUNT(*) AS depth, COALESCE(GREATEST(0, UNIX_TIMESTAMP()-MIN(created_at)),0) AS oldest')
    ->first(), JSON_THROW_ON_ERROR);
