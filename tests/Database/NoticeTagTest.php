<?php

use Illuminate\Support\Facades\DB;

/*
| The notice tag is random and independent (notifications.md §1.3 and §10
| rule 4): no function of the receipt or the case reference produces it.
| The tag is the only case marker in outside notices, so a tag that could be
| worked out from the reference, or the other way round, would link a notice
| to a case. Reads only; nothing is written.
*/

const NTG_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

/** @return list<string> $count fresh tags from the database */
function ntgTags(int $count): array
{
    return array_map(
        fn (object $row): string => $row->tag,
        DB::select('SELECT cases.new_notice_tag() AS tag FROM generate_series(1, ?)', [$count]),
    );
}

it('makes the tag from nothing: no arguments, a new value on every call', function () {
    $function = DB::selectOne(
        "SELECT p.pronargs, p.provolatile, p.prosrc FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
         WHERE n.nspname = 'cases' AND p.proname = 'new_notice_tag'",
    );

    expect($function->pronargs)->toBe(0)
        ->and($function->provolatile)->toBe('v')
        ->and($function->prosrc)->toContain('gen_random_uuid()');
});

it('sets every new case\'s tag from cases.new_notice_tag() and from nothing else', function () {
    // Every function that writes a row of cases.cases with a tag. A new way of
    // making a case must take its tag the same way.
    $makers = DB::select(
        "SELECT n.nspname || '.' || p.proname AS name, p.prosrc FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
         WHERE p.prosrc ~* 'insert\\s+into\\s+cases\\.cases\\M' AND p.prosrc ~* 'notice_tag' ORDER BY 1",
    );

    expect(array_column($makers, 'name'))->toContain('intake.create_case', 'cases.split_case', 'citizen.answer_retaliation_checkin');
    foreach ($makers as $maker) {
        expect(str_contains($maker->prosrc, 'cases.new_notice_tag()'))->toBeTrue("{$maker->name} makes its own tag");
    }

    // Nothing changes a tag afterwards, apart from retention blanking it.
    $changes = DB::select(
        "SELECT n.nspname || '.' || p.proname AS name FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
         WHERE p.prosrc ~* 'notice_tag\\s*=\\s*(?!\\s|null\\M)' AND p.prosrc ~* 'update\\s+cases\\.cases\\M' ORDER BY 1",
    );
    expect(array_column($changes, 'name'))->toBe([]);
});

it('draws tags evenly from the 32 characters, in every position, with few repeats', function () {
    $count = 8000;
    $tags = ntgTags($count);

    // 32^4 tags: about 30 repeats are expected among 8,000.
    expect($tags)->each->toMatch('/^[0-9A-HJKMNP-TV-Z]{4}$/')
        ->and(count(array_unique($tags)))->toBeGreaterThan($count - 100);

    // A chi-square test per position, 31 degrees of freedom. 83.6 is the
    // p = 1e-6 limit, as in ReceiptCodeTest, so a fair source fails about
    // once in a million runs; a tag built from a counter or a clock fails.
    $expected = $count / 32;
    for ($position = 0; $position < 4; $position++) {
        $seen = array_fill_keys(str_split(NTG_ALPHABET), 0);
        foreach ($tags as $tag) {
            $seen[$tag[$position]]++;
        }
        $chi = array_sum(array_map(fn (int $n): float => ($n - $expected) ** 2 / $expected, $seen));
        expect($chi)->toBeLessThan(83.6, "position {$position}");
    }
});

it('gives no link between one tag and the next', function () {
    $tags = ntgTags(8000);

    // The first character of a tag repeats the first of the one before about
    // one time in 32; a tag made from a sequence would repeat far more often.
    $same = 0;
    for ($i = 1, $n = count($tags); $i < $n; $i++) {
        $same += $tags[$i][0] === $tags[$i - 1][0] ? 1 : 0;
    }

    expect($same)->toBeGreaterThan(150)->toBeLessThan(350);
});
