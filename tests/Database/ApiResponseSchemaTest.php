<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Yaml\Yaml;

/*
| What the citizen API answers is what its contract says (ASVS V2.1.1,
| V15.3.1; issue #781; Q221). Each GET operation in openapi.yaml, and the
| main writes, is called with a filed case and its proof; every JSON answer
| is checked against the schema the contract gives for its status. An
| object may carry only the fields its schema names, so a field the
| contract does not list (an internal id, a hash, a note) cannot slip out.
| The checker reads the subset of JSON Schema the contract uses. Synthetic
| data only.
*/

/** @return array<string, mixed> */
function arsSpec(): array
{
    static $spec = null;

    /** @var array<string, mixed> */
    return $spec ??= Yaml::parseFile(dirname(__DIR__, 2).'/docs/02-design/api/openapi.yaml');
}

/** @return array<string, mixed> */
function arsResolve(array $schema): array
{
    while (isset($schema['$ref'])) {
        $node = arsSpec();
        foreach (explode('/', substr((string) $schema['$ref'], 2)) as $part) {
            $node = $node[str_replace(['~1', '~0'], ['/', '~'], $part)];
        }
        $schema = $node;
    }

    return $schema;
}

/**
 * What is wrong with a value against a schema; empty when it fits.
 *
 * @param  array<string, mixed>  $schema
 * @return list<string>
 */
function arsCheck(array $schema, mixed $value, string $at): array
{
    $schema = arsResolve($schema);

    if (isset($schema['allOf'])) {
        return array_merge(...array_map(fn (array $part): array => arsCheck($part, $value, $at), $schema['allOf']));
    }
    foreach (['oneOf', 'anyOf'] as $keyword) {
        if (isset($schema[$keyword])) {
            $fits = array_filter($schema[$keyword], fn (array $part): bool => arsCheck($part, $value, $at) === []);
            $wanted = $keyword === 'oneOf' ? count($fits) === 1 : count($fits) >= 1;

            return $wanted ? [] : ["{$at}: fits ".count($fits)." of the {$keyword} choices"];
        }
    }

    $types = (array) ($schema['type'] ?? []);
    $actual = match (true) {
        $value === null => 'null',
        is_bool($value) => 'boolean',
        is_int($value) => 'integer',
        is_float($value) => 'number',
        is_string($value) => 'string',
        is_array($value) && array_is_list($value) && ($value !== [] || in_array('array', $types, true)) => 'array',
        default => 'object',
    };
    if ($types !== [] && ! in_array($actual, $types, true) && ! ($actual === 'integer' && in_array('number', $types, true))) {
        return ["{$at}: is {$actual}, the contract says ".implode('|', $types)];
    }
    if (array_key_exists('const', $schema) && $value !== $schema['const']) {
        return ["{$at}: is not ".json_encode($schema['const'])];
    }
    if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
        return ["{$at}: ".json_encode($value).' is not one of '.json_encode($schema['enum'])];
    }

    $problems = [];
    if (is_string($value)) {
        $format = $schema['format'] ?? null;
        $formats = [
            'uuid' => '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            'date' => '/^\d{4}-\d{2}-\d{2}$/',
            'date-time' => '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/',
            'uri' => '/^[a-z][a-z0-9+.-]*:/i',
        ];
        if (isset($formats[$format]) && preg_match($formats[$format], $value) !== 1) {
            $problems[] = "{$at}: ".json_encode($value)." is not a {$format}";
        }
        if (isset($schema['pattern']) && preg_match('/'.str_replace('/', '\/', $schema['pattern']).'/u', $value) !== 1) {
            $problems[] = "{$at}: ".json_encode($value)." does not match {$schema['pattern']}";
        }
        if (isset($schema['maxLength']) && mb_strlen($value) > $schema['maxLength']) {
            $problems[] = "{$at}: longer than {$schema['maxLength']}";
        }
        if (isset($schema['minLength']) && mb_strlen($value) < $schema['minLength']) {
            $problems[] = "{$at}: shorter than {$schema['minLength']}";
        }
    }
    if (is_int($value) || is_float($value)) {
        if (isset($schema['minimum']) && $value < $schema['minimum']) {
            $problems[] = "{$at}: below {$schema['minimum']}";
        }
        if (isset($schema['maximum']) && $value > $schema['maximum']) {
            $problems[] = "{$at}: above {$schema['maximum']}";
        }
    }
    if ($actual === 'array') {
        foreach ($value as $index => $item) {
            $problems = [...$problems, ...arsCheck($schema['items'] ?? [], $item, "{$at}[{$index}]")];
        }
    }
    if ($actual === 'object' && is_array($value)) {
        $properties = $schema['properties'] ?? [];
        foreach ($schema['required'] ?? [] as $name) {
            if (! array_key_exists($name, $value)) {
                $problems[] = "{$at}: has no {$name}";
            }
        }
        foreach ($value as $name => $item) {
            if (isset($properties[$name])) {
                $problems = [...$problems, ...arsCheck($properties[$name], $item, "{$at}.{$name}")];
            } elseif (is_array($schema['additionalProperties'] ?? null)) {
                $problems = [...$problems, ...arsCheck($schema['additionalProperties'], $item, "{$at}.{$name}")];
            } elseif (($schema['additionalProperties'] ?? false) !== true) {
                $problems[] = "{$at}: has {$name}, which the contract does not list";
            }
        }
    }

    return $problems;
}

/**
 * What is wrong with an answer against the contract's operation.
 *
 * @return list<string>
 */
function arsAnswer(string $path, string $method, TestResponse $response): array
{
    $operation = arsSpec()['paths'][$path][$method];
    $status = (string) $response->getStatusCode();
    $declared = $operation['responses'][$status] ?? $operation['responses']['default'] ?? null;
    $where = strtoupper($method)." {$path} {$status}";
    if ($declared === null) {
        return ["{$where}: the contract has no such answer"];
    }
    $declared = arsResolve($declared);
    $body = (string) $response->baseResponse->getContent();
    $schema = $declared['content']['application/json']['schema'] ?? null;
    if ($schema === null || $body === '') {
        return [];
    }

    return arsCheck($schema, json_decode($body, true, flags: JSON_THROW_ON_ERROR), $where);
}

/** Turns public.statistics on, as an administrator does in D13: the flag is off at launch (Q93). */
function arsFlagOn(): void
{
    DB::update(
        "UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = 'public.statistics'",
        [test()->staff('Administrator Ars')],
    );
}

beforeEach(function () {
    arsFlagOn();
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $this->filing = $this->postJson('/api/v1/cases', [
        'description' => 'Synthetic test complaint about a road repair.',
        'description_language' => 'en',
        'pin' => '583016',
    ]);
    $this->case = (string) $this->filing->json('case_id');
    $this->proof = (string) $this->filing->json('proof');
});

afterEach(function () {
    DB::rollBack();
});

it('answers every GET operation as its contract says, field for field', function () {
    $values = ['locale' => 'en', 'caseId' => $this->case, 'month' => '2026-11', 'page' => 'privacy', 'code' => 'SYNTHETIC0001', 'letterId' => '00000000-0000-7000-8000-000000000000', 'signInId' => '00000000-0000-7000-8000-000000000000'];
    $problems = [];
    $checked = [];
    foreach (arsSpec()['paths'] as $path => $item) {
        if (! isset($item['get'])) {
            continue;
        }
        $url = '/api/v1'.preg_replace_callback('/\{(\w+)\}/', fn (array $m): string => $values[$m[1]] ?? 'x1', $path);
        DB::beginTransaction();
        $response = $this->getJson($url, ['Authorization' => "Bearer {$this->proof}"]);
        try {
            DB::select('SELECT 1');
            DB::commit();
        } catch (QueryException) {
            DB::rollBack();
        }
        $checked["GET {$path}"] = $response->getStatusCode();
        $problems = [...$problems, ...arsAnswer($path, 'get', $response)];
    }

    expect($problems)->toBe([])
        ->and(count($checked))->toBeGreaterThan(25)
        // The case's own operations answered for real.
        ->and($checked['GET /cases/{caseId}'])->toBe(200)
        ->and($checked['GET /cases/{caseId}/messages'])->toBe(200)
        ->and($checked['GET /hotlines'])->toBe(200);
});

it('answers the filing, a refused filing and the case writes as their contract says', function () {
    $auth = ['Authorization' => "Bearer {$this->proof}"];
    $answers = [
        ['/cases', 'post', $this->filing],
        ['/cases', 'post', $this->postJson('/api/v1/cases', ['description' => ''])],
        ['/cases/{caseId}/messages', 'post', $this->postJson("/api/v1/cases/{$this->case}/messages", ['body' => 'A synthetic follow-up.', 'language' => 'en'], $auth)],
        ['/cases/{caseId}/notices', 'put', $this->putJson("/api/v1/cases/{$this->case}/notices", ['channels' => []], $auth)],
        ['/cases/{caseId}/withdraw', 'post', $this->postJson("/api/v1/cases/{$this->case}/withdraw", [], $auth)],
        ['/cases/{caseId}/withdraw', 'post', $this->postJson("/api/v1/cases/{$this->case}/withdraw", [], $auth)],
    ];

    $problems = [];
    $statuses = [];
    foreach ($answers as [$path, $method, $response]) {
        $statuses[] = $response->getStatusCode();
        $problems = [...$problems, ...arsAnswer($path, $method, $response)];
    }

    expect($problems)->toBe([])
        ->and($statuses[0])->toBe(201)
        ->and($statuses[1])->toBe(422)
        ->and($statuses[4])->toBe(204)
        ->and($statuses[5])->toBe(409);
});

it('finds a field the contract does not list, a wrong type and a missing field, so the check is not blind', function () {
    $schema = ['type' => 'object', 'required' => ['id', 'state'], 'properties' => [
        'id' => ['type' => 'string', 'format' => 'uuid'],
        'state' => ['type' => 'string', 'enum' => ['open', 'closed']],
        'note' => ['type' => ['string', 'null']],
    ]];

    expect(arsCheck($schema, ['id' => '00000000-0000-7000-8000-000000000000', 'state' => 'open', 'note' => null], 'x'))->toBe([])
        ->and(arsCheck($schema, ['id' => '00000000-0000-7000-8000-000000000000', 'state' => 'open', 'pin_hash' => 'abc'], 'x'))->toBe(['x: has pin_hash, which the contract does not list'])
        ->and(arsCheck($schema, ['id' => 'not-a-uuid', 'state' => 'lost'], 'x'))->toHaveCount(2)
        ->and(arsCheck($schema, ['state' => 'open', 'note' => 5], 'x'))->toBe(['x: has no id', 'x.note: is integer, the contract says string|null']);
});
