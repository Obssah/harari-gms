<?php

return [

    /*
    | Staff passwords (ADR-0023) and recovery codes: Argon2id.
    |
    | No rehash on sign-in: before sign-in the staff role may not change any
    | credential (row-level security on access.staff_users). Parameters are
    | raised by asking staff to change their password, not silently.
    */

    'driver' => env('HASH_DRIVER', 'argon2id'),

    'argon' => [
        'memory' => (int) env('ARGON_MEMORY', 65536),
        'threads' => (int) env('ARGON_THREADS', 1),
        'time' => (int) env('ARGON_TIME', 4),
        'verify' => true,
    ],

    'rehash_on_login' => false,

];
