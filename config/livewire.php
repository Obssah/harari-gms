<?php

return [

    /*
    | Livewire temporary uploads, on the staff site only (ADR-0028, Q175).
    | A file a member of staff picks in a dialog waits here, as it came, until
    | the action seals it into the quarantine bucket and deletes it.
    |
    | - disk: the staff-web VM's own private disk (storage/app/private),
    |   never the object store; staff-edge keeps a session on one VM.
    | - rules: the evidence limit, 5 MB (EvidenceLimits::MAX_BYTES), so a
    |   larger file is refused before it is written.
    | - preview_mimes: none, so no signed preview URL ever serves a waiting
    |   file back.
    | - max_upload_time: minutes a signed upload URL stays valid.
    | - Livewire deletes files older than a day on each upload; the
    |   gms:upload-temp-sweep command, from cron on each staff-web VM, deletes
    |   those older than 15 minutes.
    */

    'temporary_file_upload' => [
        'disk' => 'local',
        'rules' => ['required', 'file', 'max:5120'],
        'directory' => 'livewire-tmp',
        'middleware' => 'throttle:30,1',
        'preview_mimes' => [],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],

];
