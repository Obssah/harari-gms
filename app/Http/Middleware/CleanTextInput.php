<?php

namespace App\Http\Middleware;

use App\Support\Text\CleanText;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Every text input, on every site, in one canonical form before any action
 * reads it (issue #1048; Q298): the query, a form, a JSON body (the citizen
 * API) and a Livewire request (the staff and admin panels).
 *
 * - A value or a key that is not UTF-8 is refused with 400.
 * - Every other value is cleaned by CleanText.
 * - A secret (PIN, password) is only checked for UTF-8: it is compared
 *   exactly as it was typed, as trimStrings and NormalizeLineBreaks leave it.
 * - Livewire's snapshot and its checksum are the server's own, signed: they
 *   are passed on unchanged on Livewire's update route. Its updates and call
 *   parameters are cleaned; an update names its field by path
 *   ("data.password"), whose last segment decides whether it is a secret.
 */
final class CleanTextInput
{
    /** The last segment of a field name whose value is a secret: checked, never changed. */
    public const SECRETS = ['pin', 'pin_again', 'password', 'password_confirmation', 'passwordConfirmation', 'current_password', 'currentPassword'];

    /** Livewire's own signed fields, under components.N. */
    private const LIVEWIRE_SIGNED = ['snapshot', 'checksum'];

    public function handle(Request $request, Closure $next): Response
    {
        $livewire = $request->hasHeader('X-Livewire') && $request->is('livewire*/update');

        $this->cleanBag($request->query, $livewire);
        if ($request->isJson()) {
            $this->cleanBag($request->json(), $livewire);
        }
        if ($request->request !== $request->json()) {
            $this->cleanBag($request->request, $livewire);
        }

        return $next($request);
    }

    /** @param  ParameterBag|InputBag  $bag */
    private function cleanBag(ParameterBag $bag, bool $livewire): void
    {
        $bag->replace($this->cleanArray($bag->all(), '', $livewire));
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    private function cleanArray(array $values, string $prefix, bool $livewire): array
    {
        $clean = [];
        foreach ($values as $key => $value) {
            if (is_string($key) && ! CleanText::isUtf8($key)) {
                throw new BadRequestHttpException('The request is not UTF-8.');
            }
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            $clean[$key] = $this->cleanValue($path, (string) $key, $value, $livewire);
        }

        return $clean;
    }

    private function cleanValue(string $path, string $key, mixed $value, bool $livewire): mixed
    {
        if (is_array($value)) {
            return $this->cleanArray($value, $path, $livewire);
        }
        if (! is_string($value)) {
            return $value;
        }
        if (! CleanText::isUtf8($value)) {
            throw new BadRequestHttpException('The request is not UTF-8.');
        }
        // A Livewire update names its field by path: "data.password".
        $field = str_contains($key, '.') ? substr($key, (int) strrpos($key, '.') + 1) : $key;
        if (in_array($field, self::SECRETS, true)) {
            return $value;
        }
        if ($livewire && preg_match('/^components\.\d+\.('.implode('|', self::LIVEWIRE_SIGNED).')$/', $path) === 1) {
            return $value;
        }

        return CleanText::clean($value);
    }
}
