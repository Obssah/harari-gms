<?php

use Tests\TestCase;

/*
| Feature and unit tests boot the application. Architecture tests read the
| code base only and need no application.
*/

pest()->extend(TestCase::class)->in('Feature', 'Unit');
