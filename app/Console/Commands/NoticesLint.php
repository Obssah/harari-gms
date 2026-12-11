<?php

namespace App\Console\Commands;

use App\Actions\Messaging\LintNoticeTemplates;
use Illuminate\Console\Command;
use JsonException;

/**
 * In CI and at each release (issue #186): lints the outside notice texts
 * of the language files in every locale (notifications.md §5.2). A problem
 * exits non-zero.
 */
final class NoticesLint extends Command
{
    protected $signature = 'gms:notices-lint';

    protected $description = 'Lint the outside notice texts (SMS and email) in every locale.';

    public function handle(LintNoticeTemplates $lint): int
    {
        try {
            $problems = $lint->handle();
        } catch (JsonException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($problems as $p) {
            $this->error("{$p['template']} [{$p['locale']}]: {$p['problem']->value} {$p['detail']}");
        }
        if ($problems !== []) {
            return self::FAILURE;
        }

        $this->info('The outside notice texts pass the linter in every locale.');

        return self::SUCCESS;
    }
}
