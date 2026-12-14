<?php

use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\FaydaSignIn;
use App\Adapters\Fayda\FakeFaydaClient;
use App\Domain\Identity\FaydaSignInFailed;
use App\Domain\Identity\FaydaStart;
use App\Domain\Identity\FaydaUnavailable;
use App\Ports\Fayda\FaydaFlow;
use App\Ports\Fayda\FaydaIdentity;
use App\Ports\FaydaClient;
use App\Support\Crypto\FieldCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/*
| Sign-in with Fayda, part h (issue #386; port list §7; DPIA §4.2; Q152),
| with the fake eSignet and as the citizen database role. Synthetic people
| only: the fake's code "fake:<sub>" signs that sub in.
*/

const FSI_REDIRECT = 'https://citizen.gms.invalid/fayda/callback';

/** Runs $callback as gms_citizen, rolled back at the end. */
function fsiAsCitizen(Closure $callback): mixed
{
    return test()->asRole('gms_citizen', null, $callback);
}

function fsiStart(bool $withName = false): FaydaStart
{
    return app(FaydaSignIn::class)->start($withName, 'om');
}

/** The state eSignet would send back for this start. */
function fsiState(FaydaStart $start): string
{
    parse_str((string) parse_url($start->authorizationUrl, PHP_URL_QUERY), $query);

    return (string) $query['state'];
}

function fsiFinish(FaydaStart $start, string $sub = 'synthetic-person-1'): mixed
{
    return app(FaydaSignIn::class)->finish($start->flow, 'fake:'.$sub, fsiState($start));
}

/** What the owner sees: the accounts and the sign-in audit events. */
function fsiStored(): object
{
    DB::statement('SET LOCAL ROLE NONE');
    $row = (object) [
        'accounts' => DB::select('SELECT * FROM identity.citizen_accounts ORDER BY created_at'),
        'events' => DB::select("SELECT action, subject, data::text AS data FROM audit.events WHERE action IN ('citizen_account.created', 'citizen_account.name_set', 'fayda.verified', 'citizen_session.started') ORDER BY id"),
        'all' => (string) json_encode(DB::select('SELECT * FROM audit.events')),
    ];
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $row;
}

function fsiSql(string $role, string $sql, array $bindings = []): ?string
{
    return test()->asRole($role, null, function () use ($sql, $bindings): ?string {
        DB::statement('SAVEPOINT fsi');
        try {
            DB::select($sql, $bindings);

            return null;
        } catch (QueryException $e) {
            return $e->errorInfo[0] ?? 'error';
        } finally {
            DB::statement('ROLLBACK TO SAVEPOINT fsi');
        }
    });
}

/** Turns citizen.fayda_sign_in on, as an administrator does in D13: the flag is off at launch (Q93). */
function fsiFlagOn(): void
{
    DB::update(
        "UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = 'citizen.fayda_sign_in'",
        [test()->staff('Administrator Fsi')],
    );
}

beforeEach(function () {
    fsiFlagOn();
    config(['gms.fayda.redirect_uri' => FSI_REDIRECT]);
    app()->instance(FaydaClient::class, new FakeFaydaClient);
});

it('signs a new Fayda account in by the pairwise sub only, sealed, and audits it without the sub', function () {
    fsiAsCitizen(function () {
        $start = fsiStart();
        $session = fsiFinish($start);
        $stored = fsiStored();
        $account = $stored->accounts[0];

        expect($start->authorizationUrl)->toStartWith(FSI_REDIRECT.'?')
            ->and($start->flow)->not->toContain(fsiState($start))
            ->and(app(AccountSessions::class)->check($session->token)?->accountId)->toBe($account->id)
            ->and($session->accountId)->toBe($account->id)
            ->and($session->failedTries)->toBe(0)
            ->and($account->kind)->toBe('fayda')
            ->and($account->phone_enc)->toBeNull()
            ->and($account->display_name_enc)->toBeNull()
            ->and($account->preferred_locale)->toBe('om')
            ->and($account->verified_at)->not->toBeNull()
            ->and($account->fayda_sub_lookup)->not->toContain('synthetic-person-1')
            ->and(app(FieldCipher::class)->decrypt($account->fayda_sub_enc, 'identity.citizen_accounts.fayda_sub_enc'))->toBe('synthetic-person-1')
            ->and(array_column($stored->events, 'action'))->toBe(['citizen_account.created', 'fayda.verified', 'citizen_session.started'])
            ->and($stored->events[0]->data)->toBe('{"kind": "fayda"}')
            ->and($stored->events[1]->subject)->toBe('identity.citizen_accounts:'.$account->id)
            ->and($stored->events[1]->data)->toBe('{}')
            ->and($stored->all)->not->toContain('synthetic-person-1');
    });
});

it('keeps the verified name only when the citizen asks to use it', function () {
    fsiAsCitizen(function () {
        fsiFinish(fsiStart(withName: true));
        $stored = fsiStored();

        expect(app(FieldCipher::class)->decrypt($stored->accounts[0]->display_name_enc, 'identity.citizen_accounts.display_name_enc'))->toBe('Synthetic Fayda Person')
            ->and(array_column($stored->events, 'action'))->toBe(['citizen_account.created', 'citizen_account.name_set', 'fayda.verified', 'citizen_session.started'])
            ->and($stored->events[1]->data)->toBe('{"source": "fayda"}')
            ->and($stored->all)->not->toContain('Synthetic Fayda Person');

        // Another person's sign-in with their name leaves this name as it is.
        fsiFinish(fsiStart(withName: true), 'synthetic-person-2');
        expect(fsiStored()->accounts[0]->display_name_enc)->toBe($stored->accounts[0]->display_name_enc);

        // Signing in again without the choice leaves the name as it is.
        fsiFinish(fsiStart());
        expect(fsiStored()->accounts[0]->display_name_enc)->toBe($stored->accounts[0]->display_name_enc);
    });
});

it('drops a name eSignet sends when the citizen did not ask for it', function () {
    app()->instance(FaydaClient::class, new class implements FaydaClient
    {
        public function isConfigured(): bool
        {
            return true;
        }

        public function authorizationUrl(FaydaFlow $flow, string $redirectUri, string $locale): string
        {
            return $redirectUri.'?'.http_build_query(['code' => 'any', 'state' => $flow->state]);
        }

        public function exchange(string $code, FaydaFlow $flow, string $redirectUri): FaydaIdentity
        {
            return new FaydaIdentity('synthetic-person-9', 'Synthetic Unasked Name');
        }
    });

    fsiAsCitizen(function () {
        fsiFinish(fsiStart());

        expect(fsiStored()->accounts[0]->display_name_enc)->toBeNull();
    });
});

it('signs the same sub into the same account, and another sub into its own', function () {
    fsiAsCitizen(function () {
        $first = fsiFinish(fsiStart());
        DB::statement('SET LOCAL ROLE NONE');
        DB::update("UPDATE identity.citizen_accounts SET verified_at = verified_at - interval '1 day'");
        DB::statement('SET LOCAL ROLE gms_citizen');
        $before = fsiStored()->accounts[0]->verified_at;

        $again = fsiFinish(fsiStart());
        $other = fsiFinish(fsiStart(), 'synthetic-person-2');
        $stored = fsiStored();

        expect($again->accountId)->toBe($first->accountId)
            ->and($again->sessionId)->not->toBe($first->sessionId)
            ->and($other->accountId)->not->toBe($first->accountId)
            ->and($stored->accounts)->toHaveCount(2)
            ->and($stored->accounts[0]->verified_at)->not->toBe($before)
            ->and(array_count_values(array_column($stored->events, 'action')))->toBe([
                'citizen_account.created' => 2, 'fayda.verified' => 3, 'citizen_session.started' => 3,
            ]);
    });
});

it('finishes no sign-in with a wrong state, a changed or ended flow, or a refused code', function (string $case) {
    fsiAsCitizen(function () use ($case) {
        $start = fsiStart();
        $signIn = app(FaydaSignIn::class);
        $finish = match ($case) {
            'a wrong state' => fn () => $signIn->finish($start->flow, 'fake:synthetic-person-1', 'not-the-state'),
            'a flow not from this site' => fn () => $signIn->finish('not-a-flow', 'fake:synthetic-person-1', fsiState($start)),
            'a flow sealed with other fields' => fn () => $signIn->finish(Crypt::encryptString('{"state": "x"}'), 'fake:synthetic-person-1', 'x'),
            'a flow whose end is not a time' => fn () => $signIn->finish(Crypt::encryptString(json_encode([
                'state' => 'x', 'nonce' => 'n', 'verifier' => 'v', 'with_name' => false, 'locale' => 'om', 'expires' => '9999999999',
            ], JSON_THROW_ON_ERROR)), 'fake:synthetic-person-1', 'x'),
            'a code eSignet refuses' => fn () => $signIn->finish($start->flow, 'not-a-fake-code', fsiState($start)),
            'a flow past 10 minutes' => function () use ($start) {
                $this->travel(10)->minutes();

                return fsiFinish($start);
            },
        };

        expect($finish)->toThrow(FaydaSignInFailed::class)
            ->and(fsiStored()->accounts)->toBe([]);
    });
})->with(['a wrong state', 'a flow not from this site', 'a flow sealed with other fields', 'a flow whose end is not a time', 'a code eSignet refuses', 'a flow past 10 minutes']);

it('finishes a sign-in just inside its 10 minutes', function () {
    fsiAsCitizen(function () {
        $start = fsiStart();
        $this->travel(9)->minutes();

        expect(fsiFinish($start)->accountId)->toBe(fsiStored()->accounts[0]->id);
    });
});

it('is off until Fayda and its return address are set up', function () {
    $start = fsiStart();
    config(['gms.fayda.redirect_uri' => null]);

    expect(fn () => fsiStart())->toThrow(FaydaUnavailable::class)
        ->and(fn () => fsiFinish($start))->toThrow(FaydaUnavailable::class);

    config(['gms.fayda.redirect_uri' => FSI_REDIRECT]);
    $client = Mockery::mock(FaydaClient::class);
    $client->allows('isConfigured')->andReturn(false);
    app()->instance(FaydaClient::class, $client);

    expect(fn () => app(FaydaSignIn::class)->start(false, 'om'))->toThrow(FaydaUnavailable::class);
});

it('starts only in a language of the site', function () {
    expect(fn () => app(FaydaSignIn::class)->start(false, 'fr'))->toThrow(InvalidArgumentException::class)
        ->and(app(FaydaSignIn::class)->start(false, 'har')->expiresAt->getTimestamp())->toBe(now()->addMinutes(10)->getTimestamp());
});

it('refuses a session that is not a SHA-256, and a sign-in without the sub', function () {
    $hash = hash('sha256', 'x');

    expect(fsiSql('gms_citizen', 'SELECT * FROM citizen.sign_in_fayda(?, ?, NULL, ?, ?)', ['lookup', 'sealed', 'om', 'short']))->toBe('22023')
        ->and(fsiSql('gms_citizen', 'SELECT * FROM citizen.sign_in_fayda(?, ?, NULL, ?, NULL)', ['lookup', 'sealed', 'om']))->toBe('22023')
        ->and(fsiSql('gms_citizen', 'SELECT * FROM citizen.sign_in_fayda(?, ?, NULL, ?, ?)', ['', 'sealed', 'om', $hash]))->toBe('22023')
        ->and(fsiSql('gms_citizen', 'SELECT * FROM citizen.sign_in_fayda(NULL, ?, NULL, ?, ?)', ['sealed', 'om', $hash]))->toBe('22023')
        ->and(fsiSql('gms_citizen', 'SELECT * FROM citizen.sign_in_fayda(?, ?, NULL, ?, ?)', ['lookup', '', 'om', $hash]))->toBe('22023')
        ->and(fsiSql('gms_citizen', 'SELECT * FROM citizen.sign_in_fayda(?, NULL, NULL, ?, ?)', ['lookup', 'om', $hash]))->toBe('22023')
        ->and(fsiSql('gms_citizen', 'SELECT * FROM citizen.sign_in_fayda(?, ?, NULL, ?, ?)', ['lookup', 'sealed', 'om', $hash]))->toBeNull();
});

it('lets only the citizen site sign in with Fayda', function () {
    $args = ['lookup', 'sealed', 'om', hash('sha256', 'x')];

    expect(fsiSql('gms_staff', 'SELECT * FROM citizen.sign_in_fayda(?, ?, NULL, ?, ?)', $args))->toBe('42501')
        ->and(fsiSql('gms_worker', 'SELECT * FROM citizen.sign_in_fayda(?, ?, NULL, ?, ?)', $args))->toBe('42501')
        ->and(DB::scalar("SELECT has_function_privilege('public', 'citizen.sign_in_fayda(text, text, text, text, text)', 'EXECUTE')"))->toBeFalse();
});
