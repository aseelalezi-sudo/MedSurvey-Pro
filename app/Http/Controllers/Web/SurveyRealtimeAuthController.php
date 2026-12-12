<?php

namespace App\Http\Controllers\Web;

use App\Support\SurveyRealtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;

class SurveyRealtimeAuthController
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user() && config('broadcasting.default') === 'reverb' && ! config('medsurvey.dashboard_polling.enabled'), 403);

        $input = $request->validate([
            'channel_name' => ['required', 'string', 'max:164'],
            'socket_id' => ['required', 'string', 'max:64', 'regex:/\A[0-9]+\.[0-9]+\z/'],
        ]);
        abort_unless(str_starts_with($input['channel_name'], 'private-'), 403);
        // The broadcaster runs the same permissions used to choose the page's channel.
        Broadcast::auth($request);

        // Reverb associates this signed, non-bearer identifier with the private subscription.
        $signed = Broadcast::connection('reverb')->getPusher()->authorizeChannel(
            $input['channel_name'],
            $input['socket_id'],
            json_encode(SurveyRealtime::grant($request), JSON_THROW_ON_ERROR),
        );

        return JsonResponse::fromJsonString($signed, headers: ['Cache-Control' => 'no-store']);
    }
}
