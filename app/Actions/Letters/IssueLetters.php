<?php

namespace App\Actions\Letters;

use App\Actions\Directory\CitizenDirectory;
use App\Support\Letters\LetterComposer;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Composes and issues the letters that are due (C15, E04; notifications.md
 * §8; issue #274; Q103). Runs on the worker, as gms_worker.
 *
 * 1. cases.claim_letters takes the due letters, oldest first, and those
 *    left composing for 15 minutes.
 * 2. For each, cases.letter_facts gives the facts of its decision, with the
 *    referral's name and hours in the letter's language where approved.
 * 3. LetterComposer writes the content from the D08 templates in force.
 * 4. cases.issue_letter freezes it with its hash and verification code.
 *
 * A letter that cannot be composed (no text in force, say) stays claimed
 * and is taken back after 15 minutes. Nothing here logs a letter's content.
 */
final class IssueLetters
{
    public function __construct(private readonly LetterComposer $composer) {}

    /**
     * @return array{claimed: int, issued: int, failed: int}
     */
    public function handle(int $limit = 50): array
    {
        /** @var list<object{id: string}> $rows */
        $rows = DB::transaction(fn (): array => DB::select('SELECT id FROM cases.claim_letters(?)', [$limit]));
        $result = ['claimed' => count($rows), 'issued' => 0, 'failed' => 0];

        foreach ($rows as $row) {
            try {
                DB::transaction(function () use ($row): void {
                    $this->issue($row->id);
                });
                $result['issued']++;
            } catch (Throwable) {
                $result['failed']++;
            }
        }

        return $result;
    }

    private function issue(string $letter): void
    {
        $locale = (string) DB::scalar(
            "SELECT cases.letter_facts(?::uuid)->>'locale'",
            [$letter],
        );
        $facts = json_decode((string) DB::scalar(
            'SELECT cases.letter_facts(?::uuid, ?::text[])',
            [$letter, CitizenDirectory::chain($locale)],
        ), true, flags: JSON_THROW_ON_ERROR);
        $content = $this->composer->compose(is_array($facts) ? $facts : []);

        DB::scalar('SELECT cases.issue_letter(?::uuid, ?, ?::jsonb)', [
            $letter, $content['locale'], json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }
}
