<?php

/*
| The citizen session, the language choice and the XSRF token take their
| Secure flag from session.secure (issue #1053; ASVS 5.0 V3.3.1). It is on
| wherever the app is not on a developer's machine or in tests, so a server
| that forgets SESSION_SECURE_COOKIE still sends them over HTTPS only.
*/

/** session.secure as config/session.php works it out with these variables (null: not set). */
function scsSecure(?string $appEnv, ?string $flag): mixed
{
    $names = ['APP_ENV' => $appEnv, 'SESSION_SECURE_COOKIE' => $flag];
    $saved = [];
    foreach ($names as $name => $value) {
        $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);
        if ($value !== null) {
            $_SERVER[$name] = $_ENV[$name] = $value;
            putenv("{$name}={$value}");
        }
    }

    try {
        return (require base_path('config/session.php'))['secure'];
    } finally {
        foreach ($saved as $name => [$server, $env, $put]) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
            if ($put !== false) {
                putenv("{$name}={$put}");
            }
        }
    }
}

it('sends the cookies Secure wherever the app is served, unless the server says otherwise', function (?string $appEnv, ?string $flag, bool $secure) {
    expect(scsSecure($appEnv, $flag))->toBe($secure);
})->with([
    'production' => ['production', null, true],
    'staging' => ['staging', null, true],
    'no APP_ENV, so production' => [null, null, true],
    'a developer\'s machine' => ['local', null, false],
    'tests' => ['testing', null, false],
    'production, the server turning it off' => ['production', 'false', false],
    'a developer\'s machine on HTTPS' => ['local', 'true', true],
]);

it('leaves the variables as they were', function () {
    $before = [getenv('APP_ENV'), $_ENV['APP_ENV'] ?? null, $_SERVER['SESSION_SECURE_COOKIE'] ?? null];
    scsSecure('production', 'true');

    expect([getenv('APP_ENV'), $_ENV['APP_ENV'] ?? null, $_SERVER['SESSION_SECURE_COOKIE'] ?? null])->toBe($before);
});
