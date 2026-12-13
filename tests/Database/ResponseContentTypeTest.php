<?php

use Illuminate\Database\QueryException;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
| Every response of the citizen site says what it holds (ASVS V4.1.1;
| issue #769; Q217). Each GET route the site registers is called, with a
| filed case and its proof so the case routes answer for real, both as a
| browser and as an API client; every answer with a body carries a
| Content-Type that matches the body, and text gives its charset as UTF-8.
| Plain HTTP is answered only with a redirect to HTTPS, by nginx (V4.1.2).
| Synthetic data only.
*/

/**
 * Each GET route of the site, with sample values for its parameters.
 *
 * @param  array<string, string>  $values
 * @return list<string>
 */
function rctPaths(array $values): array
{
    $paths = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        if (! in_array('GET', $route->methods(), true)) {
            continue;
        }
        $paths[] = '/'.ltrim((string) preg_replace_callback(
            '/\{(\w+)\??\}/',
            fn (array $match): string => $values[$match[1]] ?? 'x1',
            $route->uri(),
        ), '/');
    }

    return $paths;
}

/**
 * What is wrong with a response's Content-Type, or null when it is right.
 */
function rctProblem(TestResponse $response): ?string
{
    $body = (string) $response->baseResponse->getContent();
    if ($response->baseResponse instanceof BinaryFileResponse
        || $response->baseResponse instanceof StreamedResponse) {
        $body = (string) $response->streamedContent();
    }
    $type = strtolower((string) $response->headers->get('Content-Type'));
    if ($body === '') {
        return null;
    }
    if ($type === '') {
        return 'no Content-Type';
    }
    $media = trim(explode(';', $type)[0]);
    $isText = str_starts_with($media, 'text/') || str_ends_with($media, '+xml') || $media === 'application/xml';
    if ($isText && ! str_contains($type, 'charset=utf-8')) {
        return "{$type} without charset=utf-8";
    }
    if ($media === 'application/json' || str_ends_with($media, '+json')) {
        return json_validate($body) ? null : "{$type} but the body is not JSON";
    }
    $looksHtml = preg_match('/^\s*(<!doctype html|<html)/i', $body) === 1;
    if ($looksHtml !== ($media === 'text/html')) {
        return "{$type} but the body ".($looksHtml ? 'is' : 'is not').' HTML';
    }
    if ($media === 'application/pdf' && ! str_starts_with($body, '%PDF-')) {
        return "{$type} but the body is not a PDF";
    }

    return null;
}

beforeEach(function () {
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases', [
        'description' => 'Synthetic test complaint about a road repair.',
        'description_language' => 'en',
        'pin' => '583016',
    ])->assertCreated();

    $this->filed = $filed;
    $this->case = (string) $filed->json('case_id');
    $this->proof = (string) $filed->json('proof');
});

afterEach(function () {
    DB::rollBack();
});

it('labels every answer of every GET route with a Content-Type that matches its body, and UTF-8 for text', function () {
    $paths = rctPaths([
        'locale' => 'en',
        'code' => 'SYNTHETIC0001',
        'month' => '2026-11',
        'page' => 'privacy',
        'caseId' => $this->case,
        'letterId' => '00000000-0000-7000-8000-000000000000',
    ]);
    expect(count($paths))->toBeGreaterThan(20);

    $problems = [];
    $types = [];
    foreach ($paths as $path) {
        foreach (['text/html', 'application/json'] as $accept) {
            // One savepoint each: a failing statement would abort the test's transaction.
            DB::beginTransaction();
            $response = $this->get($path, ['Authorization' => "Bearer {$this->proof}", 'Accept' => $accept]);
            try {
                DB::select('SELECT 1');
                DB::commit();
            } catch (QueryException) {
                DB::rollBack();
            }
            $types[trim(explode(';', (string) $response->headers->get('Content-Type'))[0])] = true;
            $problem = rctProblem($response);
            if ($problem !== null) {
                $problems[] = "{$path} ({$accept}, {$response->getStatusCode()}): {$problem}";
            }
        }
    }

    expect($problems)->toBe([])
        // Both kinds were seen, so neither check ran empty.
        ->and(array_keys($types))->toContain('text/html', 'application/json');
});

it('labels the answer to a filing and an error as JSON', function () {
    expect(rctProblem($this->filed))->toBeNull()
        ->and($this->filed->headers->get('Content-Type'))->toStartWith('application/json');

    $refused = $this->postJson('/api/v1/cases', ['description' => '']);

    expect($refused->getStatusCode())->toBe(422)
        ->and(rctProblem($refused))->toBeNull()
        ->and($refused->headers->get('Content-Type'))->toStartWith('application/json');
});

it('finds a wrong label, so the check is not blind', function () {
    $wrong = TestResponse::fromBaseResponse(response('<!DOCTYPE html><p>x</p>', 200, ['Content-Type' => 'text/plain; charset=UTF-8']));
    $noCharset = TestResponse::fromBaseResponse(response('<!DOCTYPE html><p>x</p>', 200, ['Content-Type' => 'text/html']));
    $badJson = TestResponse::fromBaseResponse(response('{x', 200, ['Content-Type' => 'application/json']));

    expect(rctProblem($wrong))->toContain('is HTML')
        ->and(rctProblem($noCharset))->toContain('without charset')
        ->and(rctProblem($badJson))->toContain('not JSON');
});

it('answers plain HTTP on the citizen site only with a redirect to HTTPS, and the staff site not at all', function () {
    $citizen = (string) file_get_contents(dirname(__DIR__, 2).'/scripts/deploy/server/nginx/gms-citizen.conf');
    $staff = (string) file_get_contents(dirname(__DIR__, 2).'/scripts/deploy/server/nginx/gms-staff.conf');

    // The port-80 server block: everything up to the next server block.
    preg_match('/server\s*\{[^{}]*listen 80\b[^{}]*\}/s', $citizen, $plain);

    expect($plain)->toHaveCount(1)
        ->and($plain[0])->toContain('return 301 https://$host$request_uri;')
        ->and($plain[0])->not->toContain('location', 'fastcgi_pass', 'root ')
        ->and($staff)->not->toMatch('/listen\s+(\[::\]:)?80\b/');
});
