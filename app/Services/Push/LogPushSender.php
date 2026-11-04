<?php

namespace App\Services\Push;

use App\Models\Device;
use Illuminate\Support\Facades\Log;

/**
 * Writes a line per push to the application log, for local development only.
 */
class LogPushSender implements PushSender
{
    public function send(Device $device, PushMessage $message): PushResult
    {
        Log::info('Push to device …'.substr($device->fcm_token, -6), ['title' => $message->title, 'kind' => $message->data['kind'] ?? null]);

        return PushResult::sent();
    }
}
