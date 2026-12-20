# Campaign progress block

The `famehelsinki/campaign-progress` block shows how much a campaign has raised.
Use it in the donation form or anywhere on a page. Each block shows one campaign,
which the editor selects in the block settings.

## Data flow

- Editor: the campaign list comes from the WordPress REST route
  `fame-lahjoitukset/v1/campaigns`, which calls the backend.
- Website: PHP renders an empty shell. The view script calls
  `GET {backend}/campaigns/{slug}` in the browser, one time for all blocks on the
  page. A page cache cannot freeze the numbers.

Only public campaigns that are not archived are available. If the campaign is not
in the list, or if the request fails, the block is hidden and the donation form
continues to work.

A campaign without a goal shows the amount raised, without a bar and percentage.

## Styles

Set these CSS custom properties in the theme:

| Property | Default |
|---|---|
| `--fame-progress-fill` | Primary color of the form, or the text color |
| `--fame-progress-track` | `transparent` |
| `--fame-progress-height` | `1rem` |
| `--fame-progress-radius` | Border radius of the form, or `0` |

If the site uses a Content Security Policy, `connect-src` must allow the backend host.
