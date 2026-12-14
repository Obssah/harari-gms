<?php

use App\Domain\Intake\Submission;
use App\Http\Controllers\Citizen\FilingWizard;
use Illuminate\Support\Facades\DB;

/*
| A grievance that fits the box fits the server (issue #916). The browser
| lets a citizen type Submission::DESCRIPTION_MAX characters, counting each
| line break as one, and sends each as CR LF. Synthetic text only.
*/

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** A synthetic text of exactly $length characters as the browser counts them, with a line break every 50, ending in letters (trimStrings takes a last line break). */
function lbrText(int $length): string
{
    $line = str_repeat('s', 49);
    $text = '';
    while (mb_strlen($text) + 50 < $length) {
        $text .= $line."\n";
    }

    return $text.str_repeat('s', $length - mb_strlen($text));
}

it('takes a grievance at the limit with line breaks sent as CR LF', function () {
    $typed = lbrText(Submission::DESCRIPTION_MAX);
    $sent = str_replace("\n", "\r\n", $typed);
    expect(mb_strlen($typed))->toBe(Submission::DESCRIPTION_MAX)
        ->and(mb_strlen($sent))->toBeGreaterThan(Submission::DESCRIPTION_MAX);

    $this->post('/en/file/online', ['mode' => 'anonymous'])->assertRedirect('/en/file/online/what');
    $this->post('/en/file/online/what', ['description' => $sent, 'description_language' => 'om'])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/en/file/online/kind');

    expect(session(FilingWizard::DRAFT)['description'] ?? null)->toBe($typed);
});

it('still refuses one character more than the box holds', function () {
    $this->post('/en/file/online', ['mode' => 'anonymous'])->assertRedirect('/en/file/online/what');
    $this->post('/en/file/online/what', ['description' => str_replace("\n", "\r\n", lbrText(Submission::DESCRIPTION_MAX + 1)), 'description_language' => 'om'])
        ->assertSessionHasErrors('description');
});
