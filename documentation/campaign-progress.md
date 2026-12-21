# Campaign progress block

The `famehelsinki/campaign-progress` block shows how much a campaign has raised.
Use it in the donation form or anywhere on a page. Each block shows one campaign,
which the editor selects in the block settings.

## Data flow

- Editor: the campaign list comes from the WordPress REST route
  `fame-lahjoitukset/v1/campaigns`, which calls the backend.
- Website: PHP reserves space for the enabled rows with a static loading
  placeholder hidden from screen readers. The view script calls
  `GET {backend}/campaigns/{slug}` in the browser, one time for all blocks on the
  page. A page cache cannot freeze the numbers.

Only public campaigns that are not archived are available. If the campaign is not
in the list, or if the request fails, the block is hidden and the donation form
continues to work.

A campaign without a goal shows the amount raised, without a bar and percentage.

The placeholder reduces layout shifts, but its height is an estimate. Content
below the block can still move if a long campaign name or amount wraps, or if
the campaign has no goal or end date.

## Styles

The campaign name uses the form's section label size, color and weight.
The percentage uses the same color as the filled bar. When choosing the form's
primary color or overriding the fill color, make sure the percentage has
sufficient contrast against the block's background.

Themes can override the following CSS custom properties.

| Property | Default |
|---|---|
| `--fame-progress-fill` | Primary color of the form, or the text color |
| `--fame-progress-track` | Fill color at 20% opacity |
| `--fame-progress-height` | `0.75rem` |
| `--fame-progress-radius` | Border radius of the form, or `0` |

If the site uses a Content Security Policy, `connect-src` must allow the backend host.
