<?php

namespace Tests;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Checks a rendered page for a stored payload that got out of its text
 * (issue #1052). The payloads mark what they would create: an element
 * with a data-gms-xss attribute, a script that calls gmsXss, a link to
 * javascript: or evil.example, or a Blade expression worked out to gmsEvaluated.
 * Escaped as text, none of them shows up in the parsed page.
 */
final class HtmlSafety
{
    /** One body with every kind of payload, each marked. */
    public const PAYLOAD = '<script>gmsXss(1)</script> "><img src=x data-gms-xss onerror="gmsXss(2)"> \'><svg data-gms-xss onload=gmsXss(3)> '
        .'</textarea><b data-gms-xss>bold</b> javascript:gmsXss(4) https://evil.example/login {{ \'gms\'.\'Evaluated\' }} {!! \'gms\'.\'Evaluated\' !!}';

    /** The attributes a browser follows or runs. */
    private const URL_ATTRIBUTES = ['href', 'src', 'action', 'formaction', 'xlink:href', 'srcset', 'poster', 'data', 'background'];

    /** @return list<string> what got out, empty when the page is safe */
    public static function problems(string $html): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);

        $problems = [];
        foreach ($xpath->query('//*[@data-gms-xss]') ?: [] as $element) {
            $problems[] = 'element <'.$element->nodeName.'> made from the payload';
        }
        foreach ($xpath->query('//script') ?: [] as $script) {
            if (str_contains((string) $script->nodeValue, 'gmsXss')) {
                $problems[] = 'script from the payload';
            }
        }
        foreach ($xpath->query('//*[@*]') ?: [] as $element) {
            if (! $element instanceof DOMElement) {
                continue;
            }
            foreach ($element->attributes ?? [] as $attribute) {
                $name = strtolower($attribute->nodeName);
                $value = strtolower(trim((string) preg_replace('/[\x00-\x20]+/', '', $attribute->nodeValue ?? '')));
                if (str_starts_with($name, 'on') && str_contains($value, 'gmsxss')) {
                    $problems[] = "handler {$name} from the payload";
                }
                if (in_array($name, self::URL_ATTRIBUTES, true) && (str_starts_with($value, 'javascript:') || str_contains($value, 'evil.example'))) {
                    $problems[] = "{$name} to {$value} from the payload";
                }
            }
        }
        if (str_contains($html, 'gmsEvaluated')) {
            $problems[] = 'a Blade expression from the payload was worked out';
        }

        return $problems;
    }
}
