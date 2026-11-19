<?php

namespace App\Console\Commands;

use App\Services\PaymentWebhookService;
use App\Support\Settings;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * payment_webhooks retention (decision 0010, Q5): deletes closed
 * invalid-signature rows after retention.invalid_webhook_days and replaces the
 * payload of applied verified events with {"pruned": true} after
 * retention.webhook_payload_days. Unprocessed and errored rows are never
 * touched: the sweeper and the unknown_ref reopen still need them. Runs on the
 * maintenance connection only, since the app account cannot delete these rows.
 */
class PruneWebhooksCommand extends Command
{
    public const BATCH = 1000;

    protected $signature = 'webhooks:prune';

    protected $description = 'Delete old invalid webhooks and clear old applied webhook payloads';

    public function handle(): int
    {
        $name = (string) config('bayanihan.ops.maintenance_connection');

        if ((string) config("database.connections.{$name}.username") === '') {
            Log::info('webhooks.prune_skipped', ['reason' => 'no maintenance user configured']);

            return self::SUCCESS;
        }

        $invalidDays = Settings::get('retention.invalid_webhook_days');
        $payloadDays = Settings::get('retention.webhook_payload_days');

        foreach (['retention.invalid_webhook_days' => $invalidDays, 'retention.webhook_payload_days' => $payloadDays] as $key => $days) {
            if (! is_int($days) || $days < 1) {
                $this->error("{$key} must be a positive number of days.");

                return self::FAILURE;
            }
        }

        $connection = DB::connection($name);
        $stub = (string) json_encode(PaymentWebhookService::PRUNED_PAYLOAD);
        $closedInvalid = fn (): Builder => $connection->table('payment_webhooks')
            ->where('signature_valid', false)
            ->where('event_id', 'like', PaymentWebhookService::INVALID_PREFIX.'%')
            ->whereNotNull('processed_at')
            ->where('created_at', '<=', now()->subDays($invalidDays));
        $appliedVerified = fn (): Builder => $connection->table('payment_webhooks')
            ->where('signature_valid', true)
            ->whereNotNull('processed_at')
            ->whereNull('error')
            ->where('created_at', '<=', now()->subDays($payloadDays))
            ->whereRaw('payload <> CAST(? AS JSON)', [$stub]);

        $deleted = 0;
        $stubbed = 0;

        do {
            $ids = $closedInvalid()->orderBy('id')->limit(self::BATCH)->pluck('id')->all();
            $deleted += $ids === [] ? 0 : $closedInvalid()->whereIn('id', $ids)->delete();
        } while (count($ids) === self::BATCH);

        $after = 0;

        do {
            $ids = $appliedVerified()->where('id', '>', $after)->orderBy('id')->limit(self::BATCH)->pluck('id')->all();
            $stubbed += $ids === [] ? 0 : $appliedVerified()->whereIn('id', $ids)->update(['payload' => $stub]);
            $after = $ids === [] ? $after : (int) end($ids);
        } while (count($ids) === self::BATCH);

        $this->info("Deleted {$deleted} invalid webhooks; cleared {$stubbed} payloads.");

        return self::SUCCESS;
    }
}
