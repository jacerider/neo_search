---
name: neo-search
description: Configure and extend neo_search — the quick search / typeahead that binds to text inputs and shows grouped results from a permission-aware JSON endpoint. Use when asked to add or tune a site quick search / autocomplete / typeahead / instant search, bind a search variation to an input, restyle or re-lay-out the quick-search panel / results dropdown (the search_quick SDC), group or reorder quick-search results, inject or alter results programmatically (NeoSearchQueryEvent / NeoSearchResultsEvent), add a NeoSearch backend plugin, or debug the /api/neo/search endpoint, its caching, or prefix matching. NOT for the full /search results page itself (that is a normal search_api view) and NOT for the Solr index/server configuration (search_api_solr).
allowed-tools: Read, Write, Edit, Glob, Grep, Bash
---

# Neo Search

Module: [web/modules/contrib/neo_search/](web/modules/contrib/neo_search/)

Quick search / typeahead: as a user types into a bound input, results are
fetched from `GET /api/neo/search/{variation}?q=…` and shown below the input —
a dropdown `list` anchored to the input, or a full-width `cards` panel of
grouped results under a configured anchor element (e.g. `header`).

## Architecture in one pass

- `SearchRunner` (`neo_search.runner`) orchestrates: resolve variation →
  normalize query → min-length gate → **cache lookup** → flood control →
  `NeoSearchQueryEvent` → backend plugin → grouping (+ overrides table) →
  `NeoSearchResultsEvent` → optional view-mode rendering → **panel render** →
  envelope → **cache store**. Cache bin `neo_search`, CID includes the active
  theme and the resolved cache-context keys (default `user.permissions`,
  `user.node_grants:view`), entries are permanent and invalidated purely by
  cache tags collected from the results (per-entity tags, `{type}_list`,
  `search_api_list:{index}`, config tags).
- **The panel markup is Twig, not JS.** `SearchRunner::renderPanel()` renders
  the variation's `search_quick` SDC and puts the HTML in the envelope's `html`
  key; the client injects it verbatim. The envelope carries no per-item data —
  `{query, variation, total, empty, emptyMessage, html}` only, plus `shown`
  when the variation's `counts` is on (then `total` is the backend's full
  match count, and `empty` follows `shown`). Default component
  `neo_search:search_quick` (`components/search_quick/`); a theme copy is
  selected per variation in **Display → Panel component**, and a missing id
  falls back to the default with a logged warning.
- **Two render routes, one setting.** `component` carries either an SDC id
  (`front:search_quick`) or a `neo_component` entity id (`search_quick`); they
  are told apart by the colon, since entity ids never have one. An entity id
  renders through that entity's `toRenderable()` with the runtime props unioned
  over it (`$props + $build['#props']`) — its scheme/access/config apply while
  the search results win every key they supply. An SDC id renders
  `#type: component` directly. A deleted or disabled entity falls back and logs. The component is `neo: true`, so it previews at
  `/admin/config/neo/alchemist/preview/<provider>:search_quick` and can back
  such an entity; the side effect is that it also shows in the "add component"
  picker, where it would only ever render its examples.
- **Two anchor settings, different resolution — do not conflate them.**
  `panel_anchor` (cards) is `document.querySelector`, a page-level element like
  `header`. `surround_anchor` (list, used when `surround` is on or
  `panel_align` is `end`) is `input.closest()`, because one variation can bind many inputs and a
  document-wide lookup would hand every panel the first match. Both flow through
  `NeoSearchPanel::resolveAnchor()`, which is also what `reposition()` measures.
- Backends are `#[NeoSearch]` attribute plugins in `Plugin/NeoSearch`
  implementing `NeoSearchPluginInterface::search(SearchRequest): SearchResultSet`.
  Shipped: `search_api` (default; post-load `$entity->access('view')`
  backstop, works without the content_access processor) and `entity_label`
  (dependency-free entity query).
- Config is a neo_settings plugin (`SearchSettings`, admin at
  `/admin/config/neo/search`); each **variation** = one search instance
  (selectors, backend + settings, grouping + overrides, display, texts).
  Stored as `neo_settings.variation.neo_search_*`.
- Frontend (`src/js/search.ts` → `search/instance.ts` + `search/panel.ts`)
  binds by the selectors in `drupalSettings.neoSearch.variations`; the panel
  is appended to `document.body` (immune to overflow-hidden ancestors). ARIA
  combobox, wrap-around arrows, two-step Escape, debounce + AbortController +
  memo Map, silent 429 backoff. Placement is re-run from a **rAF loop that
  watches the anchor's box while open**, not from scroll/resize alone: a sticky
  header that animates its own height keeps moving for the length of its
  transition after the last scroll event, which used to strand the panel
  mid-animation. The loop is cancelled in `close()`. Fetches slower than ~300ms show a loading
  state (the site's neo_loader throbber via `drupalSettings.neoLoader.markup`,
  soft-consumed with a built-in spinner fallback — never neo_loader's
  `show()/hide()` API or `.ajax-progress` classes, whose global hide would
  collide). `panel.ts` builds **no** result markup: `render()` sets
  `listbox.innerHTML = envelope.html`, then collects `[role="option"]` and
  mints per-instance ids (server markup must not, since one cached fragment can
  land in two panels). `drupalSettings` carries behavior only — anything that
  shapes markup (columns, all-results label) is a component prop.

## Common tasks

**Provision the whole search stack on a new site** — `drush neo:search:setup
-y`. Detect-then-act and idempotent: chooses the search_api index, fixes index
footguns with consent (a datasource set to index no languages tracks zero
items; missing highlight processor = empty excerpts; missing bundle-property
fields = no type badges), generates a headless `search` view from
`install/views.search.template.yml` (full pager, `search_api_tag` cache,
exposed `?s=`, per-datasource type-label fields merged into a `nothing`
custom-text field), **copies the `search_list` and `search_quick` SDCs into the
theme** (shadcn-style — the site owns and restyles its copies; never
overwritten on re-run) and binds
`<theme>:search_list`, hands `/search` to an Alchemist-owned node
(delegating to `neo:alchemist:views-page` when a views page display owns the
path), creates the quick-search variation, and grants `use neo_search` (+
`view vocabulary labels` when terms are indexed — vocabulary label rendering
is access-checked). Building blocks live in the `neo_search.setup` service
(`src/SearchSetup.php`) and are kernel-tested.

**Bind a quick search to an input** — create a variation at
`/admin/config/neo/search/variations/add`: selectors `#site-search`, backend
`search_api` (index, match mode `prefix`), group_by `bundle`, display `cards`,
panel anchor `header`, all-results = the search view. Grant `use neo_search`
to anonymous + authenticated. No markup changes are needed.

**Give one variation's panel its own size, right-aligned** — the panel carries
`data-neo-search-variation="<id>"`; key theme CSS on it for `width`,
`--neo-search-max-height`, borders. For a panel wider than the field, set
*Display → Panel alignment → End*: it measures the wrapper (wrapper selector,
else the closest form), starts at its bottom edge and opens leftwards from its
right edge. Ignored while surrounding.
To keep it above a phone's keyboard, clamp the height with the panel's
`--neo-search-viewport-room` (visible px below the anchor, kept current by the
watch loop, whose key includes `visualViewport` height and offset):
`--neo-search-max-height: min(74vh, var(--neo-search-viewport-room, 74vh))`.
Opt-in: the module CSS never reads it.

**Make the panel wrap the field ("surround")** — for a `list` panel whose input
sits inside a styled wrapper (pill, icon, submit button), the default placement
anchors to the bare `<input>` and comes out narrower and indented. Turn on
*Display → Surround the input*, set *Wrapper selector* to the wrapper
(empty = closest `form`), and the panel matches its box exactly and starts flush
at its bottom edge, dropping its top border/radius.

The **theme draws the collar**, not the module: the panel is body-appended, so
it cannot paint behind an input that lives in a stacking context (a sticky,
z-indexed header region is the usual case — check for one before assuming
z-index will help). The module's half is the alignment plus two hooks on the
wrapper — `is-neo-search-open` while open, and `--neo-search-overhang` from the
cushion setting. Theme rules that matter:
- Reserve the cushion as real **padding** on the wrapper, not a negative-inset
  overlay, or it covers whatever sits next to the field.
- Draw the surface on an `absolute inset-0` layer *before* the field in tree
  order, so the field paints over it without needing z-index.
- If the wrapper is inside a scheme scope and the panel is not, reset the
  collar's scope or `bg-default` resolves to two different colors.
- The open class is toggled in `panel.open()`/`close()`, **not** off
  `neo-search:open` — `showLoading()` opens the panel without dispatching that
  event, so an event-driven collar would sit unstyled under a visible panel.

**Group results into custom cards** — the variation's *Group overrides* table
maps source keys (bundle ids when grouping by bundle) into named groups, with
label/weight/hidden per group; `groups_other` controls unmapped keys.

**Group by site section across entity types** — use *search groups*, not
overrides. The Search API processor `neo_search_group`
(`src/Plugin/search_api/processor/SearchGroup.php`) maps `datasource:bundle`
keys (`entity:node:page`, `entity:commerce_product:*`, or a bare datasource id)
to group ids, with label and order, on the **index**. Enabling it adds the
`neo_search_group` string field; any map change requires a reindex. Then:
- a variation with `group_by: search_group` groups by it — the `search_api`
  backend sets `SearchResultItem::$searchGroup` and hands the labels and order
  over via `SearchResultSet::setGroupDefinitions()`; auto groups follow that
  order, not first appearance. The group is resolved through the processor at
  query time (same answer as the indexed value), so it does not depend on Solr
  returning stored fields.
- a Search API view filters on it with the stock `search_api_options` filter:
  the property declares `allowed_values` (the group labels), which is what
  makes Search API pick that handler. No custom views plugin.
- code reads the map through `neo_search.group_map` (`getGroups()`,
  `resolve()`, `getFieldId()`); never repeat group labels in variation or view
  config.
An exact bundle key beats a wildcard regardless of group order. Other backends
(`entity_label`) leave `$searchGroup` NULL, so every item lands in `other`.

**Give results an image, kicker, price or date (card data):** turn on the
variation's `item_data` (*Display → Resolve card data*) and set `image_style`,
then subscribe to `NeoSearchItemDataEvent::EVENT_NAME`
(`neo_search_item_data`) and fill `$event->data` (`SearchItemData`: `image`,
`kicker`, `meta`, `crumb`, `badges`, `initial`, `flags`, `actions`) per
bundle. `flags` are scalar facts (e.g. `simple` for straight-to-cart
products) that `toProps()` passes on and the views field renders as the names
of the true ones. A time-dependent value caps the data's max-age
(`mergeCacheMaxAge()`); `SearchRunner::store()` turns the merged max-age into
the bin entry's expire, and skips storing at max-age 0 (it used to store
everything as permanent). The
resolver `neo_search.item_data` (`src/SearchItemDataResolver.php`) sets the
defaults first (bundle label as kicker, label initial), memoizes per entity +
context (`quick` | `list`) + account, and the runner merges the data's
cacheability into the cached panel, so a subscriber that reads another entity
MUST `addCacheableDependency()` it on the data or the panel goes stale.
`setImageFromField($entity, $field, $account)` follows image fields and media
references with access checks. The image is a URI until a consumer calls
`prepareImage()`; `toProps()` omits an unprepared image. The panel gets
`item.data` only when `item_data` is on (off = byte-identical to 1.1.0,
asserted against `tests/fixtures/panel-*.html`); the panel never prints
`actions` (rows are links). Results views get the same data through the
`neo_search_item_data` Views field (`src/Plugin/views/field/SearchItemDataField.php`,
registered on every `search_api_index_*` table in `neo_search_views_data_alter()`):
one instance per key, because Alchemist's `_view:` column mapping reads one
rendered string per field. Besides the data keys it offers `entity_id` (the
row entity's id), for a template that builds something per entity itself,
such as an add to cart lazy builder: a column cannot carry a placeholder.

**Real counts, best-match group order, jump chips:** three opt-in variation
settings, off = byte-identical panel (same fixtures).
- `counts` + `count_fetch`: the request carries `counts`, `countFetch` and
  `groupBy`. `SearchApiSearch` facets on the search group field when
  `group_by` is `search_group` and the server `supportsFeature('search_api_facets')`
  (fetching only `limit`); otherwise it fetches `$request->fetchLimit()`. It
  always reports `setTotal(getResultCount())`. `SearchRunner::countResults()`
  takes the plugin's `getGroupCounts()` or buckets every fetched item by its
  group key, then trims the set to `limit`, so counting never changes which
  results show. `groupResults()` gives each group `count` = the counts of the
  keys it claims (first override to map a key takes it), never fewer than its
  items. Subscribers see `count` on groups and `getTotal()` in the results
  event; adjust them if you inject.
- `group_order: best_match`: stable sort of the assembled groups by their
  first item's weight, so the configured order breaks ties. Applies to
  override groups too.
- `jump_links`: needs `all_results_type: url` with a `[group]` token in
  `all_results_url`, and a non-empty group label. Each group gets `url`;
  `fillResultsUrl()` drops every `[group]` parameter from the all-results
  link. `search_quick` renders the chips as `role="option"` links before the
  results under `jump_label`. `all_results_label` takes `[total]`.
- Tests: `SearchRunnerTest` (test backend, counts from the plugin and from
  fetched items) and `SearchApiCountsTest` (database index, facet path and
  the over-fetch fallback with facets removed through
  `search_api.determining_server_features`, each count checked against a
  direct query).

**Popular searches (empty-input chips):** variation settings `popular` (rows
of `term` + optional `url`, tabledrag, list order = weight; in
`$strictParents`) and `popular_label`. `neo_search.popular`
(`src/PopularSearches.php`) `get($variation)` returns a `PopularSearchList`
(`rows` of `label` + resolved `url`, `label`, cacheability): a row's link goes
through `Url::fromUri()` (has a scheme) or `Url::fromUserInput()`; a row
without one fills the all-results template with the term and is dropped when
there is none. The all-results template lives in `neo_search.results_url`
(`src/SearchResultsUrl.php`: `template()` + `fill()`), shared with the
runner's all-results and jump links. In `SearchRunner::run()` the **exact**
empty normalized query passes the length gate only when `popular` is set;
after the cache lookup it renders `search_quick` with `popular` /
`popular_label` (no flood, no backend) and caches like any query. Envelope
gains `popular` (chip count). Client: `drupalSettings` gets `popular: bool`;
`reopen()` (focus, click, ArrowDown) and clearing the input call
`fetchResults('')`, the one request `reopen()` may make; `show()` closes on an
empty-query envelope without `popular`. The announcer says "N suggestions
available". Tests: `PopularSearchesTest` (service, runner, controller).

**Grouped results page (search_list overview):** opt-in twice over. The view
carries `third_party_settings.neo_search.overview` (`group_filter`,
`group_field`, `cap` 200, `per_group` 6), AND the binding's `groups` prop uses
the late `neo_search_groups` provider. Its `onShapeInit()` calls
`neo_search.overview` `claim($viewId)`, which is why `groups` is declared
**before** `items`: the `views` provider executes the view during its own
shape init, and props init in schema order. `SearchOverview`
(`src/SearchOverview.php`) hooks: `views_pre_build` (consumes the claim; with
settings and an empty group filter, swaps in a `some` pager of `cap` rows and
sets `get_total_rows`), `views_query_alter` (facets on the group field when
the server supports `search_api_facets`), `views_post_execute` (buckets rows
by `resolveRowGroup()`, orders by first position then group weight, builds
`$view->neo_search_groups` with facet or bucket counts, `exact` FALSE when
over the cap without facets, view-all URL = current query + group filter -
`page`), and `hook_neo_component_build_alter` (cuts `#props['items']` by item
`group` into `#props['groups']`, falls back to row order when items and rows
line up, sets `mode`, rewrites `summary`, adds `url.query_args`). A component
without the provider gets `mode: list` and nothing else, so old bindings and
theme copies lacking `groups` are untouched. The views field for the row's
group is keyed `neo_search_result_group` (plugin `neo_search_group`): the key
`neo_search_group` is the index field's own id, and reusing it replaced that
field's filter. The group filter is `search_api_options` (the property lists
options), not `search_api_string`. Setup: `buildViewValues()` adds the filter
and settings when `SearchGroupMap::getFieldId()` finds the field;
`ensureBinding()` adds the provider and the `group` mapping on creation only.
Tests: `SearchListOverviewTest` (fixture of the pre-overview list markup in
`tests/fixtures/search-list.html`, sections, facets past the cap, group
filter, binding without the provider).

**Filters narrowed to the results (`facet_filters`):** opt-in on the view,
`third_party_settings.neo_search.facet_filters: [identifier, …]`.
`SearchFilterOptions` (`neo_search.filter_options`): `views_query_alter` merges
an `or` facet per filter into `search_api_facets` (the overview merges into
the same option; never overwrite it) and moves the filter's condition out of
its views where group into a ROOT condition group tagged `facet:<field>`.
Root, not nested: search_api_solr's `reduceFilterQueries()` folds a nested
group into its parent fq with merged tags, so the exclusion would drop every
sibling filter. Skipped unless the groups are ANDed. `views_post_execute` trims
`$view->exposed_widgets[$identifier]['#options']` (what `views_filter` props
read) to facet values plus applied values; a requested facet missing from the
results (Solr omits empty ones, and all of them on zero results) trims to the
applied values. Tests: `SearchListOverviewTest::testFacetFiltersNarrowOptions`.

**Popular searches as a prop (`neo_search_popular`):** value provider for any
array prop, setting `variation`; fills `{label, url}` rows from
`neo_search.popular`. Not editable, and it fetches its services lazily:
applicable plugins are constructed on every array prop, and an injected
settings repository memoizes early (broke SearchComponentEntityTest).

**Restyle or re-lay-out the panel** — do NOT reach for CSS overrides or edit
`panel.ts`. The theme already owns `<theme>/components/search_quick`: both
components declare `neo_install: true`, so neo_alchemist copies them into the
default theme when the module is installed (flipping `neo: false` to `neo: true`
in the copy). Edit that twig — it is wholly the theme's (Tailwind utilities,
house style — see `components/search_list/search_list.twig`).
`drush neo:alchemist:eject neo_search:search_quick --force` restores the module
version. Rules that matter:
- **The contract**: every selectable row needs `role="option"` and an `href`.
  The JS collects them in document order and drives them with the arrow keys;
  break it and keyboard navigation breaks. Nothing else is assumed — no class,
  no wrapper, no ordering.
- Do **not** mint ids in the twig (the fragment is cached and may be injected
  into more than one panel); use `aria-label` over `aria-labelledby`.
- `excerpt` / `rendered` arrive as `Markup` (already Xss-filtered / pipeline
  output) so they print without `|raw`; `label` is plain text — never `|raw`.
- A new `components/` dir or theme copy needs `drush neo:build && npm run
  deploy` before its Tailwind classes compile (neo_alchemist's build subscriber
  adds `components/**/*.{yml,twig}` as a source for every front-end extension).
- The module sources carry `neo: false` **by design** — that is what keeps them
  out of the component picker while staying renderable as SearchRunner's
  fallback. `neo:alchemist:validate` reports them as source templates; do not
  "fix" them to `neo: true` or every site gets two identical picker entries.
- **The rendered panel is cached** in the `neo_search` bin, tagged `rendered`,
  so a twig edit needs a cache clear — `drush cr`, `drush neo-cc`, or none at
  all under the neo_build dev server, which runs neo-cc on twig changes.
- Only the chrome is still CSS: `.neo-search-panel*` in `src/css/search.css`
  (positioning, listbox host, loading overlay, spinner).
- `{{ attributes }}` must stay on the single root element — it carries the
  scheme class and anything a component entity adds.

**Recolor or gate the panel without touching markup** — create a `neo_component`
entity for `<theme>:search_quick` at `/admin/config/neo/alchemist/add` and
select it in **Display → Panel component** (component instances and plain
components share that one select). Its scheme prop recolors the
whole panel (every color utility inside re-scopes), and access rules apply.
Runtime results always win over whatever the entity's value providers resolve,
so bindings on the data props are pointless — the entity is for styling and
policy, not content.

**Inject or alter results in code** — subscribe to
`NeoSearchResultsEvent::EVENT_NAME` (`neo_search_results`): mutate
`$event->results` (`addItem`, `removeItem`, `setGroups`) and add cacheability
for what you injected (`$event->addCacheTags(...)`). Pre-search alterations
(or replacing the backend entirely): `NeoSearchQueryEvent`. Search API
queries are also tagged `neo_search` / `neo_search_{variation}`.

**Add a backend** — `#[NeoSearch(id: 'my_backend', label: ...)]` class in
`src/Plugin/NeoSearch/` extending `NeoSearchPluginBase`; never bypass access
for `$request->account`; add cache tags/contexts on the returned
`SearchResultSet` covering everything the results depend on.

**Reopening a closed panel** — three gestures restore the results held for the
current value, all routed through `NeoSearchInstance::reopen()`: `focus`, a
`click` on an input that already holds focus, and ArrowDown while closed. The
click and ArrowDown paths exist because Escape closes the panel **without moving
focus**, so no `focus` event ever fires again and the results would be
unreachable until the value changed. `reopen()` is memo-only on purpose —
reopening is a display concern and must never put a request on the wire for a
value the user has not just typed.

**React on the client** — CustomEvents on the input (bubbling):
`neo-search:request/results/open/close/error` and cancellable
`neo-search:select` (preventDefault to stop navigation).
`Drupal.neoSearch.get(inputEl)` returns the instance.

## Debugging

- `ddev drush neo:search:query <variation> <text> [--uid=N]` prints the JSON
  envelope plus cache tags/contexts — the fastest way to check matching,
  grouping, and access without a browser.
- Empty results for partial words on Solr → match mode is `direct`, or the
  fulltext field's analyzer has no stemming; set match mode `prefix`
  (rewrites the last term to `+(term OR term*)` via the `direct` parse mode),
  or add an edge-ngram field for proper relevance.
- Stale results → check the entry's tags in the `cache_neo_search` bin; the
  backend must add list tags for adds/deletes (`{entity_type}_list`).
- 403 from the endpoint → the `use neo_search` permission is missing on the
  role. 404 → unknown variation id (use the full id, e.g.
  `neo_search_header`, or the short suffix `header`).
- Per-item `rendered` HTML ships no asset libraries — view modes used there
  must not require bespoke JS. The same holds for the `search_quick` component:
  `#attached` is dropped, so it must declare no libraries of its own.
- Twig edits not showing up → clear caches (the panel HTML is cached, tagged
  `rendered`); under the dev server give the watcher's neo-cc a few seconds.
  New classes not applying → `drush neo:build && npm run deploy`.
- Keyboard navigation dead after a theme edit → the markup lost `role="option"`
  or `href` on its rows.
- Rendering an SDC validates **every** module-provided component definition, so
  one invalid component anywhere breaks the panel. This is why the Alchemist-typed
  `search_list` test fixture lives in its own `neo_search_page_test` module.

## Files

- Turnkey setup: `src/SearchSetup.php`, `src/Drush/Commands/NeoSearchSetupCommands.php`,
  `install/views.search.template.yml`
- Components (`neo: false` + `neo_install: true`, copied into the theme at
  install by neo_alchemist): `components/search_quick/`, `components/search_list/`
- Rename migration: `neo_search.install`
- Runner/envelope: `src/SearchRunner.php`, `src/SearchPayload.php`
- Value objects: `src/SearchRequest.php`, `src/SearchResultItem.php`,
  `src/SearchResultSet.php`
- Search groups: `src/Plugin/search_api/processor/SearchGroup.php`,
  `src/SearchGroupMap.php` (`neo_search.group_map`)
- Popular searches and the all-results URL: `src/PopularSearches.php`
  (`neo_search.popular`), `src/PopularSearchList.php`, `src/SearchResultsUrl.php`
  (`neo_search.results_url`)
- Filters narrowed to the results: `src/SearchFilterOptions.php`
  (`neo_search.filter_options`)
- Popular searches as a prop: `src/Plugin/ComponentValue/PopularSearchesValue.php`
- Grouped results page: `src/SearchOverview.php` (`neo_search.overview`),
  `src/Plugin/ComponentValue/SearchGroupsValue.php`,
  `src/Plugin/views/field/SearchGroupField.php`
- Card data: `src/SearchItemData.php`, `src/SearchItemDataResolver.php`
  (`neo_search.item_data`), `src/Plugin/views/field/SearchItemDataField.php`
- Events: `src/Event/NeoSearchQueryEvent.php`, `src/Event/NeoSearchResultsEvent.php`,
  `src/Event/NeoSearchItemDataEvent.php`
- Backends: `src/Plugin/NeoSearch/SearchApiSearch.php`,
  `src/Plugin/NeoSearch/EntityLabelSearch.php`
- Settings: `src/Settings/SearchSettings.php`, `config/schema/neo_search.schema.yml`
- Frontend: `src/js/search.ts`, `src/js/search/instance.ts`,
  `src/js/search/panel.ts`, `src/css/search.css`
- Tests: `tests/src/Kernel/` (runner, component entity, setup), and
  `tests/src/Nightwatch/Tests/searchQuickSmokeTest.js` — the browser guard for
  the JS↔Twig contract (`ddev nightwatch neo_search`). Run it after touching
  the component or the panel JS; it asserts the `role="option"` + `href`
  contract, the client-minted ids, arrow-key traversal with
  `aria-activedescendant`, wrap-around, Enter navigation and the empty state.
- Endpoint: `src/Controller/SearchController.php`, `neo_search.routing.yml`
- Attach/settings emission: `neo_search.module`
