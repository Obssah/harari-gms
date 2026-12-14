{{-- A form sent again, because its answer was lost, takes effect once (SendFormOnce; issue #934; Q272). A new key each time the page is shown. --}}
<input type="hidden" name="{{ \App\Http\Middleware\SendFormOnce::FIELD }}" value="{{ \App\Http\Support\SentOnce::key() }}">
