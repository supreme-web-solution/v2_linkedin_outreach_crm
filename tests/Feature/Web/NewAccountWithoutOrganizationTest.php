<?php

namespace Tests\Feature\Web;

use App\Http\Middleware\EnsureWorkspace;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * A brand-new account has no workspace yet (the extension or onboarding creates it).
 * Every page a signed-in person can open must still load, never crash.
 */
class NewAccountWithoutOrganizationTest extends TestCase
{
    use RefreshDatabase;

    /** Pages that are not part of the signed-in app, or that leave the app. */
    private const SKIP = ['/logout', '/sanctum', '/storage', '/up', '/horizon', '/telescope', '/_', '/api', '/oauth', '/auth', '/webhooks', '/cron'];

    /** @return list<string> */
    private function pages(): array
    {
        $pages = [];
        foreach (Route::getRoutes() as $route) {
            $uri = '/'.ltrim($route->uri(), '/');
            if (! in_array('GET', $route->methods(), true) || str_contains($uri, '{')) {
                continue;
            }
            if (! in_array('auth', $route->gatherMiddleware(), true)) {
                continue;
            }
            foreach (self::SKIP as $prefix) {
                if (str_starts_with($uri, $prefix)) {
                    continue 2;
                }
            }
            $pages[] = $uri;
        }

        return array_values(array_unique($pages));
    }

    public function test_every_page_loads_for_an_account_with_no_organization(): void
    {
        // Accounts now get a workspace on their first page; switch that off to prove the pages cope without one.
        $this->withoutMiddleware(EnsureWorkspace::class);
        Http::preventStrayRequests();
        Http::fake();

        $user = User::factory()->create(['current_organization_id' => null]);
        $this->actingAs($user);

        $crashed = [];
        foreach ($this->pages() as $uri) {
            $response = $this->get($uri);
            if ($response->getStatusCode() >= 500) {
                $crashed[$uri] = $response->getStatusCode().' '.($response->exception ? $response->exception::class.': '.$response->exception->getMessage() : '');
            }
        }

        $this->assertSame([], $crashed, "Pages that crash for a new account:\n".print_r($crashed, true));
    }
}
