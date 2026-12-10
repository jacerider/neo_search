# Neo | Search

Configurable quick search / typeahead bound to text inputs. As a user types,
results are fetched from a permission-aware JSON endpoint and rendered below
the input — either as a dropdown list anchored to the input or as a full-width
panel of grouped cards.

Both the quick-search panel and the full results page get their markup from
single directory components, so layout and styling live in Twig rather than in
JavaScript or an override stylesheet:

- **`search_quick`** — the typeahead panel body, rendered server-side per query.
- **`search_list`** — a flat search-results page body, placed by an editor.

Both declare `neo_install: true`, so **installing this module copies them into
your default theme and points the quick search at that copy** — you are editing
your own markup from the first request. Your copy is never overwritten;
`drush neo:alchemist:eject <id> --force` restores the module's version if you
want to start over. See [Theming](#theming).

## Full search page (turnkey)

```
drush neo:search:setup -y
```

One command provisions everything a site's search story needs, detecting what
already exists (re-running is a no-op): the search_api index is chosen (or
prompted), index footguns are fixed with consent (datasources set to index no
languages, missing highlight processor, missing bundle-property fields for
type badges), a headless `search` view is generated from a shipped template
(full pager, tag-based cache, exposed `?s=` fulltext filter, per-datasource
type-label fields merged for the component's badge), the theme copies of
`search_list` and `search_quick` are confirmed (they land at install; re-runs
never touch them), the `search_list`
saved binding is created against `<theme>:search_list`, an Alchemist-owned node
takes `/search` (via
`neo:alchemist:views-page` when a views page display owns the path), the
quick-search variation is created, and permissions (`use neo_search`, plus
`view vocabulary labels` when terms are indexed — vocabulary labels are
access-checked when badges render) are granted. Site builders then style the
page through the node's normal Layout editor.

## Configuration

`/admin/config/neo/search` — base settings plus named **variations** (the
neo_settings pattern). Each variation is one quick search instance:

- **Binding**: CSS selectors of the inputs to enhance (one per line), an
  optional `matchMedia` breakpoint.
- **Backend**: a `NeoSearch` plugin — `search_api` (pick index, fulltext
  fields, datasources, bundles, match mode, excerpts) or `entity_label`
  (dependency-free entity query fallback).
- **Results**: limit, group-by (none / bundle / entity type / search group),
  per-group limit, and a **group overrides table** to rename, reorder, merge
  (map several source keys into one group), or hide groups without code.
- **Display**: `list` (anchored dropdown) or `cards` (full-width mega panel
  under a configurable anchor element such as `header`), columns, min/max
  characters, debounce, optional per-entity-type view-mode rendering, and the
  **panel component** that renders the results (see [Theming](#theming)).
- **Surround the input** (`list` only): align the panel to a wrapper *around*
  the input instead of the input itself, so the two read as one surface — see
  [Surrounding the input](#surrounding-the-input).
- **Panel alignment** (`list` only): `start` hangs the panel from the input;
  `end` right-aligns it to the input's wrapper so a panel wider than the field
  opens leftwards (see [Sizing one variation's panel](#sizing-one-variations-panel)).
- **All results link**: derived from a search view (path and exposed filter
  identifier are read from the view — nothing hardcoded), or a custom URL
  with a `[query]` token.

Grant the **Use Neo Search quick search** permission to roles that may query
the endpoint (typically anonymous + authenticated).

## Search groups

A *search group* is a site section ("Market", "Restaurants & Menus", "Pages")
that can span datasources and bundles. Define the map once, on the Search API
index, and both the quick search panel and the full search page use it.

1. On the index's **Processors** tab, enable **Search group** and list the
   groups, one per line, in display order:

   ```
   dine|Restaurants & Menus|entity:node:restaurant, entity:node:menu_section
   market|Market|entity:commerce_product:*
   page|Pages|entity:node:*
   ```

   A key is `datasource:bundle`, `datasource:*` or a bare datasource id. An
   exact bundle key wins over a wildcard whatever the line order, so a
   catch-all like `entity:node:*` can sit anywhere. **Fallback group** names
   the group for items no key matches; empty leaves them without one.
2. Saving adds the `neo_search_group` string field to the index and queues a
   reindex (any change to the map does).
3. In a variation, set **Group results by → Search group**. Groups take their
   labels and order from the index; the overrides table still applies, keyed
   by group id.
4. On a Search API view, add the **Search group** field as an exposed filter.
   Search API offers it as an options filter listing the group labels.

In code, `neo_search.group_map` (`SearchGroupMap`) reads the groups of an
index (`getGroups()`), resolves an item's group (`resolve()`) and finds the
field id (`getFieldId()`). Result items from the `search_api` backend carry
the id in `SearchResultItem::$searchGroup`.

## Card data

Each result can carry *card data*: an image, a kicker (a short label above the
title), a meta line (a price, a date), a crumb and status badges. One service
builds it, so the quick search panel and a results view show the same thing.

1. In a variation, turn on **Display → Resolve card data**, and pick a **Card
   image style**. The panel component then gets `item.data` on every
   entity-backed result, with `data.image` already built at that style.
   Turned off (the default), the panel renders exactly as before.
2. Fill the data per bundle with an event subscriber. Defaults are already set:
   the bundle label as the kicker and the label's first letter as `initial`
   (the tile shown when there is no image).

   ```php
   public static function getSubscribedEvents(): array {
     return [NeoSearchItemDataEvent::EVENT_NAME => 'onItemData'];
   }

   public function onItemData(NeoSearchItemDataEvent $event): void {
     $entity = $event->entity;
     if ($entity->bundle() !== 'event') {
       return;
     }
     $data = $event->data;
     $data->setImageFromField($entity, 'field_media', $event->account);
     $data->kicker = $entity->get('field_kind')->entity?->label();
     $data->meta = $this->formatDate($entity);
     if ($this->isPast($entity)) {
       $data->badges[] = 'Past';
     }
     // Anything the values depend on beyond $entity itself.
     $data->addCacheableDependency($entity->get('field_kind')->entity);
   }
   ```

   `setImageFromField()` takes an image field or a media reference, checks
   view access, and adds the media and file as dependencies. Add whatever
   else a value reads with `addCacheableDependency()`: the panel's cache
   entry invalidates with it. `$event->context` is `quick` (the panel) or
   `list` (a results view) if a value should differ between them.
   `$data->actions` holds render arrays (an add-to-cart form, say) for
   consumers that allow them; the panel never prints them, since every panel
   row is a link. `$data->flags` holds scalar facts for templates and site
   code to branch on, such as `['simple' => TRUE]` for a product that can go
   straight into the cart; it reaches the panel as `data.flags`.

   A value that changes with the clock (a "Past" badge) caps the data's
   max-age with `$data->mergeCacheMaxAge($secondsUntilItChanges)`. The panel's
   cache entry then expires at that time; a max-age of 0 is not cached. The
   page cache ignores max-age, so if the endpoint is page-cached for
   anonymous users, also invalidate the entity's cache tags when the time
   comes (from cron, say).
3. On a Search API view, add **Search: Card data** fields, one per key you
   need (kicker, meta, crumb, badges, initial, image, image URL, image alt
   text, actions, flags, entity ID). The flags key renders the names of the
   true flags, space-separated; entity ID the row entity's id, for a template
   that builds something per entity itself (an add to cart form's lazy
   builder, say, which a column cannot carry as a placeholder). Each renders
   one value, so a neo_component view binding can
   map it into a prop as a `_view:` column. The image keys take an image
   style; crumb and badges a separator. In code,
   `$view->field[$id]->getItemData($row)` returns the whole `SearchItemData`.

In code, `neo_search.item_data` (`SearchItemDataResolver`) has `resolve($entity,
$context)`, memoized per request, and `prepareImage($data, $style,
$cacheability)`.

## Counts, group order and jump links

Three variation settings for a grouped panel, all off by default. With all
three off the panel renders exactly as before.

- **Results → Show real counts** (`counts`). The panel's `total` becomes the
  backend's full match count, and each group gets a `count`: its matches
  before the per-group limit. The envelope gains `shown`, the number of
  results in the panel; `total` no longer equals it.
  - Grouped by search group, on a server that can facet (Solr, the database
    backend), the counts come from a facet on the search group field, and
    only the maximum results are fetched.
  - Otherwise the backend fetches **Results fetched for counting**
    (`count_fetch`, default 100) and the runner counts those per group, then
    keeps the best *Maximum results* of them. Counts are exact while the
    matches stay under the fetch.
  - An override group counts every key it maps. A backend of your own can
    report counts with `SearchResultSet::setTotal()` and `setGroupCounts()`
    when `$request->counts` is set, and fetch `$request->fetchLimit()`
    otherwise.
- **Results → Group order → Best match** (`group_order: best_match`). The group
  holding the best-scoring result comes first, whether it is an override
  group or an automatic one. The configured order only breaks ties.
- **All results link → Jump links** (`jump_links`). Give the custom URL a
  `[group]` token, e.g. `/search?s=[query]&type=[group]`, and every group gets
  a `url` with its id filled in. The panel renders a row of chips, one per
  group, with the count when counts are on, under the **Jump links label**
  (`jump_label`, default "Jump to"). The chips are `role="option"` links
  ahead of the results, so ArrowDown reaches them first. The all-results link
  itself drops any parameter that holds `[group]`.

The **All results label** also takes `[total]`, e.g. "See all [total] results".
A theme's own copy of `search_quick` needs the chip markup from the module's
twig to show jump links; the props are `jump_label`, and `count` and `url` on
each group.

## Popular searches

A curated list of terms per variation, shown as chips when the input is
focused while empty. Off until the list has a row.

- **Popular searches** tab: a draggable table of rows, each a **term** and an
  optional **link** (an internal path such as `/catering`, any URI such as
  `entity:node/1`, or a full URL). A term without a link goes to the
  all-results URL for that term; with no all-results URL it is dropped. The
  **Popular searches label** (`popular_label`) heads the chips.
- The panel asks the endpoint once for the exact empty query (`?q=`), which
  passes the minimum-length gate only when the list has rows. It is rendered
  through the same `search_quick` component, with the `popular` prop (a list
  of `{label, url}`) and `popular_label`, and cached like any query; it never
  reaches flood control or the backend. The envelope carries `popular`, the
  number of chips. The client memoizes it, so refocusing, or clearing the
  input, shows the chips again without a request.
- Typing fewer than the minimum characters still closes the panel.
- Elsewhere, `\Drupal::service('neo_search.popular')->get('header')` returns a
  `PopularSearchList`: `rows` (`label` and a resolved `url`), `label`, and the
  cacheability to add to whatever renders it.

A theme's own copy of `search_quick` needs the `popular` branch from the
module's twig to show the chips.

To show the same chips anywhere else, such as a results page with nothing
found, bind an array prop to the *Search | Popular searches* value provider
(`neo_search_popular`) and pick the variation. The prop receives the rows,
`{label, url}`, with the variation's cacheability.

## Grouped results page (overview)

With no group selected, the `search_list` results page can show one section
per search group, best match first, each with its top few results, a count
and a "View all" link. Selecting one group (the link, or `?type=pages`) gives
the normal paged list for that group. With a multi-value group filter,
selecting several groups gives an overview of just those. It needs [search groups](#search-groups)
on the index.

Two things turn it on, and both must be present:

- **The view** carries the settings, as
  `third_party_settings.neo_search.overview` on the search view:
  - `group_filter`: the identifier of the exposed filter on the group field,
    e.g. `type`. The overview runs unless it holds exactly one group.
  - `group_field`: the index field holding the group. Empty means the field
    the search group processor added.
  - `cap` (default 200): how many results the overview fetches in place of
    the pager.
  - `per_group` (default 6): how many results each section shows.
- **The binding**: the `groups` prop of the `search_list` neo_component uses
  the *Search groups* value provider (`neo_search_groups`) with the items
  context, and the items mapping sets `group` from the view's *Search group*
  field (`_view:neo_search_result_group`). Without the `group` mapping the
  sections still fill when every row became an item.

`drush neo:search:setup` writes both on a new site when the index has the
group processor: the view gets the *Search group* field, an exposed `type`
filter on the group field and the overview settings, and the binding gets the
provider and the mapping. Existing views and bindings are left alone until
you add them.

Counts are exact while the matches fit in `cap`. Past it they come from
facets on the group field when the server supports them (the database and
Solr backends do); otherwise a count is a floor and shows as "N+". In the
overview, `summary.total` is the sum of the section counts.

The component gets `groups` (each `{id, label, count, exact, url, items}`)
and `mode` (`overview` or `list`). Items keep their shape and can also carry
`group` and the card-data keys (`kicker`, `meta`, `crumb`, `badges`, `image`,
`image_alt`, `initial`), mapped from *Card data* view fields. A theme copy of
`search_list` without the `groups` prop keeps rendering the flat list, since
nothing can claim the view for it; copy the `groups` branch and the `result`
macro from the module's twig, and declare `groups` **before** `items` in the
yml (its provider has to claim the view before the items binding runs it).

## Filters narrowed to the results

A results page's sidebar should not offer "Louis" when nothing from Louis
matches. List the exposed filters to narrow, by identifier, as
`third_party_settings.neo_search.facet_filters` on the search view:

```yaml
third_party_settings:
  neo_search:
    facet_filters: [restaurant, kind, category]
```

For each one the query asks for an "or" facet on the filter's field, and after
execution the filter keeps only the options present in the results, plus any
the visitor has applied. "Or" means a filter does not narrow itself: with one
restaurant ticked the others stay on offer, while every other filter and the
search keys still narrow it. A filter with nothing left in the results keeps
only what is applied, so it can be unticked.

The trimmed list is what the exposed form, a `views_exposed_filters` slot and
a `views_filter` prop all read, so a template can hide a group with fewer than
two options. Nothing changes on a server that cannot facet. There are no
counts.

The filter's condition moves into its own condition group tagged
`facet:<field>` on the query itself (Solr would otherwise fold the tag into
the whole filter group and exclude the sibling filters too). That is only
equivalent while the view's filter groups are ANDed, so with an OR group the
condition stays where it is and the facet narrows to the applied values.

## Endpoint

`GET /api/neo/search/{variation}?q={text}` → JSON envelope:

```json
{
  "query": "well per",
  "variation": "neo_search_header",
  "total": 7,
  "empty": false,
  "emptyMessage": null,
  "html": "<div>…<a href=\"/services/well-permits\" role=\"option\">…</a>…</div>"
}
```

`html` is the panel body, rendered server-side through the variation's
`search_quick` component and injected verbatim by the client. The per-result
data is deliberately not on the wire — the markup is the contract, and it is
already cache-tag invalidated server-side and browser-cached via the
variation's max-age. To reach the result data, subscribe to
`NeoSearchResultsEvent` server-side rather than parsing the response.

## Altering results programmatically

Two events (see `Drupal\neo_search\Event`):

- `NeoSearchQueryEvent` (`neo_search_query`) — before the backend runs. Swap
  the request or set a result set to skip the backend entirely.
- `NeoSearchResultsEvent` (`neo_search_results`) — after grouping, before
  caching. Inject, remove, or reorder items and groups. Add any cacheability
  your changes depend on.

```php
public function onResults(NeoSearchResultsEvent $event): void {
  $item = new SearchResultItem(id: 'custom:faq', label: 'FAQs', url: '/faq');
  $event->results->addItem($item);
  $groups = $event->results->getGroups();
  $groups[] = ['id' => 'suggested', 'label' => 'Suggested', 'weight' => 50, 'items' => [$item]];
  $event->results->setGroups($groups);
  $event->addCacheTags(['my_module:suggestions']);
}
```

Custom backends: a `#[NeoSearch]` attribute plugin in `Plugin/NeoSearch`
implementing `NeoSearchPluginInterface`. Search API queries are tagged
`neo_search` and `neo_search_{variation}` for `hook_search_api_query_TAG_alter()`.

## Prefix matching ("appl" finds "apple")

Solr matches whole analyzed tokens, so partial words return nothing by
default. The `search_api` plugin's **prefix** match mode switches the query
to the `direct` parse mode and rewrites the last term to
`+term1 +(last OR last*)` — an edismax expression that works against a stock
Solr schema (including Pantheon Solr) with no reindex.

Wildcard queries bypass analysis (no stemming/boost on the wildcard part).
For best relevance on large sites, add an edge-ngram field type to the index
(e.g. `text_edge_und`) and index the title into it; then `direct` matching is
unnecessary and scoring stays natural.

## Frontend

The `neo_search/search` library binds automatically to configured selectors
(no markup changes needed). The panel is appended to `document.body`, so it
works inside overflow-hidden or animated containers.

- ARIA combobox pattern: `role=combobox`, `aria-expanded`,
  `aria-activedescendant`, wrap-around arrow-key navigation, `aria-live`
  result announcements.
- Escape closes the panel first; a second press reaches ancestors (e.g. a
  header slide-out toggle).
- Reopening an unchanged value costs nothing: focusing the input, clicking it
  when it already holds focus, or pressing ArrowDown while closed all restore
  the results already in memory. Only a value the user never searched needs a
  request — reopening never puts one on the wire.
- Per-instance debounce, `AbortController`, an in-memory result memo, and
  silent backoff on `429`.
- While the panel is open its placement follows the anchor from a
  requestAnimationFrame loop, so it stays put through anything that moves the
  field without firing scroll or resize — a shrink-on-scroll header animating
  its height after the last scroll event being the common one.
- A loading state when a fetch takes longer than ~300ms: the panel shows the
  site's configured neo_loader throbber (consumed from
  `drupalSettings.neoLoader.markup` — no dependency; a built-in spinner is the
  fallback). First searches open the panel with a centered "Searching…"
  block; refetches dim the existing results under a small overlay.
- CustomEvents on the input (all bubble): `neo-search:request`,
  `neo-search:results`, `neo-search:open`, `neo-search:close`,
  `neo-search:error`, and cancellable `neo-search:select`.
- JS API: `Drupal.neoSearch.get(inputEl)`, `Drupal.neoSearch.closeAll()`.

Note: when per-item view-mode rendering is enabled, the rendered markup's
asset libraries are **not** shipped with the JSON payload — use view modes
that need no bespoke JS, or attach those libraries globally.

## Surrounding the input

By default the `list` panel hangs off the `<input>`'s own box, which leaves it
narrower and indented whenever the field sits inside a styled wrapper — a
rounded pill, an icon, a submit button. **Display → Surround the input** points
the panel at that wrapper instead:

- the panel matches the wrapper's box exactly (`left` and `width`, not a
  min-width the content can outgrow), and starts at its bottom edge;
- the wrapper gets `is-neo-search-open` while the panel is open — including
  during the loading state, which opens the panel without firing
  `neo-search:open`;
- the wrapper gets `--neo-search-overhang` from the **collar cushion** setting,
  so the theme's padding has one source of truth;
- the panel drops its top border and top radius (`.neo-search-panel--surround`).

**Wrapper selector** is resolved as the closest matching *ancestor* of
each bound input — unlike the cards **panel anchor**, which is looked up
document-wide. Several inputs can share a variation, and `querySelector` would
hand them all the first match. Empty means the input's closest `<form>`.

The theme draws the collar itself, because the panel is appended to `<body>`
and cannot paint behind an input that sits in a stacking context (a sticky,
z-indexed header region is the usual case). Give the wrapper padding for the
cushion and a surface that matches the panel — border on three sides, no bottom
edge, top corners rounded — shown only when `is-neo-search-open` is present.
Reserve the cushion as real padding rather than a negative-inset overlay, or it
will cover whatever sits beside the field.

If the wrapper lives inside a scheme scope (a dark header, say) while the panel
does not, the two will not match: reset the collar's scope so `bg-default`
resolves the same way it does at body level.

## Sizing one variation's panel

The panel element carries `data-neo-search-variation="<variation id>"`, so a
theme can give one variation's panel its own width, height or border without
touching the others (the panel is appended to `<body>`, so no ancestor can
scope it):

```css
.neo-search-panel[data-neo-search-variation="neo_search_header"] {
  width: 440px;
  --neo-search-max-height: 74vh;
}
```

The placement code reads the panel's rendered width, so a width set this way is
honoured; the viewport clamp still wins on narrow screens.

To keep a tall panel inside what the visitor can actually see (a phone's
on-screen keyboard shrinks the visible viewport, not the layout one), read
`--neo-search-viewport-room`. The panel sets it while open: the px from the
anchor's bottom edge to the bottom of the visual viewport, less 16px, never
under 120px. The module's stylesheet does not use it, so it changes nothing
until a theme does:

```css
.neo-search-panel[data-neo-search-variation="neo_search_header"] {
  --neo-search-max-height: min(74vh, var(--neo-search-viewport-room, 74vh));
}
```

A panel wider than its field usually belongs under the field's right edge, not
its left. **Display → Panel alignment → End** does that: the panel measures the
wrapper (the **wrapper selector**, else the input's closest `<form>`), starts at
its bottom edge and lines its right edge up with the wrapper's. It is ignored
while surrounding the input, which already fixes both edges.

## Theming

The panel splits cleanly in two.

**The chrome is JS + CSS.** The positioned wrapper, the `[role=listbox]` host,
the aria-live announcer and the loading overlay are behavior, styled by
`.neo-search-panel*` in `src/css/search.css`. Override those classes or the CSS
custom properties (`--neo-search-z`, `--neo-search-max-height`) in your theme.

**The results are Twig.** Everything inside the listbox — the results label,
groups, items, empty state and all-results link — comes from the `search_quick`
single directory component, rendered server-side. Your theme already owns a copy
at `<theme>/components/search_quick` — it landed when the module was installed.
Edit it, then:

```
drush cr && npm run deploy
```

The markup is entirely yours: reorder, add thumbnails, wrap items in cards, use
whatever Tailwind you like. Point a variation at a different component under
**Display → Panel component**; the module's own `neo_search:search_quick` stays
available as a fallback if the theme copy is ever deleted.

The theme copy is `neo: true`, so it also works in the Alchemist preview at
`/admin/config/neo/alchemist/preview/front:search_quick` — edit props, flip the
colour scheme, check it at three widths, all against its `examples`. (The module
source is `neo: false` on purpose, so it stays out of the picker; preview the
theme copy, not `neo_search:search_quick`.)

### Rendering through a component instance

**Display → Panel component** lists two kinds of choice, because they are
mutually exclusive:

- a **component** (`front:search_quick`) renders that twig directly — the
  default, and what installing the module selects for you;
- a **component instance** routes through an Alchemist `neo_component` entity, so
  its configuration — colour scheme, access rules, anything wired on its manage
  screen — applies as well. Create one at `/admin/config/neo/alchemist/add`.

The search results come from the request either way; an instance
contributes its styling and policy, not its data, and anything its value
providers resolve for the results props is overwritten.

The two are told apart by shape rather than a second setting: an SDC id is
always `provider:name`, a component instance id never contains a colon. Deleting or
disabling an instance falls back to the shipped component and logs, so
this can never take the quick search down.

Two things to know:

- **The contract**: every selectable row must carry `role="option"` and an
  `href`. After injection the JS collects `[role="option"]` in document order,
  mints the ids, and drives them with the arrow keys. Break that and keyboard
  navigation breaks; nothing else is assumed.
- **The rendered panel is cached** in the `neo_search` bin, tagged `rendered`.
  A twig edit lands on the next cache clear: `drush cr`, `drush neo-cc`, or
  automatically under the neo_build dev server, which runs neo-cc on twig
  changes.

An ejected copy is a fork: later improvements to the shipped component will not
reach it. If the configured component goes missing the panel falls back to
`neo_search:search_quick` and logs a warning rather than failing.

After customizing, run `ddev nightwatch neo_search` — the browser suite asserts
the contract, arrow-key traversal, `aria-activedescendant`, wrap-around, Enter
navigation and the empty state, so a restructure that breaks keyboard access
fails a test instead of shipping.

## Drush

- `drush neo:search:query <variation> <text> [--uid=N]` — run a search from the
  CLI and print the envelope plus its cache tags/contexts.
- `drush neo:alchemist:eject [id] [--theme=] [--force]` — re-copy a module
  component into a theme (neo_alchemist; runs automatically at install).
- `drush neo:search:setup` — provision the full search stack (see above).
