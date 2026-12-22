# Testing

All suites run in CI on every pull request (`.github/workflows/test.yml`).

## Unit tests (no WordPress needed)

```sh
npm run test:unit      # Jest, src/**/*.test.ts
composer test:php      # PHPUnit + WP_Mock, tests/Unit/
```

## Integration and e2e tests (wp-env)

These run against a real WordPress in Docker. Build first, then start
[wp-env](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/):

```sh
npm run build && composer install
npm run env:start
npm run test:php:integration   # WordPress test suite, tests/Integration/
npm run test:e2e               # Playwright, tests/e2e/
```

The e2e suite simulates the lahjoitin backend with a mu-plugin
(`tests/e2e/mu-plugins/`): organization slug `e2e-ok` has providers enabled,
any other `e2e-*` slug behaves as an unreachable backend. On failure, traces
land in `tests/e2e/artifacts/` (`npx playwright show-trace <trace.zip>`).

First-time e2e setup: `npx playwright install chromium`.

## Local webhook test

If the integration suite deactivated Lahjoitin, run
`npx wp-env run tests-cli wp plugin activate wp-lahjoitin` first.

In the [wp-env test admin](http://localhost:8889/wp-admin/), set the organization
slug to `demo` under **Settings → Lahjoitukset → General**. Under **Webhooks**,
enable the receiver, set a local-only signing secret such as
`whsec_paikallinen_testiavain_1234567890_abcdefghijk` and save.

```sh
npx wp-env run tests-cli wp fame-lahjoitukset webhooks send-test donation.completed -- \
  --campaign=testikampanja --yes \
  --exec='WP_CLI::add_hook("after_wp_load", static fn () => add_filter("rest_url", static fn ($url) => str_replace("http://localhost:8889", "http://tests-wordpress", $url)));'
```

With no site listeners registered, the wp-env mu-plugin adds a listener only
for signed `donation.completed` samples marked with `data._lahjoitin_test: true`.
It runs only during that request, so **Registered listeners** stays empty.

- Expect `HTTP 200 processed` and **Done** under **Recent webhook events**.
- Replace `donation.completed` with `recurring_donation.started` to test the missing listener response (`HTTP 503`).

## Block version check

WordPress uses the `version` in each `block.json` as the `?ver=` value of the
block stylesheets. When the CSS of a block changes, change its `version` too.
Otherwise browsers and CDNs can keep the old CSS after a release.

On pull requests, the `block-versions` CI job fails when a `.css` file in
`src/Blocks/<block>/` changes but the `version` of that block does not.
