<?php

/*
| ADR-0040: staging is open to anyone with the address, so the staff
| panels say on every page, the sign-in page first, that it is a test site.
*/

afterEach(function (): void {
    app()['env'] = 'testing';
});

it('says on the staff sign-in page of staging that it is a test site', function (): void {
    app()['env'] = 'staging';

    $this->get('/login')
        ->assertOk()
        ->assertSee('<p class="test-banner" role="note">', escape: false)
        ->assertSee(__('site.test_banner'));
});

it('shows no test banner on the staff site outside staging', function (): void {
    app()['env'] = 'local';

    $this->get('/login')->assertOk()->assertDontSee('test-banner', escape: false);
});

it('shows no test banner on the staff site of staging when GMS_TEST_BANNER is false (ADR-0041)', function (): void {
    app()['env'] = 'staging';
    config(['gms.test_banner' => false]);

    $this->get('/login')->assertOk()->assertDontSee('test-banner', escape: false);
});
