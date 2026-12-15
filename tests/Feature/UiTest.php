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
            ->assertSee('Fer', false)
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

    /**
     * The redirect-based payment flow (router() in app.js) needs all three
     * pages to actually be navigable - they all serve the same shell, but
     * a typo in routes/web.php would 404 one of them silently until someone
     * clicked through the flow by hand.
     */
    public function test_all_payment_flow_pages_are_navigable(): void
    {
        foreach (['/placanje', '/placanje/uspjeh', '/placanje/otkazano'] as $path) {
            $this->get($path)->assertOk()->assertSee('paymentPage', false);
        }
    }
}
