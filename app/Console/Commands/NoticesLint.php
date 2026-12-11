<?php

namespace App\Console\Commands;

use App\Actions\Messaging\LintNoticeTemplates;
use Illuminate\Console\Command;
use JsonException;

/**
 * In CI and at each release (issue #186): lints the outside notice texts
 * of the language files in every locale and the approved templates (issue
 * #266; notifications.md §5.2). A problem exits non-zero.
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
            $where = $p['source'] === 'lang' ? $p['locale'] : "{$p['locale']} {$p['source']}";
            $this->error("{$p['template']} [{$where}]: {$p['problem']->value} {$p['detail']}");
        }
        if ($problems !== []) {
            return self::FAILURE;
        }

        $this->info('The outside notice texts and approved templates pass the linter in every locale.');

        return self::SUCCESS;
    }
}
