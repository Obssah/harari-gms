<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing: none (ASVS V3.4.2; issue #775; Q219)
|--------------------------------------------------------------------------
|
| Neither site answers a cross-origin request with CORS headers. The
| citizen front end calls /api/v1 from its own origin, and the mobile app
| is not a browser, so no other origin needs to read an answer. Laravel's
| default, used while this file was missing, allowed every origin ("*")
| on api/*. With no paths here, HandleCors adds no Access-Control-* header
| to any answer, and a browser keeps other sites from reading them.
|
*/

return [

    'paths' => [],

    'allowed_methods' => [],

    'allowed_origins' => [],

    'allowed_origins_patterns' => [],

    'allowed_headers' => [],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
