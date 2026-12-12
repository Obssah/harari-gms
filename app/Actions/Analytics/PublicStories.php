<?php

namespace App\Actions\Analytics;

use App\Actions\Directory\CitizenDirectory;
use App\Domain\Analytics\PublicStoryNotFound;
use App\Domain\Analytics\PublicStoryNotNow;
use App\Domain\Analytics\PublicStoryRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * "You said, we did" (screen A28; issue #331; Q126): one story per
 * corrective action done. A supervisor or office head of the action's
 * office drafts it; a DPO who did not draft it checks it for personal data
 * and publishes it; a DPO or a manager of the office withdraws it with a
 * reason. The texts are English; their translations are approved like
 * reference data (ManageReferenceTranslations, table cases.public_stories).
 * The rules are in the cases.*_public_story functions.
 */
final class PublicStories
{
    public const TEXT_MIN = 10;

    public const TEXT_MAX = 500;

    /**
     * The stories of the offices the person's scope covers, or every story
     * for a DPO: drafts first, then published, then withdrawn.
     *
     * @return list<array{id: string, action_id: string, office_id: string, office_name: string, action_title: string, action_outcome: ?string, you_said: string, we_did: string, status: string, drafted_by: string, drafted_at: string, published_by: ?string, published_at: ?string, withdrawn_by: ?string, withdrawn_at: ?string, withdraw_reason: ?string, cases: int}>
     */
    public function list(StaffUser $user): array
    {
        /** @var list<object{id: string, action_id: string, office_id: string, office_name: string, action_title: string, action_outcome: ?string, you_said: string, we_did: string, status: string, drafted_by: string, drafted_at: string, published_by: ?string, published_at: ?string, withdrawn_by: ?string, withdrawn_at: ?string, withdraw_reason: ?string, cases: int}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select('SELECT * FROM cases.public_stories_list()'));

        return array_map(fn (object $row): array => [
            'id' => $row->id,
            'action_id' => $row->action_id,
            'office_id' => $row->office_id,
            'office_name' => $row->office_name,
            'action_title' => $row->action_title,
            'action_outcome' => $row->action_outcome,
            'you_said' => $row->you_said,
            'we_did' => $row->we_did,
            'status' => $row->status,
            'drafted_by' => $row->drafted_by,
            'drafted_at' => $row->drafted_at,
            'published_by' => $row->published_by,
            'published_at' => $row->published_at,
            'withdrawn_by' => $row->withdrawn_by,
            'withdrawn_at' => $row->withdrawn_at,
            'withdraw_reason' => $row->withdraw_reason,
            'cases' => $row->cases,
        ], $rows);
    }

    /**
     * Drafts the story of a corrective action done, or changes its draft.
     *
     * @return string the story's id
     *
     * @throws PublicStoryRefused|PublicStoryNotFound|PublicStoryNotNow|InvalidArgumentException
     */
    public function draft(StaffUser $manager, string $actionId, string $youSaid, string $weDid, ?string $sourceIp = null): string
    {
        self::mustBeId($actionId);
        foreach ([$youSaid, $weDid] as $text) {
            $length = mb_strlen(trim($text));
            if ($length < self::TEXT_MIN || $length > self::TEXT_MAX) {
                throw new InvalidArgumentException(self::TEXTS);
            }
        }

        return $this->call($manager, fn (): string => (string) DB::scalar(
            'SELECT cases.draft_public_story(?::uuid, ?, ?, ?::inet)',
            [$actionId, $youSaid, $weDid, $sourceIp],
        ));
    }

    /**
     * @throws PublicStoryRefused|PublicStoryNotFound|PublicStoryNotNow
     */
    public function publish(StaffUser $dpo, string $storyId, ?string $sourceIp = null): void
    {
        self::mustBeId($storyId);
        $this->call($dpo, fn (): mixed => DB::select('SELECT cases.publish_public_story(?::uuid, ?::inet)', [$storyId, $sourceIp]));
    }

    /**
     * @throws PublicStoryRefused|PublicStoryNotFound|PublicStoryNotNow|InvalidArgumentException
     */
    public function withdraw(StaffUser $user, string $storyId, string $reason, ?string $sourceIp = null): void
    {
        self::mustBeId($storyId);
        $this->call($user, fn (): mixed => DB::select(
            'SELECT cases.withdraw_public_story(?::uuid, ?, ?::inet)',
            [$storyId, $reason, $sourceIp],
        ));
    }

    /**
     * The published stories for the citizen site, newest first, each text
     * in the first language of the locale's chain with an approved
     * translation, else English. The cases count is null under 5.
     *
     * @return list<array{id: string, office_name: string, office_name_lang: string, you_said: string, you_said_lang: string, we_did: string, we_did_lang: string, done_on: string, published_on: string, cases: ?int}>
     */
    public function published(string $locale): array
    {
        /** @var list<object{id: string, office_name: string, office_name_lang: string, you_said: string, you_said_lang: string, we_did: string, we_did_lang: string, done_on: string, published_on: string, cases: ?int}> $rows */
        $rows = DB::select(
            'SELECT id, office_name, office_name_lang, you_said, you_said_lang, we_did, we_did_lang,
                    done_on::text AS done_on, published_on::text AS published_on, cases
               FROM citizen.public_stories(?::text[])',
            [CitizenDirectory::chain($locale)],
        );

        return array_map(fn (object $row): array => [
            'id' => $row->id,
            'office_name' => $row->office_name,
            'office_name_lang' => $row->office_name_lang,
            'you_said' => $row->you_said,
            'you_said_lang' => $row->you_said_lang,
            'we_did' => $row->we_did,
            'we_did_lang' => $row->we_did_lang,
            'done_on' => $row->done_on,
            'published_on' => $row->published_on,
            'cases' => $row->cases,
        ], $rows);
    }

    private const TEXTS = 'A story says what people raised and what changed, in 10 to 500 characters each, with no phone or ID number and no email address.';

    private static function mustBeId(string $id): void
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            throw new PublicStoryNotFound('No such story or corrective action.');
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function call(StaffUser $user, Closure $callback): mixed
    {
        try {
            return StaffContext::run($user->id, $callback);
        } catch (QueryException $e) {
            $message = $e->errorInfo[2] ?? '';

            throw match ($e->getCode()) {
                '42501' => new PublicStoryRefused(str_contains($message, 'DPO')
                    ? 'A DPO who did not draft the story publishes it.'
                    : 'Stories are managed by a supervisor or office head of the office.', previous: $e),
                'P0002' => new PublicStoryNotFound('No such story or corrective action.', previous: $e),
                '55000' => new PublicStoryNotNow(match (true) {
                    str_contains($message, 'action done') => 'A story tells of a corrective action done.',
                    str_contains($message, 'already published') => 'The story is already published.',
                    default => 'Only a published story is withdrawn.',
                }, previous: $e),
                '22023' => new InvalidArgumentException('A withdrawal gives a reason of 10 to 500 characters.', previous: $e),
                '23514' => new InvalidArgumentException(self::TEXTS, previous: $e),
                default => $e,
            };
        }
    }
}
