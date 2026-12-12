<?php

namespace App\Events;

use App\Models\SurveyResponse;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SurveySubmitted implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const QUEUE = 'medsurvey-live';

    private const BACKLOG_LIMIT = 300;

    private const MAX_AGE_SECONDS = 120;

    public string $connection = 'database';

    private readonly string $notification;

    private readonly int $expiresAt;

    /** @var list<string> */
    private readonly array $channels;

    public function __construct(SurveyResponse $response)
    {
        $this->notification = (string) Str::uuid();
        $this->expiresAt = now()->getTimestamp() + self::MAX_AGE_SECONDS;
        $channels = ['surveys.system'];
        if ($response->tenantId !== null) {
            $tenant = 'surveys.tenant.'.$response->tenantId;
            $channels[] = $tenant;
            $channels[] = $tenant.'.department.'.hash('sha256', (string) $response->department);
        }
        $this->channels = $channels;
    }

    public function broadcastWhen(): bool
    {
        if (config('medsurvey.dashboard_polling.enabled')) {
            return false;
        }

        $connection = config('broadcasting.default');

        $driver = config("broadcasting.connections.{$connection}.driver");
        if ($driver !== 'reverb') {
            return $driver === 'log';
        }

        $queue = config('queue.connections.database');

        return DB::connection($queue['connection'])->table($queue['table'])->useWritePdo()
            ->where('queue', self::QUEUE)->orderBy('id')->offset(self::BACKLOG_LIMIT - 1)
            ->first(['id']) === null;
    }

    public function broadcastQueue(): string
    {
        return self::QUEUE;
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        if (now()->getTimestamp() >= ($this->expiresAt ?? 0)) {
            return [];
        }

        return array_map(fn (string $channel) => new PrivateChannel($channel), $this->channels);
    }

    public function broadcastWith(): array
    {
        return ['notification' => $this->notification];
    }
}
