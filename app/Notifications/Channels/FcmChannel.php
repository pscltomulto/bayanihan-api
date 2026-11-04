<?php

namespace App\Notifications\Channels;

use App\Models\Device;
use App\Models\User;
use App\Services\Push\Pushable;
use App\Services\Push\PushResult;
use App\Services\Push\PushSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Sends a notification's push to each of the user's devices. A token FCM
 * reports as gone deletes its device; a retryable failure of a queued
 * notification throws once every device was tried, so the job is retried for
 * the devices that failed only; anything else, a sender that throws included,
 * is reported and never thrown.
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
        // A retried job unserializes the notification as first queued, so the devices already done are kept in the cache.
        $doneKey = "push:done:{$notification->id}:{$notifiable->id}";
        /** @var list<int> $done */
        $done = Cache::get($doneKey, []);

        foreach ($devices as $device) {
            if (in_array($device->id, $done, true)) {
                continue;
            }

            try {
                $result = $sender->send($device, $message);
            } catch (Throwable $e) {
                report($e);
                $done[] = $device->id;

                continue;
            }

            match ($result->status) {
                PushResult::TOKEN_GONE => $device->delete(),
                PushResult::RETRY => $retry ??= $result->reason,
                PushResult::FAILED => report(new RuntimeException("Push to device {$device->id} failed: {$result->reason}")),
                default => null,
            };

            if ($result->status !== PushResult::RETRY) {
                $done[] = $device->id;
            }
        }

        if ($retry === null) {
            Cache::forget($doneKey);

            return;
        }

        $failure = new RuntimeException("Push failed: {$retry}");

        // Only a queued notification can be retried; a synchronous one must not fail its request.
        if ($notification instanceof ShouldQueue) {
            Cache::put($doneKey, $done, now()->addDay());

            throw $failure;
        }

        report($failure);
    }
}
