<?php

use App\Actions\Audit\ExportAuditLog;

/*
| The audit-log export as CSV (C20; issue #745). A cell that a spreadsheet
| would read as a formula starts with an apostrophe, by the same rule as
| the translator kit and the open data. Synthetic rows only.
*/

/** One synthetic row, with $cells over the defaults. */
function aecRow(array $cells = []): object
{
    return (object) array_merge([
        'id' => 7, 'occurred_at' => '2026-12-13T09:00:00.000000Z', 'actor_kind' => 'staff',
        'actor_ref' => '0b6e2c1a-5d1f-4c8e-9a51-0d6a4f3e2b10', 'actor_role' => 'case_officer',
        'action' => 'case.note_added', 'case_id' => null, 'subject' => null,
        'data' => '{"words": 12}', 'source_ip' => null,
    ], $cells);
}

/** @return list<list<string>> */
function aecLines(string $csv): array
{
    return array_map(fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", rtrim($csv, "\n")));
}

it('writes a header and one line for each row, with null as an empty cell', function () {
    $lines = aecLines(ExportAuditLog::csv([aecRow(), aecRow(['id' => 8, 'source_ip' => '192.0.2.140'])]));

    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toBe(['id', 'occurred_at', 'actor_kind', 'actor_ref', 'actor_role', 'action', 'case_id', 'subject', 'data', 'source_ip'])
        ->and($lines[1])->toBe(['7', '2026-12-13T09:00:00.000000Z', 'staff', '0b6e2c1a-5d1f-4c8e-9a51-0d6a4f3e2b10', 'case_officer', 'case.note_added', '', '', '{"words": 12}', ''])
        ->and($lines[2][9])->toBe('192.0.2.140');
});

it('puts an apostrophe before a cell a spreadsheet would read as a formula', function (string $cell) {
    $lines = aecLines(ExportAuditLog::csv([aecRow(['subject' => $cell, 'data' => $cell])]));

    expect($lines[1][7])->toBe("'".$cell)
        ->and($lines[1][8])->toBe("'".$cell);
})->with([
    'equals' => ['=HYPERLINK("https://example.invalid","open")'],
    'plus' => ['+1+2'],
    'minus' => ['-1+2'],
    'at' => ['@SUM(1)'],
    'tab' => ["\t=1"],
    'carriage return' => ["\r=1"],
]);

it('leaves every other cell as it is, a formula sign inside the text included', function () {
    $lines = aecLines(ExportAuditLog::csv([aecRow(['subject' => 'case:HR-2026-1', 'data' => '{"note": "=not at the start"}', 'source_ip' => '2001:db8::1'])]));

    expect($lines[1][7])->toBe('case:HR-2026-1')
        ->and($lines[1][8])->toBe('{"note": "=not at the start"}')
        ->and($lines[1][9])->toBe('2001:db8::1');
});
