<?php

return [

    /*
    | The reverse proxies whose X-Forwarded-For and X-Forwarded-Proto are
    | believed (architecture.md §3, §6): citizen-edge on the citizen site,
    | staff-edge on the staff site. A comma-separated list of addresses or
    | CIDRs. Empty means none: the connecting address is the client.
    |
    | Never "*". The GMS trusts only its own reverse proxies, never a CDN.
    */

    'proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('GMS_TRUSTED_PROXIES', '')),
    ))),

];
