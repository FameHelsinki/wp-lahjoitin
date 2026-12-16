# Lahjoitin webhooks in WordPress

The Lahjoitin plugin can verify and process outgoing Lahjoitin webhook events. Register a listener in a companion plugin, an mu-plugin or other site code to act on an event. The receiver works with the existing backend webhook contract and with any donation form that submits to Lahjoitin.

## Set up a receiver

1. Set the organization slug under **Settings → Lahjoitukset → General**.
2. Open **Webhooks** on the same settings page. Enable the receiver and copy its endpoint URL. With pretty permalinks, the path is `/wp-json/fame-lahjoitukset/v1/webhooks/receive`.
3. In the Lahjoitin Dashboard for that organization, create a webhook with that URL and select the event types you need. Copy the generated signing secret into the WordPress Webhooks settings, or set it in the server configuration. The Dashboard shows the secret only when creating or rotating it.
4. Send a test donation from a staging environment and check **Recent webhook events** and **Tools → Scheduled Actions**. The production endpoint must be reachable over HTTPS without redirects.

If your site restricts anonymous REST requests, allow only the resolved webhook route for POST requests. The helper `Fame\WordPress\Lahjoitukset\Webhooks\is_webhook_request()` can be used in a site's `rest_authentication_errors` gate. The receiver verifies the signature for every request. Staging HTTP Basic Auth also needs an exception for the endpoint.

On sites using HyperDB or LudicrousDB, route all Lahjoitin webhook tables to the same writable MySQL or MariaDB database. Check the Webhooks status page before enabling deliveries. It reports when the receiver cannot get a compatible write connection.

Settings supplied as PHP constants override environment variables, which override values in WordPress. The admin screen shows when a field is controlled by the server.

| Constant or environment variable | Value |
| --- | --- |
| `FAME_LAHJOITUKSET_WEBHOOKS_ENABLED` | Boolean, off by default |
| `FAME_LAHJOITUKSET_WEBHOOKS_SECRET` | The endpoint's `whsec_…` secret |
| `FAME_LAHJOITUKSET_WEBHOOKS_CAMPAIGNS` | Comma-separated campaign identifiers |
| `FAME_LAHJOITUKSET_WEBHOOKS_INCLUDE_UNCAMPAIGNED` | Boolean, off by default |
| `FAME_LAHJOITUKSET_WEBHOOKS_LOG_DAYS` | Days to retain event rows, 90 by default and at least 3 |

The optional event type allowlist is configured in WordPress. A blank list accepts all types. A blank campaign list with **Include donations without a campaign** off accepts all campaigns and events that omit the campaign field. Otherwise, both campaign identifiers are normalized to NFC and matched with their exact letter case. The checkbox also accepts events whose `data.campaign` is explicitly `null`. Select the checkbox with an empty list to accept only campaignless donations. An omitted `campaign` field has no campaign classification, so a restricted receiver skips it.

Campaign identifiers can be entered directly in WordPress. Creating a campaign in the Lahjoitin Dashboard is optional. The Dashboard configures the destination and event subscriptions. The backend sends the full event to each subscribed destination in an organization, then WordPress applies its own campaign filter before storing anything.

## Event contract and delivery

Each signed JSON event includes `version` (currently `1`), `id`, `type`, `organization.slug` and a `data` object. The receiver accepts new event types using the same format. Listeners should validate the fields they use.

- `donation.completed` signals a successful one-time donation or membership payment.
- `recurring_donation.started` signals a confirmed recurring agreement. `recurring_donation.charged` means the provider accepted an individual charge. MobilePay may collect the payment later.
- `recurring_donation.updated` signals a change to the amount or charge day. `recurring_donation.cancelled` signals cancellation. Both omit `data.campaign`, so campaign-filtered receivers skip them.

Events can arrive out of order. Use the event ID to recognize repeat deliveries.

| HTTP result | Meaning | Backend retries |
| --- | --- | --- |
| `202 queued` | Event and its listener work were saved | No |
| `202 waiting_listener` | Event was saved and is waiting for a listener to be queued | No |
| `200 duplicate` | The event ID was already accepted | No |
| `200 ignored` | Filtered out | No |
| `400` | Invalid JSON or envelope | Yes |
| `401` | Missing, invalid or expired signature | Yes |
| `409` | Organization mismatch | Yes |
| `413` | Body exceeds 64 KiB | Yes |
| `503` | Receiver configuration, storage or acceptance check failed | Yes |

The backend treats any `2xx` as delivered and retries other responses up to its configured attempt limit. After a successful acknowledgement, WordPress owns retries. The response carries `Cache-Control: private, no-store`.

## Register listeners

Attach your registration callback when the plugin loads. Lahjoitin fires the registration hook on WordPress `init` on every request, including background workers. Use a stable listener name. The registry supports an exact event type or `*` for all events. If the same name is registered both for a specific type and for `*`, the specific listener handles that type.

```php
use Fame\WordPress\Lahjoitukset\Webhooks\Event;
use Fame\WordPress\Lahjoitukset\Webhooks\Registry;

add_action('fame_lahjoitukset_webhooks/register', static function (Registry $registry): void {
    $registry->listen('donation.completed', 'site.update_crm', static function (Event $event): void {
        $email = $event->get('donor.email');
        if (!is_string($email) || $email === '' || $event->get('_lahjoitin_test') === true) {
            return;
        }

        // Update the CRM using $event->id() as its idempotency key.
    });
});
```

`Event` provides `id()`, `type()`, `organizationSlug()`, `campaign()`, `hasCampaign()`, `data()`, `get('dot.path')`, and `receivedAt()` (UTC). Use `hasCampaign()` when explicit null must be distinguished from an omitted field.

A normal return completes the listener. A thrown exception or a returned `WP_Error` retries that listener after 1 minute, 5 minutes, 30 minutes, 2 hours and 12 hours. Throw `Fame\WordPress\Lahjoitukset\Webhooks\PermanentFailure` to stop automatic retries. If a worker stops and the listener may already have run, the event is marked **Needs review**. Verify the outcome in the connected system before retrying. A temporary database error while loading the event can be retried before calling the listener. When the listener has returned, WordPress retries saving its result for about 18 seconds and then up to three more times over about 20 minutes in the `fame_lahjoitukset_webhooks_record_result` action. These retries save the result only and never run the listener again. A result saved late for the same attempt resolves **Needs review**. Use the event ID as an idempotency key for external side effects where possible.

| Hook | Arguments and purpose |
| --- | --- |
| `fame_lahjoitukset_webhooks/register` | `Registry`. Attach the callback during plugin load. Lahjoitin fires it on WordPress `init`. |
| `fame_lahjoitukset_webhooks/accept` | `bool, Event`. Optional final acceptance filter after the configured filters. Runs in the request, so keep it fast. |
| `fame_lahjoitukset_webhooks/received`, `fame_lahjoitukset_webhooks/received/{type}` | `Event`. Background observer actions without automatic retries. Use named listeners for work that must be retried independently. |
| `fame_lahjoitukset_webhooks/retry_delays` | `int[], string`. Backoff in seconds and listener name. An empty list means no automatic retry. |
| `fame_lahjoitukset_webhooks/failed` | `string $eventId, string $eventType, string $listener, string $errorCode`. Reports a terminal failure or an attempt that needs review using event metadata only. |
| `fame_lahjoitukset_webhooks/endpoint_url` | `string`. Overrides the displayed URL, for example in a local development environment. |

## Operations

Action Scheduler runs the jobs and periodically checks the stored work for missed scheduling or expired worker claims. On sites that disable WP-Cron, schedule `wp action-scheduler run --group=fame-lahjoitukset-webhooks` with the system scheduler. Check both the WordPress event log and Scheduled Actions.

- **Waiting for listeners** means the receiver accepted the event before a handler was registered. Once you have registered one, choose **Queue listeners** to assign the listeners currently registered for that event type. You have up to seven days from when the event was received.
- **Failed** events can be retried. Listeners that already completed stay complete.
- **Needs review** means a listener stopped without a confirmed outcome. Wait until the one-hour review hold ends and any queued or running result write for the original attempt finishes. Check the outcome in the connected system before choosing **Retry after verifying outcome**. A retry transfers the job to a new attempt, and a result from the stopped attempt can only be saved while it still owns the job.

```sh
wp fame-lahjoitukset webhooks status
wp fame-lahjoitukset webhooks events --status=waiting_listener
wp fame-lahjoitukset webhooks events --status=failed
wp fame-lahjoitukset webhooks events --status=needs_review
wp fame-lahjoitukset webhooks retry EVENT_ID
wp fame-lahjoitukset webhooks retry EVENT_ID --confirm-review
wp fame-lahjoitukset webhooks send-test donation.completed --campaign=example
```

`send-test` sends a signed sample to the site's own endpoint. Registered listeners can run on a sample. The sample has no donor information and provides `data._lahjoitin_test` so listeners can skip external effects.

`retry` queues listeners for a waiting event, or requeues failed listener work. For a `needs_review` event, verify the external outcome and use `--confirm-review` to explicitly retry it.

When every job for an event completes successfully, WordPress clears the event body as part of saving the final result. For any event still waiting, queued, failed or under review, the body remains usable for up to seven days from receipt. After that cutoff, WordPress blocks new listener runs and manual retries for the event. Daily cleanup clears expired bodies, including while the receiver is disabled. Metadata stays in the event log for the configured retention period and supports duplicate detection during that period. Keep event metadata for at least three days to cover normal backend redeliveries. A log retention shorter than seven days also limits the lifetime of the event body. Keep request-body and SQL query logging off for this endpoint where site diagnostics might otherwise record a payload.

Disabling the module pauses listener processing and failure notifications. WordPress still saves known outcomes of earlier attempts. Cleanup marks expired queued or claimed jobs as failed with `payload_expired` and queues their metadata notifications. A listener already running can still record its result. Once the receiver is enabled, repair delivers queued notifications while the corresponding event metadata is still retained. A worker claims each notification before calling the hook. If the worker stops between these steps, the hook may be missed and the result remains in the event log.

The Webhooks page warns if an expired body remains after one daily cleanup interval plus two hours, or if a completed event still has a body. A failure to expire event bodies logs the fixed code `payload_expiry_failed`. A failure to delete event log rows past their retention logs `log_cleanup_failed`. Cleanup of bodies that have no pending or claimed jobs commits separately from the transaction that expires jobs and queues their notifications.

Uninstall deletes the module's tables and options, then removes its scheduled actions. If WordPress cannot verify that the scheduler group is empty after retrying, it logs `scheduled_action_delete_failed`. Check the `fame-lahjoitukset-webhooks` group in Action Scheduler for remaining actions.

When replacing an existing site-specific receiver, prefer changing the URL of its existing Dashboard webhook once the new receiver and secret are configured. Account for requests already in flight and processed events before switching. Test the switch in staging first.
