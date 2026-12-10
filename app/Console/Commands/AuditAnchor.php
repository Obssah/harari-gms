<?php

namespace App\Console\Commands;

use App\Actions\Audit\AnchorAuditChain;
use App\Audit\AuditChainBroken;
use Illuminate\Console\Command;

/**
 * Daily, on the worker (routes/console.php; data-model.md §8).
 */
final class AuditAnchor extends Command
{
    protected $signature = 'gms:audit-anchor';

    protected $description = 'Anchor the audit chain: sign the latest hash, record it and export it.';

    public function handle(AnchorAuditChain $anchor): int
    {
        try {
            $file = $anchor->handle();
        } catch (AuditChainBroken $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($file === null ? 'Nothing new to anchor.' : "Anchored and exported to {$file}.");

        return self::SUCCESS;
    }
}
