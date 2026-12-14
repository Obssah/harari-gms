<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\V1\NoStore;
use App\Http\Support\SentOnce;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The API's writes on a filer's case with an Idempotency-Key (B07; issue
 * #936; Q273): the app's outbox sends each message, answer, file or request
 * with a key, and a try sent again because its answer was lost gets the
 * same answer without a second message.
 *
 * Only for /api/v1/cases/{caseId}/... writes and adding the account's
 * identity to a case (#938; Q274): the filing itself has its own
 * (FileCaseController; Q271). The first try with a key runs; a 2xx answer is
 * kept for 24 hours, encrypted, with a SHA-256 of the request (its address,
 * body, files by their bytes and proof). The same key and request get the
 * same answer; the same key with another request is a 422; a try while the
 * first still runs waits, then is a 409. Any other answer keeps nothing, so
 * the try can be sent again. Keys are kept apart per proof. Without the
 * header nothing changes.
 */
final class IdempotentCaseWrites
{
    public const HEADER = 'Idempotency-Key';

    /** Letters, digits, - and _: a UUID fits (as for the filing). */
    private const KEY_FORMAT = '/\A[A-Za-z0-9_-]{16,64}\z/';

    /** An outbox may send again the next day. */
    private const KEEP_SECONDS = 86400;

    private const SENT = 'api-case-write';

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->headers->get(self::HEADER);
        $route = $request->route();
        $name = $route instanceof Route ? (string) $route->getName() : '';
        if ($key === null || ! in_array($request->getMethod(), ['POST', 'PUT', 'PATCH', 'DELETE'], true) || ! self::covers($name)) {
            return $next($request);
        }
        if (preg_match(self::KEY_FORMAT, $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('api.filing.idempotency_key')]]);
        }

        $fingerprint = self::fingerprint($request);

        // Each proof has its own keys: one filer's key never meets another's.
        return SentOnce::run(
            self::SENT.':'.hash('sha256', (string) $request->bearerToken()),
            $key,
            self::KEEP_SECONDS,
            config()->integer('gms.sent_once_wait_seconds', 20),
            function () use ($request, $next, $fingerprint): array {
                $response = $next($request);
                $status = $response->getStatusCode();
                $content = $response->getContent();

                return [$response, $status >= 200 && $status < 300 && is_string($content) ? [
                    'fingerprint' => $fingerprint,
                    'status' => $status,
                    'type' => (string) $response->headers->get('Content-Type', ''),
                    'content' => $content,
                ] : null];
            },
            fn (array $earlier): Response => self::again($earlier, $fingerprint),
            fn (): Response => NoStore::json(['message' => __('api.request.still_running')], 409),
        );
    }

    /**
     * The writes on a filer's case, but not the filing (it has its own key),
     * and adding the account's identity to a case (#938): its answer holds the
     * case's new proof, so a lost answer would lose the case.
     */
    private static function covers(string $name): bool
    {
        return (str_starts_with($name, 'api.v1.cases.') && $name !== 'api.v1.cases.file')
            || $name === 'api.v1.account.cases.identity';
    }

    /** @param array<string, mixed> $earlier */
    private static function again(array $earlier, string $fingerprint): Response
    {
        if (! is_string($earlier['fingerprint'] ?? null) || ! hash_equals($earlier['fingerprint'], $fingerprint)
            || ! is_int($earlier['status'] ?? null) || ! is_string($earlier['content'] ?? null)) {
            throw ValidationException::withMessages(['idempotency_key' => [__('api.request.idempotency_reused')]]);
        }

        $response = response($earlier['content'], $earlier['status']);
        if (is_string($earlier['type'] ?? null) && $earlier['type'] !== '') {
            $response->headers->set('Content-Type', $earlier['type']);
        }
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** The request as sent: address, fields in order, files by their bytes, and the proof's hash. */
    private static function fingerprint(Request $request): string
    {
        return hash('sha256', json_encode([
            $request->getMethod(),
            $request->path(),
            self::plain($request->all()),
            hash('sha256', (string) $request->bearerToken()),
        ], JSON_THROW_ON_ERROR));
    }

    private static function plain(mixed $value): mixed
    {
        if ($value instanceof UploadedFile) {
            $path = $value->getRealPath();

            return 'file:'.($path === false ? '' : (string) hash_file('sha256', $path));
        }
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::plain(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
