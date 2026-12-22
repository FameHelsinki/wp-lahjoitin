# Lahjoitin webhooks in WordPress

The receiver verifies events from Lahjoitin and runs the site's registered listeners during the webhook request. A listener in a companion plugin, an mu-plugin or other site code decides what to do with an event.

## Set up a receiver

1. Set the organization slug under **Settings → Lahjoitukset → General**.
2. Open **Webhooks**, enable the receiver and copy its endpoint URL. With pretty permalinks, the path is `/wp-json/fame-lahjoitukset/v1/webhooks/receive`.
3. In the Lahjoitin Dashboard for that organization, create a webhook with that URL and select the event types to send. Copy its signing secret to the receiver or supply it through the server configuration. The production URL must be reachable over HTTPS without redirects.
4. Register a listener, send a test donation in staging and check **Recent webhook events**.

If your site restricts anonymous REST requests, allow POST requests to the resolved webhook route using `Fame\WordPress\Lahjoitukset\Webhooks\is_webhook_request()`. The receiver verifies the HMAC-SHA256 signature, timestamp and organization.

PHP constants override environment variables, which override the WordPress settings.

| Constant or environment variable | Value |
| --- | --- |
| `FAME_LAHJOITUKSET_WEBHOOKS_ENABLED` | Boolean, off by default |
| `FAME_LAHJOITUKSET_WEBHOOKS_SECRET` | Signing secret for this endpoint |

## Events

Each signed JSON event includes `version` (currently `1`), `id`, `type`, `organization.slug` and a `data` object. Events can arrive out of order. The event ID stays the same across delivery attempts. The receiver accepts IDs of 1–36 visible ASCII characters.

- `donation.completed` signals a successful one-time donation or membership payment.
- `recurring_donation.started` signals a confirmed recurring agreement. `recurring_donation.charged` means the provider accepted an individual charge. MobilePay may collect the payment later.
- `recurring_donation.updated` signals a change to the amount or charge day. `recurring_donation.cancelled` signals cancellation. Both omit `data.campaign`.

## Register a listener

Attach the registration callback during plugin load. WordPress calls it on `init` when the receiver is enabled. Register a stable name for an exact event type or for `*`. If the same name matches both, the exact type takes precedence.

Use a unique name per event type, such as `site.thank_you_email`. Start with a lowercase ASCII letter and use up to 64 characters from `a-z`, `0-9`, `_` and `.`. A duplicate or invalid registration triggers an admin warning and a `503` response before any listener runs.

WordPress records the matching listener names when it first accepts an event. Enabling a CRM plugin later does not add its listener to that receipt. Keep each listener registered under its original name until its work is complete. If an unfinished listener is missing or renamed, WordPress returns `503` on redelivery.

Each subscribed endpoint receives the full event. Each listener decides which campaigns to handle. This example sends a thank-you email only for `testikampanja`.

```php
use Fame\WordPress\Lahjoitukset\Webhooks\Event;
use Fame\WordPress\Lahjoitukset\Webhooks\Registry;

add_action('fame_lahjoitukset_webhooks/register', static function (Registry $registry): void {
    $registry->listen('donation.completed', 'site.thank_you_email', static function (Event $event): void {
        if ($event->getCampaign() !== 'testikampanja') {
            return;
        }

        $email = $event->get('donor.email');
        if (!is_string($email) || $email === '' || $event->get('_lahjoitin_test') === true) {
            return;
        }

        if (!wp_mail($email, 'Thank you for your donation', 'We received your donation.')) {
            throw new \RuntimeException('mail_failed');
        }
    });
});
```

Use `getId()`, `getType()`, `getOrganizationSlug()` and `getReceivedAt()` for event metadata. `$event->getData()` returns the full `data` array. Use `$event->get('donor.email')` to read a nested field.

`$event->getCampaign()` returns the campaign identifier exactly as sent, or `null`. The comparison above is case-sensitive. Use `$event->hasCampaign()` to distinguish an explicit `null` (no campaign) from an omitted field (unknown campaign).

An early return marks only that listener as done. Other listeners still run. Leave the HTTP response to the receiver. Avoid printing output or calling `exit` or `wp_send_json()`.

A listener signals failure by returning a `WP_Error` or throwing an exception. A plain `false` counts as success, so the example turns a failed `wp_mail()` call into an exception. Use the event ID as an idempotency key in the connected system whenever possible. A slow integration can use its own queue and return success once it has durably saved the work.

## Delivery and retries

Lahjoitin waits 10 seconds for the entire request and treats any `2xx` as delivered. For other responses or timeouts, it makes up to eight attempts in total, normally over about 41.5 hours. If all attempts fail, Lahjoitin marks the delivery as failed. A listener may still finish after a timeout.

On redelivery, WordPress retries a listener marked `failed` and skips listeners that already succeeded. A listener can remain `running` (**Started (outcome unconfirmed)**) if execution stopped or WordPress could not record a successful result. While that status persists, WordPress returns `503` on redelivery and skips that listener. Check the connected system for the event. Only add a missing CRM entry manually once the original run has stopped and you have confirmed the entry was never created.

| HTTP result | Meaning |
| --- | --- |
| `200 processed` | All matching listeners finished, including any that returned early |
| `200 duplicate` | This event was already processed |
| `200 ignored` | The site's registered listeners handle other event types |
| `400`, `401`, `409`, `413` | Invalid event, invalid or expired signature, wrong organization, or body over 64 KiB |
| `503` | The receiver could not confirm completion, including when no listeners are registered |

If the PHP error log contains `Lahjoitin Webhooks: receipt_storage_failed`, check that WordPress can create, write to and read the webhook receipt table.

WordPress tracks each listener's result by organization, event ID and listener name. Daily cleanup removes records older than three days. A delivery received after cleanup can run the listeners again, including a backend retry delayed by an outage. The event body stays in memory during the request. Site listeners and site-wide diagnostics control any additional storage or logging.

## WP-CLI

```sh
wp fame-lahjoitukset webhooks status
wp fame-lahjoitukset webhooks events
wp fame-lahjoitukset webhooks send-test donation.completed --campaign=testikampanja
```

`send-test` sends a signed sample to the site's own receiver. The sample contains no donor information and sets `data._lahjoitin_test` so listeners can skip external effects.
