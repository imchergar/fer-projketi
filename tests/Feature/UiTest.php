<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The UI is a thin, logic-free vanilla-JS client over the already
 * extensively tested /api/* endpoints (see tests/Feature/Core and
 * tests/Feature/Ticketing) - there is no business logic living in it to
 * unit test. What's worth asserting here is that the page itself still
 * renders and wires up to its static assets, so a future change can't
 * silently break the page Laravel serves at "/".
 */
class UiTest extends TestCase
{
    public function test_the_home_page_renders_the_test_harness(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('CRM', false)
            ->assertSee('eventsGrid', false)
            ->assertSee('loginBtn', false)
            ->assertSee('assets/app.js', false)
            ->assertSee('assets/app.css', false);
    }

    public function test_the_static_assets_referenced_by_the_page_exist(): void
    {
        $this->assertFileExists(public_path('assets/app.js'));
        $this->assertFileExists(public_path('assets/app.css'));
    }
}
