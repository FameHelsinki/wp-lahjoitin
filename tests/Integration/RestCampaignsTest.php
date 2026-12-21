<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Tests\Integration;

use Fame\WordPress\Lahjoitukset\Rest;
use Fame\WordPress\Lahjoitukset\Settings;
use WP_REST_Request;
use WP_UnitTestCase;

final class RestCampaignsTest extends WP_UnitTestCase
{
    /** @var string[] */
    private array $requestedUrls = [];

    private function mockBackend(int $code, mixed $body, string $slug = 'test-org'): void
    {
        update_option('slug', $slug);
        add_filter('pre_http_request', function ($preempt, $args, $url) use ($code, $body) {
            $this->requestedUrls[] = $url;

            return [
                'headers' => [],
                'body' => json_encode($body),
                'response' => ['code' => $code, 'message' => ''],
                'cookies' => [],
                'filename' => null,
            ];
        }, 10, 3);
    }

    /**
     * Calls the controller with new settings. The registered instance keeps the
     * slug in memory, which would leak into other tests.
     */
    private function request(): \WP_REST_Response
    {
        $result = (new Rest(new Settings()))->getCampaigns();

        return is_wp_error($result) ? rest_convert_error_to_response($result) : $result;
    }

    public function testSubscriberIsForbidden(): void
    {
        wp_set_current_user(static::factory()->user->create(['role' => 'subscriber']));
        $request = new WP_REST_Request('GET', '/fame-lahjoitukset/v1/campaigns');

        $this->assertSame(403, rest_get_server()->dispatch($request)->get_status());
    }

    public function testReturnsValidCampaignsFromBackend(): void
    {
        $campaign = ['machine_name' => 'Kevät 2026', 'name' => 'Spring', 'current_amount' => '10.00'];
        $this->mockBackend(200, [$campaign, ['invalid' => true], 'text']);

        $response = $this->request();

        $this->assertSame(200, $response->get_status());
        $this->assertSame([$campaign], $response->get_data());
        $this->assertSame(['https://api.lahjoitin.fi/campaigns/test-org'], $this->requestedUrls);
    }

    public function testEmptyListIsNotAnError(): void
    {
        $this->mockBackend(200, []);

        $response = $this->request();

        $this->assertSame(200, $response->get_status());
        $this->assertSame([], $response->get_data());
    }

    public function testBackendFailureIsAnError(): void
    {
        $this->mockBackend(500, ['error' => 'boom']);

        $this->assertSame(502, $this->request()->get_status());
    }

    public function testMissingSlugIsAnError(): void
    {
        $this->mockBackend(200, [], '');

        $this->assertSame(502, $this->request()->get_status());
        $this->assertSame([], $this->requestedUrls);
    }
}
