<?php

use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
| No IP for citizens, the application's part (architecture.md §11 test 7;
| data-model.md §10; TM-1.1; issue #617). A citizen goes through the citizen
| site and /api/v1 from a marked address, behind marked proxy headers, with
| a marked user agent. Afterwards no table in any schema, no line of the
| application log and no cache entry holds any of them. The edge's part
| (nginx) is scripts/deploy/server/ and DeployServerFilesTest. Synthetic
| data only.
*/

const NCT_ADDRESS = '198.51.100.77';

const NCT_FORWARDED = '203.0.113.77';

const NCT_AGENT = 'NctAgent/9.9 (synthetic test client)';

const NCT_PIN = '492107';

beforeEach(function () {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.notice_channels' => ['sms', 'email'],
        'logging.default' => 'nct',
        'logging.channels.nct' => ['driver' => 'single', 'path' => $this->nctLog = sys_get_temp_dir().'/gms-nct-'.bin2hex(random_bytes(6)).'.log', 'level' => 'debug'],
    ]);
    Log::forgetChannel('nct');

    $this->withServerVariables(['REMOTE_ADDR' => NCT_ADDRESS])->withHeaders([
        'User-Agent' => NCT_AGENT,
        'X-Forwarded-For' => NCT_FORWARDED.', '.NCT_ADDRESS,
        'X-Real-IP' => NCT_FORWARDED,
        'Forwarded' => 'for='.NCT_FORWARDED,
    ]);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
    if (is_file($this->nctLog)) {
        unlink($this->nctLog);
    }
});

/** @return list<string> what is searched for: each mark, also as the hex a bytea column shows */
function nctNeedles(): array
{
    $marks = [NCT_ADDRESS, NCT_FORWARDED, 'NctAgent'];

    return [...$marks, ...array_map('bin2hex', $marks)];
}

/**
 * Where a mark was found: "schema.table" for each table, read as the owner
 * past row-level security, "log" for the application log, "cache" for the
 * cache store.
 *
 * @return list<string>
 */
function nctTraces(): array
{
    DB::statement('SET LOCAL ROLE NONE');
    $tables = DB::select(<<<'SQL'
        SELECT n.nspname AS schema_name, c.relname AS table_name
        FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE c.relkind IN ('r', 'p') AND NOT c.relispartition
          AND n.nspname NOT IN ('pg_catalog', 'information_schema') AND n.nspname NOT LIKE 'pg\_%'
        ORDER BY 1, 2
        SQL);
    $quote = fn (string $name): string => '"'.str_replace('"', '""', $name).'"';
    $needles = nctNeedles();
    $where = implode(' OR ', array_fill(0, count($needles), 'r::text LIKE ?'));
    $bindings = array_map(fn (string $needle): string => '%'.$needle.'%', $needles);

    $found = [];
    foreach ($tables as $table) {
        $sql = "SELECT count(*) FROM {$quote($table->schema_name)}.{$quote($table->table_name)} r WHERE {$where}";
        if ((int) DB::scalar($sql, $bindings) > 0) {
            $found[] = "{$table->schema_name}.{$table->table_name}";
        }
    }
    DB::statement('SET LOCAL ROLE gms_citizen');

    $log = is_file(test()->nctLog) ? (string) file_get_contents(test()->nctLog) : '';
    $store = Cache::store()->getStore();
    $cache = $store instanceof ArrayStore ? serialize((fn () => $this->storage)->call($store)) : '';
    foreach (['log' => $log, 'cache' => $cache] as $where => $text) {
        foreach ($needles as $needle) {
            if (str_contains($text, $needle)) {
                $found[] = $where;
                break;
            }
        }
    }

    return $found;
}

it('finds a mark wherever one is left, so an empty result means something', function () {
    DB::statement('SET LOCAL ROLE NONE');
    DB::statement('CREATE SCHEMA nct_probe');
    DB::statement('CREATE TABLE nct_probe.plain (note text)');
    DB::statement('CREATE TABLE nct_probe.raw (note bytea)');
    DB::insert('INSERT INTO nct_probe.plain VALUES (?)', ['seen from '.NCT_FORWARDED]);
    DB::insert("INSERT INTO nct_probe.raw VALUES (convert_to(?, 'UTF8'))", [NCT_AGENT]);
    DB::statement('SET LOCAL ROLE gms_citizen');
    // Written past the log scrubber (#693), which would mask the address,
    // as a handler that skipped it would.
    file_put_contents(test()->nctLog, 'a request from '.NCT_ADDRESS."\n", FILE_APPEND);
    Cache::put('nct-probe', ['agent' => NCT_AGENT], 60);

    expect(nctTraces())->toBe(['nct_probe.plain', 'nct_probe.raw', 'log', 'cache']);
});

it('keeps no address, forwarded address or user agent of a citizen anywhere', function () {
    // The citizen site's pages, and one it does not have.
    $this->get('/en')->assertOk();
    $this->get('/en/no-such-page')->assertNotFound();

    // Filing, and a filing that is refused.
    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => NCT_PIN,
    ])->assertCreated();
    $this->postJson('/api/v1/cases?lang=en', [])->assertUnprocessable();
    $case = (string) $filed->json('case_id');
    $bearer = ['Authorization' => 'Bearer '.$filed->json('proof')];

    // The receipt, right and wrong; the case, its thread and a receipt copy.
    $this->postJson('/api/v1/receipts/open', ['receipt' => $filed->json('receipt'), 'pin' => NCT_PIN])->assertOk();
    $this->postJson('/api/v1/receipts/open', ['receipt' => $filed->json('receipt'), 'pin' => '000999'])->assertStatus(401);
    $this->getJson("/api/v1/cases/{$case}", $bearer)->assertOk();
    $this->getJson("/api/v1/cases/{$case}", ['Authorization' => 'Bearer not-a-proof'])->assertNotFound();
    $this->postJson("/api/v1/cases/{$case}/messages", ['body' => 'Synthetic: when will the office reply?', 'body_language' => 'en'], $bearer)->assertCreated();
    $this->postJson("/api/v1/cases/{$case}/receipt-copy", ['receipt' => $filed->json('receipt'), 'channel' => 'sms', 'contact' => '0911 22 33 44'], $bearer)->assertSuccessful();

    // Phone sign-in: a code is sent, and a wrong one is refused.
    $challenge = $this->postJson('/api/v1/sign-in/phone?lang=en', ['phone' => '+251911000477'])->assertAccepted()->json('challenge_id');
    $this->postJson('/api/v1/sign-in/phone/verify?lang=en', ['challenge_id' => $challenge, 'code' => '000000'])->assertStatus(401);

    expect(nctTraces())->toBe([]);
});
