<?php

namespace App\Console\Commands;

use App\Actions\Config\CitizenPages;
use App\Domain\Config\CitizenPageNotNow;
use App\Domain\Config\CitizenPageRefused;
use App\Models\StaffUser;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Saves the English texts of the citizen site's own pages (screens A27
 * and A29; issue #1112) as drafts, from resources/content/citizen-pages/en,
 * one file a page: the title on the first line, a blank line, then the
 * body, where a blank line starts a new paragraph.
 *
 * The drafts are saved as the named content owner, exactly as on the
 * staff site's Citizen pages screen, and are not shown to citizens until
 * a different language reviewer for English approves each one there
 * (config.approve_citizen_page). Translations follow from the approved
 * English, by translators, as before.
 *
 * Run with the staff site's settings, whose database role saves pages.
 */
final class PagesDraft extends Command
{
    protected $signature = 'gms:pages:draft
        {email : The content owner\'s work email address, their sign-in name}
        {--page=* : Only these pages (default: every page that has a file)}';

    protected $description = 'Save the English citizen pages in resources/content/citizen-pages/en as drafts, for a reviewer to approve.';

    public function handle(CitizenPages $pages): int
    {
        $staff = StaffUser::query()->where('email', trim((string) $this->argument('email')))->first();
        if ($staff === null) {
            $this->error('No staff account has that email address.');

            return self::FAILURE;
        }

        /** @var list<string> $only */
        $only = (array) $this->option('page');
        $unknown = array_diff($only, CitizenPages::PAGES);
        if ($unknown !== []) {
            $this->error('Not a page: '.implode(', ', $unknown).'. The pages are '.implode(', ', CitizenPages::PAGES).'.');

            return self::FAILURE;
        }

        $saved = 0;
        foreach ($only === [] ? CitizenPages::PAGES : $only as $page) {
            $text = self::text($page);
            if ($text === null) {
                $this->line("{$page}: no file, skipped.");

                continue;
            }

            try {
                $pages->save($staff, $page, 'en', $text['title'], $text['body']);
            } catch (CitizenPageRefused|CitizenPageNotNow|InvalidArgumentException $e) {
                $this->error("{$page}: {$e->getMessage()}");

                return self::FAILURE;
            }
            $this->info("{$page}: saved as a draft.");
            $saved++;
        }

        $this->info("Saved {$saved} draft(s). A language reviewer for English, not the content owner, approves each on the Citizen pages screen.");

        return self::SUCCESS;
    }

    /**
     * The title and body of a page's English file, or null when there is none.
     *
     * @return array{title: string, body: string}|null
     */
    public static function text(string $page): ?array
    {
        $path = resource_path('content/citizen-pages/en/'.$page.'.txt');
        if (! is_file($path)) {
            return null;
        }
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", (string) file_get_contents($path)), 2);

        return ['title' => trim($lines[0]), 'body' => trim($lines[1] ?? '')];
    }
}
