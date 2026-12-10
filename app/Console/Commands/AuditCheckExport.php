<?php

namespace App\Console\Commands;

use App\Actions\Audit\CheckAnchorExport;
use Illuminate\Console\Command;

final class AuditCheckExport extends Command
{
    protected $signature = 'gms:audit-check-export {file : An anchor-*.json export}';

    protected $description = 'Check an exported audit anchor against its signature and the database.';

    public function handle(CheckAnchorExport $check): int
    {
        $path = (string) $this->argument('file');
        $json = is_file($path) ? file_get_contents($path) : false;

        if ($json === false) {
            $this->error("Cannot read {$path}.");

            return self::FAILURE;
        }

        $problems = $check->handle($json);

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        if ($problems !== []) {
            return self::FAILURE;
        }

        $this->info('The export matches its signature and the database.');

        return self::SUCCESS;
    }
}
