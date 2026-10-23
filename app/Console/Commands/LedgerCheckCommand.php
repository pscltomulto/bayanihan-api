<?php

namespace App\Console\Commands;

use App\Services\LedgerAuditor;
use Illuminate\Console\Command;

/**
 * Reconciles every wallet against the ledger; exits 1 and lists the problems
 * when the books do not balance.
 */
class LedgerCheckCommand extends Command
{
    protected $signature = 'ledger:check';

    protected $description = 'Check that wallets, ledger groups and paid cash-ins/outs reconcile';

    public function handle(LedgerAuditor $auditor): int
    {
        $problems = $auditor->check();

        if ($problems === []) {
            $this->info('The ledger is balanced.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return self::FAILURE;
    }
}
