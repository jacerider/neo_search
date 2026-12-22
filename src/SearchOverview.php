<?php

declare(strict_types=1);

namespace Drupal\neo_search;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\neo_alchemist\ComponentInterface;
use Drupal\views\Plugin\views\query\QueryPluginBase;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Runs a search view as a grouped overview.
 *
 * Unless the group filter narrows it to exactly one group, a view that has
 * overview settings and was claimed by a binding that can render groups runs
 * without its pager, up to a cap, and its rows are bucketed by search group in
 * best-match order. Several groups selected (a multi-value filter) still give
 * an overview, of just those groups. With one group selected the view runs as
 * configured: a flat paged list of that group.
 *
 * Settings live on the view, as third-party settings:
 * `third_party_settings.neo_search.overview` with `group_filter` (the
 * exposed filter identifier carrying the group, e.g. "type"), `cap` (the most
 * rows fetched, default 200), `per_group` (the items each group shows,
 * default 6) and `group_field` (the index field; empty for the index's search
 * group field).
 *
 * The claim exists because the view cannot know who renders it. A search_list
 * copy that predates `groups` would otherwise get two hundred ungrouped rows
 * and no pager. The `neo_search_groups` value provider claims the view at
 * shape init, which runs before the `views` provider executes it.
 *
 * @see \Drupal\neo_search\Plugin\ComponentValue\SearchGroupsValue
 */
class SearchOverview implements ResetInterface {

  /**
   * View ids claimed for an overview, consumed by the next build.
   *
   * @var array<string, int>
   */
  protected array $claims = [];

  /**
   * Constructs the service.
   */
  public function __construct(
    protected SearchGroupMap $groupMap,
  ) {}

  /**
   * Claims the next execution of a view for an overview.
   */
  public function claim(string $viewId): void {
    $this->claims[$viewId] = ($this->claims[$viewId] ?? 0) + 1;
  }

  /**
   * Gets a view's overview settings, with defaults.
   *
   * @return array|null
   *   The settings, or NULL when the view has none.
   */
  public function getSettings(ViewExecutable $view): ?array {
    $settings = $view->storage->getThirdPartySetting('neo_search', 'overview');
    if (!is_array($settings) || empty($settings['group_filter'])) {
      return NULL;
    }
    return $settings + [
      'group_field' => '',
      'cap' => 200,
      'per_group' => 6,
    ];
  }

  /**
   * Switches a claimed view into the overview unless one group is filtered.
   *
   * Runs from hook_views_pre_build(), before the pager is initialized, so the
   * pager set here is the one the view uses: a "some" pager at the cap, which
   * renders no links, with the result count still requested.
   */
  public function preBuild(ViewExecutable $view): void {
    $viewId = $view->id();
    if (empty($this->claims[$viewId])) {
      return;
    }
    $this->claims[$viewId]--;
    $settings = $this->getSettings($view);
    if (!$settings || count($this->getGroupFilterValue($view, $settings)) === 1) {
      return;
    }
    $index = $this->getIndex($view);
    $fieldId = $settings['group_field'] ?: ($index ? $this->groupMap->getFieldId($index) : NULL);
    if (!$index || !$fieldId) {
      return;
    }

    $cap = max(1, (int) $settings['cap']);
    /** @var \Drupal\views\Plugin\views\pager\PagerPluginBase $pager */
    $pager = Views::pluginManager('pager')->createInstance('some');
    $options = ['items_per_page' => $cap, 'offset' => 0];
    $pager->init($view, $view->display_handler, $options);
    $view->pager = $pager;
    $view->get_total_rows = TRUE;
    $view->neo_search_overview = ['field' => $fieldId] + $settings;
  }

  /**
   * Asks for facet counts on the group field, when the server can facet.
   */
  public function queryAlter(ViewExecutable $view, QueryPluginBase $query): void {
    if (empty($view->neo_search_overview) || !method_exists($query, 'getSearchApiQuery')) {
      return;
    }
    $field = $view->neo_search_overview['field'];
    try {
      $server = $query->getIndex()->getServerInstance();
      if (!$server || !$server->supportsFeature('search_api_facets')) {
        return;
      }
    }
    catch (\Exception) {
      return;
    }
    // Merged: SearchFilterOptions adds facets of its own to the same option.
    $searchQuery = $query->getSearchApiQuery();
    // There is no query when Search API gave up on it, as it does for a
    // disabled index.
    if (!$searchQuery) {
      return;
    }
    $searchQuery->setOption('search_api_facets', $searchQuery->getOption('search_api_facets', []) + [
      $field => [
        'field' => $field,
        'limit' => 0,
        'operator' => 'and',
        'min_count' => 1,
        'missing' => FALSE,
      ],
    ]);
  }

  /**
   * Buckets an overview's rows by group.
   *
   * Sets `$view->neo_search_groups`: groups in best-match order (the group
   * holding the first row comes first; the group map weight breaks ties),
   * each ['id', 'label', 'count', 'exact', 'url', 'limit']. Counts are facet
   * counts when the server returned them, otherwise bucket sizes, which are
   * exact only while every match was fetched. Each row also gets its group id
   * as `$row->neo_search_group`, which the neo_search_group field prints.
   */
  public function postExecute(ViewExecutable $view): void {
    if (empty($view->neo_search_overview)) {
      return;
    }
    $settings = $view->neo_search_overview;
    $index = $this->getIndex($view);
    if (!$index) {
      return;
    }
    $definitions = $this->groupMap->getGroups($index);

    $buckets = [];
    foreach ($view->result as $position => $row) {
      $group = $this->resolveRowGroup($index, $row);
      if ($group === NULL || !isset($definitions[$group])) {
        continue;
      }
      $row->neo_search_group = $group;
      $buckets[$group] ??= ['first' => $position, 'size' => 0];
      $buckets[$group]['size']++;
    }

    $facets = NULL;
    if (method_exists($view->query, 'getSearchApiResults') && ($results = $view->query->getSearchApiResults())) {
      $facets = $this->readFacetCounts($results->getExtraData('search_api_facets', []), $settings['field']);
    }
    $total = is_numeric($view->total_rows ?? NULL) ? (int) $view->total_rows : NULL;
    $complete = $total !== NULL && $total <= count($view->result);

    uksort($buckets, fn (string $a, string $b) => [$buckets[$a]['first'], $definitions[$a]['weight'] ?? 0]
      <=> [$buckets[$b]['first'], $definitions[$b]['weight'] ?? 0]);

    $groups = [];
    foreach ($buckets as $id => $bucket) {
      $exact = $facets !== NULL && isset($facets[$id]);
      $groups[] = [
        'id' => (string) $id,
        'label' => (string) $definitions[$id]['label'],
        'count' => $exact ? max($facets[$id], $bucket['size']) : $bucket['size'],
        'exact' => $exact || $complete,
        'url' => $this->buildGroupUrl($view, $settings, (string) $id),
        'limit' => max(1, (int) $settings['per_group']),
      ];
    }
    $view->neo_search_groups = $groups;
  }

  /**
   * Places the mapped items into their groups, in a component's build.
   *
   * For a component whose `groups` prop uses the neo_search_groups provider:
   * when its bound view ran as an overview, `groups` becomes the sections,
   * each with up to its limit of the mapped `items` (bucketed by each item's
   * `group`), `mode` becomes "overview", and `summary` reports the summed
   * counts on one page. Otherwise `mode` is "list" and nothing else changes.
   */
  public function alterBuild(array &$build, CacheableMetadata $cacheability, ComponentInterface $component): void {
    if (!isset($build['#props']) || !$component->hasPropShapeWithPlugin('neo_search_groups')) {
      return;
    }
    $groups = NULL;
    $rows = [];
    foreach ($component->getPropShapeContexts('views', FALSE) as $context) {
      $view = $context['value'] ?? NULL;
      if ($view instanceof ViewExecutable && isset($view->neo_search_groups)) {
        $groups = $view->neo_search_groups;
        $rows = array_values($view->result);
        break;
      }
    }
    if ($groups === NULL) {
      $build['#props']['mode'] = 'list';
      return;
    }

    $byId = [];
    foreach ($groups as $group) {
      $byId[$group['id']] = $group + ['items' => []];
    }
    $items = array_values($build['#props']['items'] ?? []);
    // Without a `group` mapping, items still line up with the rows when none
    // were dropped (e.g. unpublished), so the row's group is used instead.
    $aligned = count($items) === count($rows);
    foreach ($items as $delta => $item) {
      $id = is_array($item) && isset($item['group'])
        ? trim(strip_tags((string) $item['group']))
        : '';
      if ($id === '' && $aligned) {
        $id = (string) ($rows[$delta]->neo_search_group ?? '');
      }
      if (isset($byId[$id]) && count($byId[$id]['items']) < $byId[$id]['limit']) {
        $byId[$id]['items'][] = $item;
      }
    }
    $sections = [];
    $total = 0;
    $exact = TRUE;
    $shown = 0;
    foreach ($byId as $group) {
      if (!$group['items']) {
        continue;
      }
      unset($group['limit']);
      $total += $group['count'];
      $exact = $exact && $group['exact'];
      $shown += count($group['items']);
      $sections[] = $group;
    }

    $build['#props']['groups'] = $sections;
    $build['#props']['mode'] = 'overview';
    if (isset($build['#props']['summary']) && is_array($build['#props']['summary'])) {
      $build['#props']['summary'] = [
        'total' => $total,
        'count' => $shown,
        'start' => $shown ? 1 : 0,
        'end' => $shown,
        'page' => 1,
        'pages' => $shown ? 1 : 0,
        'per_page' => 0,
        'exact' => $exact,
      ];
    }
    $cacheability->addCacheContexts(['url.query_args']);
  }

  /**
   * Gets the group a result row belongs to.
   */
  public function resolveRowGroup($index, $row): ?string {
    if (isset($row->neo_search_group)) {
      return $row->neo_search_group;
    }
    $item = $row->_item ?? NULL;
    $entity = $row->_entity ?? NULL;
    if (!$item || !method_exists($item, 'getDatasourceId')) {
      return NULL;
    }
    $bundle = $entity instanceof ContentEntityInterface ? $entity->bundle() : NULL;
    return $this->groupMap->resolve($index, $item->getDatasourceId(), $bundle);
  }

  /**
   * Gets the Search API index a view runs on.
   *
   * @return \Drupal\search_api\IndexInterface|null
   *   The index, or NULL for a view that is not a Search API view.
   */
  public function getIndex(ViewExecutable $view) {
    $query = $view->getQuery();
    return $query && method_exists($query, 'getIndex') ? $query->getIndex() : NULL;
  }

  /**
   * Gets the applied group filter values from the exposed input.
   *
   * @return string[]
   *   The values, empty when the filter is not applied.
   */
  protected function getGroupFilterValue(ViewExecutable $view, array $settings): array {
    $value = $view->getExposedInput()[$settings['group_filter']] ?? NULL;
    $values = is_array($value) ? $value : [$value];
    return array_values(array_filter(array_map('strval', $values), fn (string $v) => $v !== '' && $v !== 'All'));
  }

  /**
   * Builds the "view all" URL of a group.
   *
   * The current URL with the group filter set to the group, and the page
   * dropped. A multi-value filter gets the array form (`type[0]=dine`), which
   * both kinds of exposed filter accept.
   */
  protected function buildGroupUrl(ViewExecutable $view, array $settings, string $groupId): string {
    $request = $view->getRequest();
    $query = $request ? $request->query->all() : [];
    unset($query['page']);
    $identifier = $settings['group_filter'];
    $query[$identifier] = $this->isMultipleFilter($view, $identifier) ? [$groupId] : $groupId;
    $path = $request ? $request->getBaseUrl() . $request->getPathInfo() : '';
    return $path . '?' . http_build_query($query);
  }

  /**
   * Whether the exposed filter with an identifier takes several values.
   */
  protected function isMultipleFilter(ViewExecutable $view, string $identifier): bool {
    foreach ($view->display_handler->getOption('filters') ?: [] as $filter) {
      if (!empty($filter['exposed']) && ($filter['expose']['identifier'] ?? NULL) === $identifier) {
        return !empty($filter['expose']['multiple']);
      }
    }
    return FALSE;
  }

  /**
   * Reads facet counts for a field, keyed by value.
   *
   * @return int[]|null
   *   Counts keyed by value, or NULL when the backend returned no facet.
   */
  protected function readFacetCounts(array $facets, string $fieldId): ?array {
    if (!isset($facets[$fieldId]) || !is_array($facets[$fieldId])) {
      return NULL;
    }
    $counts = [];
    foreach ($facets[$fieldId] as $row) {
      $filter = (string) ($row['filter'] ?? '');
      if (strlen($filter) > 1 && $filter[0] === '"') {
        $counts[substr($filter, 1, -1)] = (int) ($row['count'] ?? 0);
      }
    }
    return $counts;
  }

  /**
   * {@inheritdoc}
   */
  public function reset(): void {
    $this->claims = [];
  }

}
