<?php

namespace App\Services\Push;

use App\Models\Device;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * FCM HTTP v1 messages:send, with no package (decision 0006, Q17).
 */
class FcmPushSender implements PushSender
{
    public function __construct(
        private readonly string $projectId,
        private readonly FcmAccessToken $accessToken,
    ) {}

    public function send(Device $device, PushMessage $message): PushResult
    {
        try {
            $response = Http::withToken($this->accessToken->get())
                ->connectTimeout(5)
                ->timeout(10)
                ->acceptJson()
                ->post("https://fcm.googleapis.com/v1/projects/{$this->projectId}/messages:send", ['message' => $this->payload($device, $message)]);
        } catch (ConnectionException|RequestException $e) {
            return PushResult::retry($e::class);
        }

        if ($response->successful()) {
            return PushResult::sent();
        }

        if ($response->status() === 401) {
            $this->accessToken->forget();

            return PushResult::retry('FCM 401');
        }

        if ($response->status() === 429 || $response->serverError()) {
            return PushResult::retry("FCM {$response->status()}");
        }

        if ($this->tokenIsGone($response)) {
            return PushResult::tokenGone();
        }

        return PushResult::failed("FCM {$response->status()} ".(string) $response->json('error.status').': '.(string) $response->json('error.message'));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Device $device, PushMessage $message): array
    {
        $android = ['priority' => 'high'];

        if ($message->collapseKey !== null) {
            $android['collapse_key'] = $message->collapseKey;
            $android['notification'] = ['tag' => $message->collapseKey];
        }

        return [
            'token' => $device->fcm_token,
            'notification' => ['title' => $message->title, 'body' => $message->body],
            'data' => array_map(fn (string|int|bool|null $value): string => match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                default => (string) $value,
            }, $message->data),
            'android' => $android,
        ];
    }

    private function tokenIsGone(Response $response): bool
    {
        foreach ((array) $response->json('error.details', []) as $detail) {
            if (! is_array($detail)) {
                continue;
            }

            if (($detail['errorCode'] ?? null) === 'UNREGISTERED') {
                return true;
            }

            foreach ((array) ($detail['fieldViolations'] ?? []) as $violation) {
                if (is_array($violation) && ($violation['field'] ?? null) === 'message.token') {
                    return true;
                }
            }
        }

        return false;
    }
}
