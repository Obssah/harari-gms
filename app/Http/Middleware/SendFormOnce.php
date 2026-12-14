<?php

namespace App\Http\Middleware;

use App\Http\Support\SentOnce;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * A citizen form sent again takes effect once (screens A18-A24, A27b, A30;
 * issue #934; Q272).
 *
 * The case page's forms carry a random form_key. When the answer to one is
 * lost, or the button is pressed again once the site lets it (citizen.js
 * item 3), the browser sends the same form again. The first request with a
 * key, for that address and with that content, runs; if it took effect (a
 * redirect with no errors) where it went and what it said are kept for a
 * while, and a repeat goes there and says the same, without a second
 * message, file or request. The content is part of the key: a form shown
 * again from the browser's back cache keeps its key, but new words in it
 * are a new message. A form without a key works as before.
 */
final class SendFormOnce
{
    public const FIELD = 'form_key';

    /** As long as the receipt screen: a repeat comes within seconds or minutes. */
    private const KEEP_SECONDS = 1800;

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->input(self::FIELD);
        if (! $request->isMethod('POST') || ! SentOnce::valid($key) || ! $request->hasSession()) {
            return $next($request);
        }

        return SentOnce::run(
            'form:'.$request->path().':'.self::fingerprint($request),
            $key,
            self::KEEP_SECONDS,
            config()->integer('gms.sent_once_wait_seconds', 20),
            function () use ($request, $next): array {
                $response = $next($request);

                return [$response, self::kept($request, $response)];
            },
            fn (array $kept): Response => self::again($request, $kept),
            fn (): Response => redirect()->back(),
        );
    }

    /**
     * Where the first request went and what it said, if it took effect.
     *
     * @return array{location: string, flash: array<string, scalar>}|null
     */
    private static function kept(Request $request, Response $response): ?array
    {
        $new = $request->session()->get('_flash.new', []);
        if (! $response instanceof RedirectResponse || ! is_array($new) || in_array('errors', $new, true)) {
            return null;
        }

        $flash = [];
        foreach ($new as $name) {
            $value = is_string($name) && $name !== '_old_input' ? $request->session()->get($name) : null;
            if (is_scalar($value)) {
                $flash[$name] = $value;
            }
        }

        return ['location' => $response->getTargetUrl(), 'flash' => $flash];
    }

    /** @param array<string, mixed> $kept */
    private static function again(Request $request, array $kept): Response
    {
        $location = $kept['location'] ?? null;
        if (! is_string($location)) {
            return redirect()->back();
        }
        foreach (is_array($kept['flash'] ?? null) ? $kept['flash'] : [] as $name => $value) {
            $request->session()->flash((string) $name, $value);
        }

        return redirect()->to($location);
    }

    /** The form's content, with each file by its bytes. */
    private static function fingerprint(Request $request): string
    {
        return hash('sha256', json_encode(self::plain($request->except(['_token', self::FIELD])), JSON_THROW_ON_ERROR));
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
        ksort($value);

        return $value;
    }
}
