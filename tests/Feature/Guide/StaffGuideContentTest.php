<?php

use App\Support\Guide\StaffGuide;

/*
| The staff user guide's content (issue #1248): every chapter is for real
| roles, every key is unique, every step says something, and every picture
| it names exists in public/img/guide/staff with its alt text. A picture
| with no step naming it is not shipped.
*/

/** Every role a member of staff can hold, and the language reviewer, a translator kind. */
const SGC_ROLES = [
    'triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head',
    'appellate_officer', 'president_office_viewer', 'intake_clerk', 'translator', 'language_reviewer', 'dpo', 'auditor',
    'administrator', 'content_owner', 'shutdown_deputy',
];

it('starts with the chapter for everyone, and gives every role a chapter', function () {
    $chapters = StaffGuide::chapters();
    $covered = array_merge(...array_map(fn (array $chapter): array => $chapter['roles'], $chapters));

    expect($chapters[0]['key'])->toBe('getting-started')
        ->and($chapters[0]['roles'])->toBe([])
        ->and(array_diff($covered, SGC_ROLES))->toBe([])
        ->and(array_values(array_diff(SGC_ROLES, $covered)))->toBe([]);
});

it('gives each chapter and each task of a chapter a key of its own, a title and steps', function () {
    $keys = array_column(StaffGuide::chapters(), 'key');
    expect($keys)->toBe(array_values(array_unique($keys)));

    foreach (StaffGuide::chapters() as $chapter) {
        expect($chapter['key'])->toMatch('/^[a-z][a-z-]*$/')
            ->and($chapter['title'])->not->toBe('')
            ->and($chapter['summary'])->not->toBe('')
            ->and($chapter['tasks'])->not->toBe([]);
        $tasks = array_column($chapter['tasks'], 'key');
        expect($tasks)->toBe(array_values(array_unique($tasks)), $chapter['key']);
        foreach ($chapter['tasks'] as $task) {
            expect($task['key'])->toMatch('/^[a-z][a-z-]*$/')->and($task['steps'])->not->toBe([]);
            foreach ($task['steps'] as $step) {
                expect(trim($step['text']))->not->toBe('')
                    ->and(substr_count($step['text'], '**') % 2)->toBe(0, $step['text']);
            }
        }
    }
});

it('ships every picture the guide names, as WebP with alt text, and no picture it does not name', function () {
    $dir = dirname(__DIR__, 3).'/public/'.StaffGuide::SHOTS;
    $named = StaffGuide::shots();
    expect($named)->not->toBe([]);

    foreach (StaffGuide::chapters() as $chapter) {
        foreach ($chapter['tasks'] as $task) {
            foreach ($task['steps'] as $step) {
                if ($step['shot'] !== null) {
                    expect($step['shot'])->toMatch('/^[a-z0-9-]+$/')
                        ->and(trim($step['alt']))->not->toBe('', $step['shot'].' has no alt text')
                        ->and(is_file($dir.'/'.$step['shot'].'.webp'))->toBeTrue($step['shot'].'.webp is missing');
                }
            }
        }
    }

    $shipped = array_map(fn (string $file): string => basename($file, '.webp'), glob($dir.'/*.webp') ?: []);
    sort($shipped);
    $sorted = $named;
    sort($sorted);
    expect($shipped)->toBe($sorted);
});

it('lists the person\'s own chapters after getting started, and the rest by group', function () {
    $contents = StaffGuide::contents(['supervisor', 'case_officer']);

    expect($contents['start']['key'])->toBe('getting-started')
        ->and(array_column($contents['mine'], 'key'))->toBe(['case-officer', 'supervisor'])
        ->and(array_keys($contents['others']))->toBe(['Case work', 'Oversight', 'Assurance', 'Content and languages', 'Administration'])
        ->and(array_slice(array_column(StaffGuide::order(['supervisor']), 'key'), 0, 3))->toBe(['getting-started', 'supervisor', 'intake-clerk']);
});
