<?php

use Tests\DatabaseTestCase;
use Tests\StaffDatabaseTestCase;
use Tests\TestCase;

/*
| Feature and unit tests boot the application. Database tests also need
| PostgreSQL (tests/DatabaseTestCase.php). Architecture tests read the code
| base only and need no application.
*/

pest()->extend(TestCase::class)->in('Feature', 'Unit');

pest()->extend(DatabaseTestCase::class)->group('database')->in('Database');

pest()->extend(StaffDatabaseTestCase::class)->group('database')->in('Staff');
