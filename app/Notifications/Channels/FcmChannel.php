<?php

namespace App\Notifications\Channels;

use App\Models\Device;
use App\Models\User;
use App\Services\Push\Pushable;
use App\Services\Push\PushResult;
use App\Services\Push\PushSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use RuntimeException;
use Throwable;

/**
 * Sends a notification's push to each of the user's devices. A token FCM
 * reports as gone deletes its device; a retryable failure of a queued
 * notification throws once every device was tried, so the job is retried;
 * anything else, a sender that throws included, is reported and never thrown.
 */
class FcmChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        if (! $notifiable instanceof User || ! $notification instanceof Pushable) {
            return;
        }

        $devices = Device::query()->where('user_id', $notifiable->id)->orderBy('id')->get();

        if ($devices->isEmpty()) {
            return;
        }

        // Resolved per send: the channel manager keeps channel instances for the app's lifetime.
        $sender = app(PushSender::class);
        $message = $notification->toPush($notifiable);
        $retry = null;

        foreach ($devices as $device) {
            try {
                $result = $sender->send($device, $message);
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            match ($result->status) {
                PushResult::TOKEN_GONE => $device->delete(),
                PushResult::RETRY => $retry ??= $result->reason,
                PushResult::FAILED => report(new RuntimeException("Push to device {$device->id} failed: {$result->reason}")),
                default => null,
            };
        }

        if ($retry === null) {
            return;
        }

        $failure = new RuntimeException("Push failed: {$retry}");

        // Only a queued notification can be retried; a synchronous one must not fail its request.
        if ($notification instanceof ShouldQueue) {
            throw $failure;
        }

        report($failure);
    }
}
