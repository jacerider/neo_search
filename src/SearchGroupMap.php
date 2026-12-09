<?php

declare(strict_types=1);

namespace Drupal\neo_search;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\neo_search\Plugin\search_api\processor\SearchGroup;

/**
 * Looks up an index's search groups.
 *
 * The one place callers (the quick search backend, views fields, filters)
 * read group ids, labels and order from, so the map is only ever defined in
 * the index's "Search group" processor settings.
 */
class SearchGroupMap {

  /**
   * Constructs the search group map.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Gets the enabled search group processor of an index.
   *
   * @param \Drupal\search_api\IndexInterface|string $index
   *   The index or its id.
   */
  public function getProcessor($index): ?SearchGroup {
    $index = $this->loadIndex($index);
    if (!$index || !$index->isValidProcessor('neo_search_group')) {
      return NULL;
    }
    $processor = $index->getProcessor('neo_search_group');
    return $processor instanceof SearchGroup ? $processor : NULL;
  }

  /**
   * Gets the groups of an index, keyed by id, in weight order.
   *
   * @param \Drupal\search_api\IndexInterface|string $index
   *   The index or its id.
   *
   * @return array<string, array{id: string, label: string, weight: int}>
   *   The groups; empty when the processor is not enabled.
   */
  public function getGroups($index): array {
    $groups = $this->getProcessor($index)?->getGroups() ?? [];
    return array_map(
      fn (array $group) => array_diff_key($group, ['keys' => TRUE]),
      $groups,
    );
  }

  /**
   * Resolves the group of an item.
   *
   * @param \Drupal\search_api\IndexInterface|string $index
   *   The index or its id.
   * @param string $datasourceId
   *   The datasource id, e.g. "entity:node".
   * @param string|null $bundle
   *   The bundle, if any.
   */
  public function resolve($index, string $datasourceId, ?string $bundle): ?string {
    return $this->getProcessor($index)?->resolveGroup($datasourceId, $bundle);
  }

  /**
   * Gets the id of the index field holding the search group.
   *
   * @param \Drupal\search_api\IndexInterface|string $index
   *   The index or its id.
   */
  public function getFieldId($index): ?string {
    $index = $this->loadIndex($index);
    if (!$index) {
      return NULL;
    }
    foreach ($index->getFields() as $fieldId => $field) {
      if ($field->getDatasourceId() === NULL && $field->getPropertyPath() === SearchGroup::PROPERTY) {
        return $fieldId;
      }
    }
    return NULL;
  }

  /**
   * Loads an index from an id, passing an index object through.
   *
   * @param \Drupal\search_api\IndexInterface|string $index
   *   The index or its id.
   *
   * @return \Drupal\search_api\IndexInterface|null
   *   The index.
   */
  protected function loadIndex($index) {
    if (is_string($index)) {
      return $index === '' ? NULL : $this->entityTypeManager->getStorage('search_api_index')->load($index);
    }
    return $index;
  }

}
