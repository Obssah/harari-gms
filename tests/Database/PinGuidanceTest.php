<?php

use App\Actions\Intake\ReceiptSheet;
use App\Http\Controllers\Citizen\FilingWizard;
use Illuminate\Support\Facades\DB;

/*
| Threat model TM-1.6: a fake look-alike site or caller asks for the PIN.
| The sentence "we never ask for your PIN" stands where the filer meets
| the receipt and the PIN: the printed receipt sheet, the receipt screen
| (A15) and the track form (A16); issue #1034. Synthetic data only.
*/

const PNG_PIN = '492107';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off', 'gms.hidden_locales' => []]);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Files through the wizard and lands on the receipt screen. */
function pngFile(): void
{
    test()->post('/en/file/online', ['mode' => 'anonymous'])->assertRedirect('/en/file/online/what');
    test()->post('/en/file/online/what', ['description' => 'Synthetic: the permit office kept my papers without an answer.', 'description_language' => 'en'])->assertRedirect('/en/file/online/kind');
    test()->post('/en/file/online/kind', ['category' => ''])->assertRedirect('/en/file/online/where');
    test()->post('/en/file/online/where', [])->assertRedirect('/en/file/online/review');
    test()->get('/en/file/online/review');
    $key = (string) (session(FilingWizard::DRAFT)['send_key'] ?? '');
    test()->post('/en/file/online/send', ['pin' => PNG_PIN, 'pin_confirmation' => PNG_PIN, 'consent' => '1', 'send_key' => $key])->assertRedirect('/en/file/online/receipt');
}

it('says under the PIN on the track form, in every language, that we never ask for it', function (string $lang) {
    $never = __('receipt_sheet.never', [], $lang);

    expect($never)->not->toBe('')->and($never)->not->toBe('receipt_sheet.never');

    $this->get("/{$lang}/track")->assertOk()
        ->assertSee('<p class="hint" id="pin-hint" data-track="never-asked">'.e($never).'</p>', escape: false)
        ->assertSee('aria-describedby="pin-hint"', escape: false);
})->with(['en', 'am', 'om', 'har']);

it('says it on the receipt screen, next to where the PIN is kept apart, in every language', function () {
    pngFile();

    foreach (['en', 'am', 'om', 'har'] as $lang) {
        $html = (string) $this->get("/{$lang}/file/online/receipt")->assertOk()->getContent();

        expect($html)->toContain('<p class="hint" data-filing="never-asked">'.e(__('receipt_sheet.never', [], $lang)).'</p>')
            ->and(strpos($html, 'data-filing="never-asked"'))->toBeGreaterThan((int) strpos($html, e(__('filing.receipt.pin_hint', [], $lang))));
    }
});

it('prints it on the receipt sheet as well', function () {
    expect(ReceiptSheet::TEXTS)->toContain('never');
});
