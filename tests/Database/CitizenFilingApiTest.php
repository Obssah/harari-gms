<?php

use App\Domain\Intake\ReceiptCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| POST /api/v1/cases and POST /api/v1/receipts/open (issue #110), answered
| as the citizen database role. Synthetic data only.
*/

const API_WOREDA = '00000000-0000-7000-8000-0000000110a1';
const API_KEBELE = '00000000-0000-7000-8000-0000000110b1';

beforeEach(function () {
    DB::insert("INSERT INTO directory.woredas (id, code, name, kind) VALUES (?, 'W-API-F', 'Synthetic woreda', 'urban')", [API_WOREDA]);
    DB::insert("INSERT INTO directory.kebeles (id, woreda_id, code, name) VALUES (?, ?, 'K-API-F', 'Synthetic kebele')", [API_KEBELE, API_WOREDA]);
});

/** Run $callback as gms_citizen, rolled back afterwards. */
function asCitizen(Closure $callback): mixed
{
    return test()->asRole('gms_citizen', null, $callback);
}

function filing(array $overrides = []): array
{
    return array_merge([
        'description' => 'Synthetic test complaint: the water office has not answered for three months.',
        'description_language' => 'en',
        'pin' => '492107',
        'incident_date' => '2026-11-30',
        'woreda_id' => API_WOREDA,
        'kebele_id' => API_KEBELE,
        'answers' => ['service.kind' => 'water', 'service.months_waiting' => 3, 'service.tags' => ['a', 'b']],
    ], $overrides);
}

function fileCase(array $body, string $lang = 'om'): TestResponse
{
    return test()->postJson("/api/v1/cases?lang={$lang}", $body);
}

describe('filing', function () {
    it('files an anonymous case and returns the receipt once, never cached', function () {
        [$response, $case] = asCitizen(function () {
            $response = fileCase(filing());
            DB::statement('RESET ROLE');

            return [$response, DB::selectOne('SELECT channel, locale, identity_mode, woreda_id, kebele_id FROM cases.cases WHERE id = ?', [$response->json('case_id')])];
        });

        $response->assertCreated()
            ->assertHeader('Content-Language', 'om')
            ->assertJsonStructure(['case_id', 'reference', 'receipt', 'notice_tag', 'proof', 'proof_expires_at']);

        expect($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and($response->headers->getCookies())->toBe([])
            ->and(ReceiptCode::fromInput($response->json('receipt')))->not->toBeNull()
            ->and($response->json('receipt'))->toMatch('/^([0-9A-Z]{4}-){4}.$/')
            ->and($response->json('notice_tag'))->toMatch('/^[0-9A-HJKMNP-TV-Z]{4}$/')
            ->and($case)->channel->toBe('app')->locale->toBe('om')->identity_mode->toBe('anonymous')
            ->woreda_id->toBe(API_WOREDA)->kebele_id->toBe(API_KEBELE);
    });

    it('files a confidential case without the name or contact anywhere as text', function () {
        [$response, $mode, $leaks] = asCitizen(function () {
            $response = fileCase(filing(['confidential' => [
                'name' => 'Synthetic Filer Name', 'contact_channel' => 'sms', 'contact' => '0911 22 33 44',
            ]]));
            $id = $response->json('case_id');
            DB::statement('RESET ROLE');

            return [
                $response,
                DB::scalar('SELECT identity_mode FROM cases.cases WHERE id = ?', [$id]),
                DB::scalar("SELECT count(*) FROM cases.cases c WHERE c::text LIKE '%Synthetic Filer%' OR c::text LIKE '%911223344%'"),
            ];
        });

        $response->assertCreated();
        expect($mode)->toBe('confidential')->and($leaks)->toBe(0);
    });

    it('refuses invalid filings with 422 and the field at fault', function (array $body, string $field) {
        asCitizen(fn () => fileCase($body)->assertUnprocessable()->assertJsonValidationErrors($field));
    })->with([
        'no description' => [filing(['description' => '   ']), 'description'],
        'an unknown text language' => [filing(['description_language' => 'xx']), 'description_language'],
        'a simple PIN' => [filing(['pin' => '123456']), 'pin'],
        'a short PIN' => [filing(['pin' => '93a1']), 'pin'],
        'a kebele without its woreda' => [filing(['woreda_id' => null]), 'woreda_id'],
        'a date in the future' => [filing(['incident_date' => '2099-01-01']), 'incident_date'],
        'a bad question key' => [filing(['answers' => ['Bad Key' => 'x']]), 'answers'],
        'a nested answer' => [filing(['answers' => ['service.kind' => ['a' => ['b']]]]), 'answers'],
        'a foreign phone number' => [filing(['confidential' => ['name' => 'Synthetic', 'contact_channel' => 'sms', 'contact' => '+44 20 7946 0000']]), 'confidential'],
        'a contact without its channel' => [filing(['confidential' => ['name' => 'Synthetic', 'contact' => '0911223344']]), 'confidential.contact_channel'],
        'an unexpected identity field' => [filing(['confidential' => ['name' => 'Synthetic', 'national_id' => '1234']]), 'confidential'],
    ]);

    it('explains a weak PIN in the language asked for', function () {
        asCitizen(fn () => fileCase(filing(['pin' => '111111']), 'am')
            ->assertUnprocessable()
            ->assertJsonPath('errors.pin.0', __('api.filing.pin', [], 'am')));
    });

    it('refuses a place the directory does not have', function () {
        asCitizen(fn () => fileCase(filing(['woreda_id' => '00000000-0000-7000-8000-0000000110ff', 'kebele_id' => null]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.woreda_id.0', __('api.filing.place', [], 'om')));
    });
});

describe('opening a receipt', function () {
    it('opens the case with the receipt and PIN, as typed', function () {
        [$filed, $opened] = asCitizen(function () {
            $filed = fileCase(filing(['pin' => ' 4921 07 x ']));
            $receipt = strtolower(str_replace('-', ' ', $filed->json('receipt')));

            return [$filed, test()->postJson('/api/v1/receipts/open', ['receipt' => $receipt, 'pin' => ' 4921 07 x '])];
        });

        $opened->assertOk()
            ->assertJsonPath('cases.0.case_id', $filed->json('case_id'))
            ->assertJsonStructure(['cases' => [['case_id', 'proof']], 'proof_expires_at']);

        expect($opened->headers->get('Cache-Control'))->toContain('no-store');
    });

    it('answers a wrong PIN and an unknown receipt alike', function () {
        [$wrong, $unknown] = asCitizen(function () {
            $receipt = fileCase(filing())->json('receipt');

            return [
                test()->postJson('/api/v1/receipts/open?lang=en', ['receipt' => $receipt, 'pin' => '000999']),
                test()->postJson('/api/v1/receipts/open?lang=en', ['receipt' => ReceiptCode::generate()->display(), 'pin' => '000999']),
            ];
        });

        $wrong->assertStatus(401);
        $unknown->assertStatus(401);
        expect($wrong->json())->toBe($unknown->json())->toBe(['message' => __('api.receipt.refused', [], 'en')]);
    });

    it('says how many wrong PINs were tried since the last opening, and warns only then (TM-3.3)', function () {
        [$warned, $quiet] = asCitizen(function () {
            $receipt = fileCase(filing())->json('receipt');
            test()->postJson('/api/v1/receipts/open', ['receipt' => $receipt, 'pin' => '000999'])->assertStatus(401);
            test()->postJson('/api/v1/receipts/open', ['receipt' => $receipt, 'pin' => '000998'])->assertStatus(401);

            return [
                test()->postJson('/api/v1/receipts/open?lang=am', ['receipt' => $receipt, 'pin' => filing()['pin']]),
                test()->postJson('/api/v1/receipts/open?lang=am', ['receipt' => $receipt, 'pin' => filing()['pin']]),
            ];
        });

        $warned->assertOk()
            ->assertJsonPath('failed_since_last_open', 2)
            ->assertJsonPath('warning', __('api.receipt.failed_since_open', [], 'am'));
        $quiet->assertOk()
            ->assertJsonPath('failed_since_last_open', 0)
            ->assertJsonPath('warning', null);
    });

    it('locks the receipt after five failures and says until when', function () {
        $last = asCitizen(function () {
            $receipt = fileCase(filing())->json('receipt');
            for ($i = 0; $i < 4; $i++) {
                test()->postJson('/api/v1/receipts/open', ['receipt' => $receipt, 'pin' => '000999'])->assertStatus(401);
            }

            return test()->postJson('/api/v1/receipts/open', ['receipt' => $receipt, 'pin' => '000999']);
        });

        $last->assertStatus(423)->assertJsonStructure(['message', 'locked_until']);
        expect(new DateTimeImmutable($last->json('locked_until')))->toBeGreaterThan(new DateTimeImmutable);
    });

    it('answers a locked unknown receipt as it answers a locked known one, even to the right PIN (TM-3.2)', function () {
        [$known, $unknown] = asCitizen(function () {
            $receipt = fileCase(filing())->json('receipt');
            $made = ReceiptCode::generate()->display();
            foreach ([$receipt, $made] as $code) {
                for ($i = 0; $i < 5; $i++) {
                    test()->postJson('/api/v1/receipts/open', ['receipt' => $code, 'pin' => '000999']);
                }
            }

            return [
                test()->postJson('/api/v1/receipts/open?lang=am', ['receipt' => $receipt, 'pin' => filing()['pin']]),
                test()->postJson('/api/v1/receipts/open?lang=am', ['receipt' => $made, 'pin' => filing()['pin']]),
            ];
        });

        $known->assertStatus(423);
        $unknown->assertStatus(423);
        expect(array_keys($known->json()))->toBe(array_keys($unknown->json()))->toBe(['message', 'locked_until'])
            ->and($known->json('message'))->toBe($unknown->json('message'))
            ->and(abs((new DateTimeImmutable($known->json('locked_until')))->getTimestamp() - (new DateTimeImmutable($unknown->json('locked_until')))->getTimestamp()))->toBeLessThanOrEqual(5)
            ->and($known->headers->get('Cache-Control'))->toBe($unknown->headers->get('Cache-Control'))
            ->and($known->headers->get('Content-Type'))->toBe($unknown->headers->get('Content-Type'));
    });
});
