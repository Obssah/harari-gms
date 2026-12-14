<?php

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;

/*
| An error the app did not expect reaches the citizen only as a generic
| answer (ASVS V16.5.1, V16.5.3, V16.5.4; issue #771; Q218). With debug off,
| as in production, Laravel's last-resort handler catches any exception a
| route or a middleware throws, reports it, and answers 500 with "Server
| Error" alone: no message, class, file, stack, query or secret. An
| exception in a check fails closed: the route behind it never runs.
| Synthetic data only.
*/

const GEP_HIDDEN = 'gep-hidden-detail';

/** A check that throws, in front of a route that notes when it runs. */
final class GepFailingCheck
{
    public static bool $routeRan = false;

    public function handle(Request $request, Closure $next): mixed
    {
        throw new RuntimeException('check failed: '.GEP_HIDDEN);
    }
}

/** Every way the internals of an error could show in an answer. */
function gepLeaks(string $body): array
{
    $marks = [GEP_HIDDEN, 'RuntimeException', 'QueryException', 'select secret_column', 'Stack trace', '#0 ', '/vendor/', base_path(), 'GenericErrorTest', '"trace"', '"file"', '"exception"'];

    return array_values(array_filter($marks, fn (string $mark): bool => str_contains($body, $mark)));
}

beforeEach(function () {
    config(['app.debug' => false]);
    Exceptions::fake();

    GepFailingCheck::$routeRan = false;
    Route::middleware('web')->group(function () {
        Route::get('/en/gep-boom', fn () => throw new RuntimeException('Failed with key '.GEP_HIDDEN.' at '.base_path()));
        Route::get('/en/gep-query', fn () => throw new QueryException('pgsql', 'select secret_column from cases.cases where pin = ?', [GEP_HIDDEN], new PDOException('SQLSTATE[42703]')));
        Route::get('/en/gep-guarded', function () {
            GepFailingCheck::$routeRan = true;

            return 'reached';
        })->middleware(GepFailingCheck::class);
    });
    Route::middleware('api')->prefix('api/v1')->group(function () {
        Route::get('gep-boom', fn () => throw new RuntimeException('Failed with key '.GEP_HIDDEN));
    });
});

it('answers an unexpected error on a page with a generic 500 page, and reports it', function () {
    $response = $this->get('/en/gep-boom', ['Accept' => 'text/html']);

    expect($response->getStatusCode())->toBe(500)
        ->and($response->headers->get('Content-Type'))->toStartWith('text/html')
        ->and((string) $response->getContent())->toContain(e(__('site.error.500.title', [], 'en')))
        ->and(gepLeaks((string) $response->getContent()))->toBe([]);
    Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), GEP_HIDDEN));
});

it('answers an unexpected error on the API with {"message": "Server Error"} alone', function () {
    $response = $this->getJson('/api/v1/gep-boom');

    expect($response->getStatusCode())->toBe(500)
        ->and($response->json())->toBe(['message' => 'Server Error'])
        ->and(gepLeaks((string) $response->getContent()))->toBe([]);
});

it('shows no query or bound value when the database fails', function () {
    foreach (['text/html', 'application/json'] as $accept) {
        $response = $this->get('/en/gep-query', ['Accept' => $accept]);

        expect($response->getStatusCode())->toBe(500)
            ->and(gepLeaks((string) $response->getContent()))->toBe([]);
    }
    Exceptions::assertReported(QueryException::class);
});

it('fails closed when a check throws: the route behind it never runs', function () {
    $response = $this->get('/en/gep-guarded');

    expect($response->getStatusCode())->toBe(500)
        ->and((string) $response->getContent())->not->toContain('reached')
        ->and(GepFailingCheck::$routeRan)->toBeFalse()
        ->and(gepLeaks((string) $response->getContent()))->toBe([]);
});

it('keeps the security headers on an error answer', function () {
    $response = $this->get('/en/gep-boom');

    expect($response->getStatusCode())->toBe(500)
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Security-Policy'))->not->toBeNull();
});

it('would show the internals with debug on, so the generic answer comes from debug being off', function () {
    config(['app.debug' => true]);

    expect(gepLeaks((string) $this->getJson('/api/v1/gep-boom')->getContent()))->toContain(GEP_HIDDEN);
});

it('keeps debug off unless the environment turns it on', function () {
    $config = (string) file_get_contents(dirname(__DIR__, 2).'/config/app.php');

    expect($config)->toContain("'debug' => (bool) env('APP_DEBUG', false),");
});
