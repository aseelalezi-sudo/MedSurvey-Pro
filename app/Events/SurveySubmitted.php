<?php

namespace App\Events;

use App\Models\SurveyResponse;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Str;

class SurveySubmitted implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const QUEUE = 'medsurvey-live';

    public string $connection = 'database';

    private readonly string $notification;

    /** @var list<string> */
    private readonly array $channels;

    public function __construct(SurveyResponse $response)
    {
        $this->notification = (string) Str::uuid();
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
        $connection = config('broadcasting.default');

        return in_array(config("broadcasting.connections.{$connection}.driver"), ['reverb', 'log'], true);
    }

    public function broadcastQueue(): string
    {
        return self::QUEUE;
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return array_map(fn (string $channel) => new PrivateChannel($channel), $this->channels);
    }

    public function broadcastWith(): array
    {
        return ['notification' => $this->notification];
    }
}
