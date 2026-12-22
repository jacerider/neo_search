<?php

declare(strict_types=1);

namespace Drupal\neo_search;

use Drupal\search_api\Plugin\views\query\SearchApiQuery;
use Drupal\views\Plugin\views\query\QueryPluginBase;
use Drupal\views\ViewExecutable;

/**
 * Narrows a search view's exposed filters to the options in its results.
 *
 * Opt-in per view, as the third-party setting
 * `third_party_settings.neo_search.facet_filters`: a list of exposed filter
 * identifiers. For each one the query asks the server for an "or" facet on
 * the filter's field, and after execution the filter keeps only the options
 * the facet returned, plus any the visitor has applied. A sidebar then offers
 * "Louis" only when Louis has a result for this query, and a filter with one
 * option left can be hidden by the template.
 *
 * "Or" is what keeps a multi-value filter usable once applied: the filter's
 * own condition is tagged `facet:<field>`, which the facet excludes, so
 * ticking one restaurant still offers the others. Every other filter, and the
 * search keys, still narrow it.
 *
 * Nothing changes when the server cannot facet: the filter keeps every
 * option. Facets carry no counts to the template; the options only shrink.
 */
class SearchFilterOptions {

  /**
   * Gets the facet filters of a view: identifier => index field.
   *
   * @return array<string, string>
   *   The index field of each configured exposed filter, keyed by its
   *   identifier. Identifiers with no exposed filter are skipped.
   */
  public function getFilters(ViewExecutable $view): array {
    $identifiers = $view->storage->getThirdPartySetting('neo_search', 'facet_filters');
    if (!is_array($identifiers) || !$identifiers) {
      return [];
    }
    $filters = [];
    foreach ($view->filter ?? [] as $handler) {
      if (!$handler->isExposed()) {
        continue;
      }
      $identifier = (string) ($handler->options['expose']['identifier'] ?? '');
      if (in_array($identifier, $identifiers, TRUE) && !empty($handler->realField)) {
        $filters[$identifier] = (string) $handler->realField;
      }
    }
    return $filters;
  }

  /**
   * Requests the facets and tags each filter's own condition.
   *
   * Runs from hook_views_query_alter(), after the filters have added their
   * conditions to the views query and before it builds the Search API query
   * from them. A condition on a facet field moves into its own AND group
   * tagged `facet:<field>`, which changes nothing about what matches.
   */
  public function queryAlter(ViewExecutable $view, QueryPluginBase $query): void {
    if (!$query instanceof SearchApiQuery) {
      return;
    }
    $filters = $this->getFilters($view);
    if (!$filters) {
      return;
    }
    try {
      $server = $query->getIndex()->getServerInstance();
      if (!$server || !$server->supportsFeature('search_api_facets')) {
        return;
      }
    }
    catch (\Exception) {
      return;
    }
    $searchQuery = $query->getSearchApiQuery();
    // There is no query when Search API gave up on it, as it does for a
    // disabled index.
    if (!$searchQuery) {
      return;
    }
    $facets = $searchQuery->getOption('search_api_facets', []);
    foreach ($filters as $field) {
      $facets[$field] = [
        'field' => $field,
        'limit' => 0,
        'operator' => 'or',
        'min_count' => 1,
        'missing' => FALSE,
      ];
    }
    $searchQuery->setOption('search_api_facets', $facets);

    // The tagged group has to sit directly on the query: Solr folds a nested
    // group into its parent's filter query, tags and all, so excluding the
    // tag would drop every sibling filter too. That move is only equivalent
    // while the filter's group is ANDed with the rest. Otherwise the
    // condition stays put, and the facet narrows to the applied values.
    if (strtoupper((string) $query->getGroupOperator()) !== 'AND') {
      return;
    }
    $where = &$query->getWhere();
    foreach ($where as &$group) {
      if (strtoupper($group['type'] ?? 'AND') !== 'AND') {
        continue;
      }
      foreach ($group['conditions'] ?? [] as $key => $condition) {
        [$field, $value, $operator] = $condition;
        if (!is_string($field) || !in_array($field, $filters, TRUE)) {
          continue;
        }
        $searchQuery->createAndAddConditionGroup('AND', ['facet:' . $field])
          ->addCondition($field, $value, $operator);
        unset($group['conditions'][$key]);
      }
    }
  }

  /**
   * Trims each facet filter's options to the facet values and applied ones.
   *
   * Runs from hook_views_post_execute(). The options are those of the
   * exposed form the view built, which is what an exposed form, a
   * views_exposed_filters slot and a views_filter prop all read.
   */
  public function postExecute(ViewExecutable $view): void {
    $filters = $this->getFilters($view);
    if (!$filters || !$view->query instanceof SearchApiQuery) {
      return;
    }
    $results = $view->query->getSearchApiResults();
    if (!$results) {
      return;
    }
    // Only a facet queryAlter() requested is read: none were when the server
    // cannot facet. A requested facet missing from the results has no values
    // (Solr leaves those out, and returns no facets at all for zero
    // results), so it trims to the applied options alone.
    $requested = $results->getQuery()->getOption('search_api_facets', []);
    $facets = $results->getExtraData('search_api_facets', []);
    $input = $view->getExposedInput();
    foreach ($filters as $identifier => $field) {
      if (!isset($requested[$field])) {
        continue;
      }
      $facets[$field] = is_array($facets[$field] ?? NULL) ? $facets[$field] : [];
      $options = $view->exposed_widgets[$identifier]['#options'] ?? NULL;
      if (!is_array($options)) {
        continue;
      }
      $keep = array_map('strval', (array) ($input[$identifier] ?? []));
      foreach ($facets[$field] as $row) {
        $keep[] = $this->facetValue((string) ($row['filter'] ?? ''));
      }
      $keep = array_flip($keep);
      foreach ($options as $key => $label) {
        // A hierarchical term select wraps each option in an object keyed
        // numerically (TaxonomyIndexTid::valueForm()).
        $value = is_object($label) && isset($label->option) && is_array($label->option)
          ? array_key_first($label->option)
          : $key;
        $value = (string) $value;
        if ($value !== 'All' && !isset($keep[$value])) {
          unset($options[$key]);
        }
      }
      $view->exposed_widgets[$identifier]['#options'] = $options;
    }
  }

  /**
   * Reads a facet row's value: strings come quoted, numbers bare.
   */
  protected function facetValue(string $filter): string {
    if (strlen($filter) > 1 && $filter[0] === '"' && str_ends_with($filter, '"')) {
      return substr($filter, 1, -1);
    }
    return $filter;
  }

}
