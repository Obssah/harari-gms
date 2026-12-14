<?php

use App\Http\Middleware\NormalizeLineBreaks;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| A line break counts as one character, as in the browser (issue #916). A
| browser sends a text box's line breaks as CR LF; the global middleware
| turns them into LF before any check of length. The filing step with a
| text at the limit is in tests/Database/LineBreaksFilingTest.php.
*/

beforeEach(function () {
    Route::post('/_lbr/echo', fn (Request $request) => response()->json($request->all()));
});

it('turns CR LF and a lone CR into LF in a form', function () {
    $this->post('/_lbr/echo', ['text' => "one\r\ntwo\rthree\nfour", 'answers' => ['a' => "x\r\ny"]])
        ->assertOk()
        ->assertExactJson(['text' => "one\ntwo\nthree\nfour", 'answers' => ['a' => "x\ny"]]);
});

it('does the same in a JSON body, as the app sends', function () {
    $this->postJson('/_lbr/echo', ['body' => "a\r\n\r\nb", 'count' => 3, 'urgent' => true])
        ->assertOk()
        ->assertExactJson(['body' => "a\n\nb", 'count' => 3, 'urgent' => true]);
});

it('leaves the PIN and passwords exactly as typed', function () {
    $sent = array_fill_keys(NormalizeLineBreaks::EXCEPT, "12\r\n34");

    $this->post('/_lbr/echo', $sent)->assertOk()->assertExactJson($sent);
});

it('runs for every request, before any route', function () {
    $global = app(Kernel::class)->getGlobalMiddleware();

    expect($global)->toContain(NormalizeLineBreaks::class);
});
