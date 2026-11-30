<?php

namespace App\Console\Commands;

use App\Services\FieldApi\FieldWebhookRecorder;
use App\Services\FieldApi\FieldWebhookSender;
use Illuminate\Console\Command;

/**
 * Sends due field change webhooks (first tries and retries with back-off) and prunes old rows.
 * Scheduled every minute in routes/console.php; does nothing while FIELD_WEBHOOK_ENABLED=false.
 */
class FieldWebhookDispatchCommand extends Command
{
    protected $signature = 'field-webhook:dispatch {--limit=500 : Most events to send in one run}';

    protected $description = 'Send due field change webhooks (with retries) and prune old ones';

    public function handle(FieldWebhookSender $sender): int
    {
        if (! FieldWebhookRecorder::enabled()) {
            $this->line('Field webhooks are off (FIELD_WEBHOOK_ENABLED=false).');

            return self::SUCCESS;
        }
        if (! $sender->configured()) {
            $this->warn('FIELD_WEBHOOK_URL or FIELD_WEBHOOK_SECRET is empty: events are kept but not sent.');
        }

        $result = $sender->dispatchDue((int) $this->option('limit'));
        $pruned = $sender->prune();

        $this->info(sprintf('Sent %d, failed %d (will retry), pruned %d.', $result['sent'], $result['failed'], $pruned));

        return self::SUCCESS;
    }
}
