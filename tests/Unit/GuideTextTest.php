<?php

use App\Support\Guide\GuideText;

/*
| A guide sentence cut into plain and bold parts (issue #1248), so the views
| print every part escaped, with no raw HTML.
*/

it('makes the text between two pairs of stars bold', function () {
    expect(GuideText::parts('Select **Propose a resolution**, then **Confirm**.'))->toBe([
        ['text' => 'Select ', 'bold' => false],
        ['text' => 'Propose a resolution', 'bold' => true],
        ['text' => ', then ', 'bold' => false],
        ['text' => 'Confirm', 'bold' => true],
        ['text' => '.', 'bold' => false],
    ]);
});

it('fills each placeholder with its text, in bold, the longest name first', function () {
    expect(GuideText::parts('Press :file_online, not :file.', ['file' => 'File a grievance', 'file_online' => 'File on this site']))->toBe([
        ['text' => 'Press ', 'bold' => false],
        ['text' => 'File on this site', 'bold' => true],
        ['text' => ', not ', 'bold' => false],
        ['text' => 'File a grievance', 'bold' => true],
        ['text' => '.', 'bold' => false],
    ]);
});

it('keeps markup as text, for the view to escape', function () {
    expect(GuideText::parts('<b>no</b> **<i>bold</i>**'))->toBe([
        ['text' => '<b>no</b> ', 'bold' => false],
        ['text' => '<i>bold</i>', 'bold' => true],
    ]);
});

it('leaves a lone pair of stars and an unknown placeholder as they are', function () {
    expect(GuideText::parts('5 ** 2 at :time', ['file' => 'x']))->toBe([['text' => '5 ** 2 at :time', 'bold' => false]])
        ->and(GuideText::plain('Select **Send** to :name', ['name' => 'the office']))->toBe('Select Send to the office');
});

it('fills a placeholder inside a bold run, and keeps the whole run bold', function () {
    expect(GuideText::parts('**Step 5, :review.** Press :send.', ['review' => 'Check and send', 'send' => 'Send the grievance']))->toBe([
        ['text' => 'Step 5, Check and send.', 'bold' => true],
        ['text' => ' Press ', 'bold' => false],
        ['text' => 'Send the grievance', 'bold' => true],
        ['text' => '.', 'bold' => false],
    ]);
});
