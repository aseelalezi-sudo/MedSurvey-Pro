<?php

namespace App\Support;

use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Protocols\Pusher\EventHandler;
use Laravel\Reverb\Protocols\Pusher\Exceptions\ConnectionUnauthorized;

class PrivateReverbSubscriptions extends EventHandler
{
    public function subscribe(Connection $connection, string $channel, ?string $auth = null, ?string $data = null): void
    {
        // Reverb terminates sockets by signed channel data. All subscriptions on
        // this application must carry that identifier, including during logout.
        $session = json_decode($data ?? '', true)['user_id'] ?? null;
        if (! str_starts_with($channel, 'private-') || ! $auth
            || ! is_string($session) || ! preg_match('/\A[a-f0-9]{64}\z/', $session)) {
            throw new ConnectionUnauthorized;
        }

        parent::subscribe($connection, $channel, $auth, $data);
    }
}
