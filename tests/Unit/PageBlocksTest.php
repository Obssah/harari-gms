<?php

use App\Support\Text\PageBlocks;

/*
| The body of a citizen page as blocks (issue #1112): paragraphs, "## "
| headings and "- " lists, all plain text.
*/

it('reads paragraphs, headings and lists, keeping a paragraph\'s own line breaks', function () {
    $blocks = PageBlocks::parse("Intro line one.\nLine two.\n\n## A heading\n\n- First\n- Second\n\n\n<b>Not markup</b>");

    expect($blocks)->toBe([
        ['kind' => 'p', 'text' => "Intro line one.\nLine two.", 'items' => []],
        ['kind' => 'h2', 'text' => 'A heading', 'items' => []],
        ['kind' => 'ul', 'text' => '', 'items' => ['First', 'Second']],
        ['kind' => 'p', 'text' => '<b>Not markup</b>', 'items' => []],
    ]);
});

it('keeps as a paragraph what is only nearly a heading or a list', function () {
    expect(PageBlocks::parse("## Two\nlines"))->toBe([['kind' => 'p', 'text' => "## Two\nlines", 'items' => []]])
        ->and(PageBlocks::parse("- one\nnot an item"))->toBe([['kind' => 'p', 'text' => "- one\nnot an item", 'items' => []]])
        ->and(PageBlocks::parse('##'))->toBe([['kind' => 'p', 'text' => '##', 'items' => []]])
        ->and(PageBlocks::parse("\r\n\r\n"))->toBe([]);
});
