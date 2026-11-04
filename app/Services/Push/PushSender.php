<?php

namespace App\Services\Push;

use App\Models\Device;

interface PushSender
{
    public function send(Device $device, PushMessage $message): PushResult;
}
