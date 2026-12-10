<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Reboot the application as another site or process (ADR-0020).
     * Pass null to boot with GMS_SITE empty, which counts as unset; an
     * empty value also stops a developer's .env from filling it in.
     */
    protected function bootAsSite(?string $site): void
    {
        self::setSiteEnv($site);

        $this->refreshApplication();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // Restore the default from phpunit.xml for the next test.
        self::setSiteEnv('citizen');
    }

    protected static function setSiteEnv(?string $site): void
    {
        $site ??= '';

        $_ENV['GMS_SITE'] = $_SERVER['GMS_SITE'] = $site;
        putenv("GMS_SITE={$site}");
    }
}
