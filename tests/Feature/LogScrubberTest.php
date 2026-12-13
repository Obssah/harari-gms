<?php

/*
| The application log's scrubber (issue #693; ADR-0015; threat model TM-1.1
| and §9). Laravel adds the scrubbing processor to every channel, so what
| an exception, a context field or the shared context hold is cleaned
| before any handler writes it.
*/

use App\Domain\Intake\ReceiptCode;
use App\Support\Logging\LogScrubber;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;

/** Marks that must never reach the log. */
function lscMarks(): array
{
    return [
        'phone' => '+251911000101',
        'local' => '0911 000 102',
        'email' => 'filer@example.et',
        'ipv4' => '203.0.113.77',
        'ipv6' => '2001:db8::77',
        'fin' => '6140 7980 3125',
        'pin' => 'pin-4417',
        'name' => 'Abebe Kebede',
        'receipt' => (string) ReceiptCode::generate()->display(),
    ];
}

function lscLog(): string
{
    $file = test()->lscFile;

    return is_file($file) ? (string) file_get_contents($file) : '';
}

beforeEach(function () {
    $this->lscFile = sys_get_temp_dir().'/gms-lsc-'.bin2hex(random_bytes(6)).'.log';
    config([
        'logging.default' => 'stack',
        'logging.channels.stack' => ['driver' => 'stack', 'channels' => ['lsc']],
        'logging.channels.lsc' => ['driver' => 'single', 'path' => $this->lscFile, 'level' => 'debug', 'replace_placeholders' => true],
    ]);
    Log::forgetChannel('stack');
    Log::forgetChannel('lsc');
});

afterEach(function () {
    if (is_file($this->lscFile)) {
        unlink($this->lscFile);
    }
    Log::forgetChannel('stack');
    Log::forgetChannel('lsc');
});

it('masks addresses, phone numbers, email addresses, receipts, id numbers and tokens in text', function () {
    $marks = lscMarks();

    expect(LogScrubber::text('call '.$marks['phone'].' or '.$marks['local'].' or 251-7-1234-5678'))->toBe('call [phone] or [phone] or [phone]')
        ->and(LogScrubber::text('from '.$marks['ipv4'].' and '.$marks['ipv6']))->toBe('from [address] and [address]')
        ->and(LogScrubber::text('mail '.$marks['email']))->toBe('mail [email]')
        ->and(LogScrubber::text('receipt '.$marks['receipt']))->toBe('receipt [token]')
        ->and(LogScrubber::text('receipt '.strtolower(str_replace('-', '', $marks['receipt']))))->toBe('receipt [token]')
        ->and(LogScrubber::text('FIN '.$marks['fin'].', FAN 1234567890123456'))->toBe('FIN [number], FAN [number]')
        ->and(LogScrubber::text('hash '.hash('sha256', 'x')))->toBe('hash [token]');

    // What is not a person stays readable.
    $plain = 'Case 0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b at 2026-12-13 10:00:00, SQLSTATE[23505], line 838, 3 tries, '
        .'App\Actions\Citizen\PhoneSignIn::start, that will make sure the work goes on';
    expect(LogScrubber::text($plain))->toBe($plain);
});

it('writes only the allowed fields, and never an array or object', function () {
    $marks = lscMarks();

    expect(LogScrubber::fields([
        'phone' => $marks['phone'],
        'request_id' => 'req-1',
        'count' => 3,
        'status' => 'sent to '.$marks['phone'],
        'queue' => ['to' => $marks['phone']],
        0 => $marks['name'],
    ]))->toBe([
        'phone' => LogScrubber::SCRUBBED,
        'request_id' => 'req-1',
        'count' => 3,
        'status' => 'sent to [phone]',
        'queue' => LogScrubber::SCRUBBED,
        0 => LogScrubber::SCRUBBED,
    ]);
});

it('keeps every mark out of a log line, its context, the shared context and placeholders', function () {
    $marks = lscMarks();
    Context::add('citizen_phone', $marks['phone']);
    Context::add('request_id', 'req-'.$marks['ipv4']);

    Log::warning('Sign-in for {phone} from '.$marks['ipv4'].' with receipt '.$marks['receipt'], [
        'phone' => $marks['phone'],
        'name' => $marks['name'],
        'pin' => $marks['pin'],
        'email' => $marks['email'],
        'count' => 7,
    ]);
    Log::channel('lsc')->info('control line', ['count' => 5]);

    $log = lscLog();
    expect($log)->toContain('Sign-in for '.LogScrubber::SCRUBBED.' from [address] with receipt [token]', '"count":7', '"request_id":"req-[address]"', 'control line', '"count":5');
    foreach ($marks as $mark) {
        expect($log)->not->toContain($mark);
    }
});

it('writes a database error with its SQL, without the values bound to it or the server detail', function () {
    $marks = lscMarks();
    $e = new QueryException(
        'pgsql',
        'insert into identity.citizen_accounts (phone, name) values (?, ?)',
        [$marks['phone'], $marks['name']],
        new PDOException("SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"citizen_accounts_phone_key\"\nDETAIL:  Key (name)=({$marks['name']}) already exists."),
    );
    expect($e->getMessage())->toContain($marks['phone'], $marks['name']);

    app(ExceptionHandler::class)->report($e);

    $log = lscLog();
    expect($log)->toContain(
        '.ERROR: SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "citizen_accounts_phone_key" (Connection: pgsql, SQL: insert into identity.citizen_accounts (phone, name) values (?, ?))',
        '"class":"Illuminate\\\\Database\\\\QueryException"',
        '"previous":{"class":"PDOException"',
    )->not->toContain('DETAIL', $marks['phone'], $marks['name']);
});

it('writes an exception without the arguments of its stack frames or its own marks', function () {
    $marks = lscMarks();
    $throw = function (string $phone, string $name): never {
        throw new RuntimeException('could not reach '.$phone);
    };

    // Production's php.ini leaves the arguments out of traces; a server
    // set up otherwise must not leak them either.
    $ignoreArgs = (string) ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');
    try {
        $throw($marks['phone'], $marks['name']);
    } catch (RuntimeException $e) {
        expect(json_encode($e->getTrace()[0]['args'] ?? [], JSON_THROW_ON_ERROR))->toContain($marks['name']);
        Log::error($e->getMessage(), ['exception' => $e]);
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }

    $log = lscLog();
    expect($log)->toContain('ERROR: could not reach [phone]', '"class":"RuntimeException"', '"message":"could not reach [phone]"', 'LogScrubberTest.php:')
        ->not->toContain($marks['phone'], $marks['name']);
});
