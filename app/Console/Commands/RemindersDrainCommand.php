<?php

namespace App\Console\Commands;

use App\Support\Barometer\CheckInDrainer;
use App\Support\Notes\NoteDrainer;
use App\Support\Reminders\OutboxDrainer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class RemindersDrainCommand extends Command
{
    protected $signature = 'reminders:drain';

    protected $description = 'Send due birthday reminders, Barometer check-ins and note alerts from the outbox, retrying failures with backoff (runs every minute)';

    public function handle(OutboxDrainer $drainer, CheckInDrainer $checkIns, NoteDrainer $notes): int
    {
        $now = CarbonImmutable::now('UTC');

        $t = $drainer->drain($now);
        $this->info("Reminders: sent {$t['sent']}, skipped {$t['skipped']}, retrying {$t['retrying']}, failed {$t['failed']}.");

        $c = $checkIns->drain($now);
        $this->info("Check-ins: sent {$c['sent']}, skipped {$c['skipped']}, retrying {$c['retrying']}, failed {$c['failed']}.");

        $n = $notes->drain($now);
        $this->info("Notes: sent {$n['sent']}, skipped {$n['skipped']}.");

        return self::SUCCESS;
    }
}
