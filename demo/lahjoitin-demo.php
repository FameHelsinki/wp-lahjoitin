<?php

/**
 * Plugin Name: Lahjoitin demo
 * Description: Demo content and a simulated lahjoitin backend for WordPress Playground. Never install on a real site.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

const LAHJOITIN_DEMO_SLUG = 'demo';

/**
 * Route the plugin's backend calls to this site instead of api.lahjoitin.fi.
 *
 * The plugin reads FAME_BACKEND_URL on every call, so both the providers
 * lookup and the browser-side donation POST end up in the mocks below. No
 * request ever leaves the Playground.
 */
add_action('init', static function (): void {
    putenv('FAME_BACKEND_URL=' . untrailingslashit(get_rest_url(null, 'lahjoitin-demo/v1')));
}, 0);

/**
 * Hide plugin updates. The demo may run an unreleased build, and "updating" it
 * to the latest release would replace the code being demonstrated.
 */
add_filter('site_transient_update_plugins', static function ($transient) {
    if (is_object($transient) && isset($transient->response)) {
        foreach (array_keys($transient->response) as $file) {
            if (str_ends_with($file, '/fame-lahjoitukset.php')) {
                unset($transient->response[$file]);
            }
        }
    }

    return $transient;
});

/**
 * Answer the server-side `/providers/{slug}` lookup without a loopback request.
 */
add_filter('pre_http_request', static function ($preempt, $args, $url) {
    if (!str_ends_with((string) $url, '/providers/' . LAHJOITIN_DEMO_SLUG)) {
        return $preempt;
    }

    return [
        'headers' => [],
        'body' => (string) wp_json_encode([
            ['provider' => 'checkout', 'types' => ['single', 'recurring']],
            ['provider' => 'mobilepay', 'types' => ['single']],
        ]),
        'response' => ['code' => 200, 'message' => 'OK'],
        'cookies' => [],
        'filename' => null,
    ];
}, 10, 3);

/**
 * Campaigns for the progress block, in the shape of `/campaigns/{slug}`.
 *
 * @return list<array<string, mixed>>
 */
function lahjoitin_demo_campaigns(): array
{
    return [[
        'machine_name' => 'Emergency relief',
        'name' => 'Emergency relief',
        'target_amount' => '20000.00',
        'current_amount' => '13450.00',
        'donor_count' => 284,
        'external_amount' => '0.00',
        'external_donor_count' => 0,
        'end_date' => '2027-12-31',
        'is_closed' => false,
    ]];
}

/**
 * Answer the editor's `/campaigns/{slug}` lookup without a loopback request.
 */
add_filter('pre_http_request', static function ($preempt, $args, $url) {
    if (!str_ends_with((string) $url, '/campaigns/' . LAHJOITIN_DEMO_SLUG)) {
        return $preempt;
    }

    return [
        'headers' => [],
        'body' => (string) wp_json_encode(lahjoitin_demo_campaigns()),
        'response' => ['code' => 200, 'message' => 'OK'],
        'cookies' => [],
        'filename' => null,
    ];
}, 10, 3);

/**
 * Answer the progress block's request from the browser.
 */
add_action('rest_api_init', static function (): void {
    register_rest_route('lahjoitin-demo/v1', '/campaigns/(?P<slug>[a-z0-9-]+)', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => static fn(): WP_REST_Response => new WP_REST_Response(lahjoitin_demo_campaigns()),
    ]);
});

/**
 * Simulate the donation endpoint the form posts to.
 *
 * The real backend creates a payment and returns the provider's checkout URL.
 * Here we skip payment and send the donor straight to the thank-you page with
 * the submitted fields, so the whole form flow can be tried end to end.
 */
add_action('rest_api_init', static function (): void {
    register_rest_route('lahjoitin-demo/v1', '/donation/(?P<slug>[a-z0-9-]+)', [
        'methods' => 'POST',
        'permission_callback' => '__return_true',
        'callback' => static function (WP_REST_Request $request): WP_REST_Response {
            $data = (array) $request->get_json_params();

            $fields = ['type', 'amount', 'provider', 'campaign', 'due_date', 'first_name', 'last_name', 'email', 'address', 'postal_code', 'city', 'phone'];
            $args = ['lahjoitin_demo' => 1];
            foreach ($fields as $field) {
                if (isset($data[$field]) && is_scalar($data[$field]) && (string) $data[$field] !== '') {
                    $args[$field] = sanitize_text_field((string) $data[$field]);
                }
            }

            $custom_data = $data['custom_data'] ?? null;
            if (is_array($custom_data) && $custom_data) {
                $json = wp_json_encode((object) $custom_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (is_string($json) && strlen($json) <= 4096) {
                    $token = wp_generate_uuid4();
                    if (set_transient('lahjoitin_demo_data_' . $token, $json, 10 * MINUTE_IN_SECONDS)) {
                        $args['custom_data_token'] = $token;
                    }
                }
            }

            $thanks = (int) get_option('lahjoitin_demo_thanks_page');

            return new WP_REST_Response([
                'redirect_url' => add_query_arg(array_map('rawurlencode', $args), get_permalink($thanks) ?: home_url('/')),
            ]);
        },
    ]);
});

/**
 * Remind visitors that nothing is charged.
 */
add_filter('render_block_famehelsinki/donation-form', static function (string $html): string {
    $notice = sprintf(
        '<p class="lahjoitin-demo-notice" style="padding:.75em 1em;border-left:4px solid #f0b849;background:#fcf9e8;font-size:.9em;">%s</p>',
        esc_html__('Demo mode: no payment is made. Submitting the form shows the data that would be sent to lahjoitin.fi.', 'lahjoitin-demo')
    );

    return $notice . $html;
});

/**
 * Give the demo receipt a little more room for the JSON values.
 */
add_action('wp_enqueue_scripts', static function (): void {
    $thank_you_page = (int) get_option('lahjoitin_demo_thanks_page');
    if ($thank_you_page <= 0 || !is_page($thank_you_page)) {
        return;
    }

    wp_register_style('lahjoitin-demo-receipt', false, [], null);
    wp_enqueue_style('lahjoitin-demo-receipt');
    wp_add_inline_style('lahjoitin-demo-receipt', 'main { --wp--style--global--content-size: 685px; }');
});

/**
 * Show the submitted donation on the thank-you page.
 */
add_filter('the_content', static function (string $content): string {
    if (!is_page((int) get_option('lahjoitin_demo_thanks_page')) || empty($_GET['lahjoitin_demo'])) {
        return $content;
    }

    $labels = [
        'type' => 'Donation type',
        'amount' => 'Amount',
        'provider' => 'Payment provider',
        'campaign' => 'Campaign',
        'due_date' => 'Charge day',
        'first_name' => 'First name',
        'last_name' => 'Last name',
        'email' => 'Email',
        'address' => 'Address',
        'postal_code' => 'Postal code',
        'city' => 'City',
        'phone' => 'Phone',
    ];

    $readable = [
        'type' => ['single' => 'One-time', 'recurring' => 'Monthly'],
        'provider' => ['checkout' => 'Paytrail', 'mobilepay' => 'MobilePay'],
    ];

    $rows = '';
    foreach ($labels as $key => $label) {
        if (!isset($_GET[$key]) || !is_string($_GET[$key])) {
            continue;
        }

        $value = sanitize_text_field(wp_unslash($_GET[$key]));
        $value = $readable[$key][$value] ?? $value;
        if ($key === 'amount') {
            $value = number_format_i18n((int) $value / 100, 2) . ' €';
        }

        $rows .= sprintf(
            '<tr><th scope="row" style="text-align:right">%s</th><td>%s</td></tr>',
            esc_html($label),
            esc_html($value)
        );
    }

    $token = isset($_GET['custom_data_token']) && is_string($_GET['custom_data_token'])
        ? wp_unslash($_GET['custom_data_token'])
        : '';
    if (wp_is_uuid($token, 4)) {
        $json = get_transient('lahjoitin_demo_data_' . $token);
        if (is_string($json)) {
            $formatted = wp_json_encode(
                json_decode($json),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            $rows .= '<tr><th scope="row" style="text-align:right;vertical-align:top">Custom data</th><td>'
                . '<pre style="margin:0;font-size:0.875em;white-space:pre-wrap;overflow-wrap:anywhere"><code>'
                . htmlspecialchars(is_string($formatted) ? $formatted : $json, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</code></pre></td></tr>';
        }
    }

    return $content . '<figure class="wp-block-table"><table style="width:auto;overflow-wrap:anywhere"><tbody>'
        . $rows . '</tbody></table></figure>';
});

/**
 * Create the demo pages. Run once from the Playground blueprint.
 */
function lahjoitin_demo_install(): void
{
    update_option('slug', LAHJOITIN_DEMO_SLUG);
    update_option('permalink_structure', '/%postname%/');
    update_option('blogname', 'Lahjoitin demo');
    update_option('blogdescription', 'Donation forms for WordPress by lahjoitin.fi');

    // Skip the block editor welcome guide so visitors land straight on the form.
    update_user_meta(1, $GLOBALS['wpdb']->get_blog_prefix() . 'persisted_preferences', [
        'core/edit-post' => ['welcomeGuide' => false],
        'core' => ['welcomeGuide' => false],
        '_modified' => gmdate('c'),
    ]);

    $dir = __DIR__ . '/lahjoitin-demo';

    $thanks = lahjoitin_demo_page('Thank you!', 'thank-you', lahjoitin_demo_content("$dir/thank-you.html"), false);
    update_option('lahjoitin_demo_thanks_page', $thanks);

    $forms = [
        'simple' => lahjoitin_demo_page('Simple donation', 'simple-donation', lahjoitin_demo_content("$dir/simple.html")),
        'full' => lahjoitin_demo_page('All features', 'all-features', lahjoitin_demo_content("$dir/full.html")),
    ];

    $home = lahjoitin_demo_page('Lahjoitin demo', 'home', strtr(lahjoitin_demo_content("$dir/home.html"), [
        '{{simple}}' => esc_url(get_permalink($forms['simple'])),
        '{{full}}' => esc_url(get_permalink($forms['full'])),
    ]));

    update_option('show_on_front', 'page');
    update_option('page_on_front', $home);

    // Block themes fall back to the newest wp_navigation post in the header.
    $links = '';
    foreach ($forms as $id) {
        $links .= sprintf(
            '<!-- wp:navigation-link {"label":"%s","type":"page","id":%d,"url":"%s","kind":"post-type"} /-->',
            esc_attr(get_the_title($id)),
            $id,
            esc_url(get_permalink($id))
        );
    }
    wp_insert_post([
        'post_type' => 'wp_navigation',
        'post_status' => 'publish',
        'post_title' => 'Demo menu',
        'post_content' => $links,
    ]);

    flush_rewrite_rules();
}

/**
 * Read page content, pointing {{img:file}} placeholders at the theme's images.
 *
 * Ipsum, which the blueprint installs and activates, ships CC0 images for its
 * patterns, so the demo can use them without uploading anything.
 */
function lahjoitin_demo_content(string $file): string
{
    return (string) preg_replace_callback(
        '/\{\{img:([a-z0-9.-]+)\}\}/',
        static fn(array $m): string => esc_url(get_theme_file_uri('assets/images/' . $m[1])),
        (string) file_get_contents($file)
    );
}

/**
 * Insert a published page and return its ID.
 *
 * Pages that bring their own H1 use the theme's template without a title.
 */
function lahjoitin_demo_page(string $title, string $slug, string $content, bool $hideTitle = true): int
{
    return (int) wp_insert_post([
        'post_type' => 'page',
        'post_status' => 'publish',
        'post_author' => 1,
        'post_title' => $title,
        'post_name' => $slug,
        'post_content' => $content,
        'page_template' => $hideTitle ? 'page-no-title' : '',
    ], true);
}
