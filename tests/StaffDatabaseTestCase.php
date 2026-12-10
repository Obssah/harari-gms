<?php

namespace Tests;

/**
 * Staff-site tests against PostgreSQL: the application boots as
 * GMS_SITE=staff before the test transaction starts, so the staff panel is
 * registered and every query is rolled back afterwards.
 */
abstract class StaffDatabaseTestCase extends DatabaseTestCase
{
    protected function setUp(): void
    {
        self::setSiteEnv('staff');

        parent::setUp();
    }
}
