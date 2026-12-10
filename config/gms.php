<?php

return [

    /*
    | Which site or process this deployment is (ADR-0020, architecture.md §3).
    | One codebase and one build artefact; the value is set per server.
    |
    | citizen   - the citizen site and /api/v1 (Blade, ADR-0021)
    | staff     - the staff and admin panels (Filament, ADR-0022)
    | worker    - queue workers
    | sender    - the notification sender (queue "notify" only)
    | scheduler - the scheduler
    |
    | There is no default. An HTTP request on a deployment without a valid
    | value fails closed (App\Support\Site::current()).
    */

    'site' => env('GMS_SITE'),

    /*
    | The key manager adapter (architecture.md §4, §7): "local" in
    | development and tests only. No default: unset, every use fails closed.
    */

    'key_manager' => env('GMS_KEY_MANAGER'),

];
