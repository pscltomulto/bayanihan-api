<?php

namespace App\Services\Push;

use App\Models\Device;

/**
 * Keeps every push in memory, for tests.
 */
class FakePushSender implements PushSender
{
    /** @var list<array{token: string, user_id: int, message: PushMessage}> */
    private array $sent = [];

    public function send(Device $device, PushMessage $message): PushResult
    {
        $this->sent[] = ['token' => $device->fcm_token, 'user_id' => $device->user_id, 'message' => $message];

        return PushResult::sent();
    }

    /**
     * @return list<array{token: string, user_id: int, message: PushMessage}>
     */
    public function sent(): array
    {
        return $this->sent;
    }
}
