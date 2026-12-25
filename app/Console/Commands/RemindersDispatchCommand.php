<?php

namespace App\Console\Commands;

use App\Services\SmsGateway;
use Illuminate\Console\Command;

/** A10.4/B2.5 — flush due appointment reminders through the
 *  configured SMS gateway. Scheduled every 15 minutes; safe to run
 *  manually anytime. Disabled gateways defer rows (they stay
 *  pending — the flush reports them, it doesn't kill them). */
class RemindersDispatchCommand extends Command
{
    protected $signature = 'reminders:dispatch
        {--company= : only flush one company id}
        {--limit=200 : cap the batch}';

    protected $description = 'Dispatch due appointment reminders through the SMS gateway (A10.4)';

    public function handle(SmsGateway $gateway): int
    {
        $tally = $gateway->dispatchDue(
            $this->option('company') ? (int) $this->option('company') : null,
            (int) $this->option('limit'));

        $this->components->info(
            "Reminders: {$tally['sent']} sent, {$tally['failed']} failed, "
            ."{$tally['skipped']} skipped, {$tally['deferred']} deferred.");

        return self::SUCCESS;
    }
}
