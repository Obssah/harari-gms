<?php

/*
| Every part of a citizen page sits in a landmark (screen A31 sweep; issue
| #896; Q263; WCAG 2.2 SC 1.3.1, axe "region"): a screen reader user can
| jump between the danger strip, the header, the content and the footer.
| The skip link is the one exception, as it points to the content.
| Pages that need no database (the home page and an error page); the
| sweep in Q263 covered the others.
*/

/** The direct children of <body> that are not a landmark. @return list<string> */
function clmOutsideLandmarks(string $html): array
{
    $dom = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML($html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $outside = [];
    $body = $dom->getElementsByTagName('body')->item(0);
    expect($body)->not->toBeNull();
    foreach ($body?->childNodes ?? [] as $node) {
        if (! $node instanceof DOMElement) {
            continue;
        }
        $tag = $node->tagName;
        $landmark = in_array($tag, ['header', 'main', 'footer', 'nav'], true)
            || ($tag === 'aside' && $node->getAttribute('aria-label') !== '')
            || ($tag === 'a' && $node->getAttribute('class') === 'skip');
        if (! $landmark) {
            $outside[] = $tag.'.'.$node->getAttribute('class');
        }
    }

    return $outside;
}

it('keeps every part of a page in a landmark, with the danger strip labelled', function (string $locale, string $path, int $status) {
    $response = $this->get("/{$locale}{$path}")->assertStatus($status);

    expect(clmOutsideLandmarks((string) $response->getContent()))->toBe([]);
    $response->assertSee('<aside class="danger-strip" aria-label="'.e(__('site.danger_region', [], $locale)).'">', escape: false);
})->with(['am', 'en'])->with([
    'home' => ['', 200],
    'not found' => ['/no-such-page', 404],
]);
