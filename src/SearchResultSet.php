<?php

declare(strict_types=1);

namespace Drupal\neo_search;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyTrait;

/**
 * A mutable, cacheability-carrying set of quick search results.
 */
final class SearchResultSet implements RefinableCacheableDependencyInterface, \Countable {

  use RefinableCacheableDependencyTrait;

  /**
   * The result items.
   *
   * @var \Drupal\neo_search\SearchResultItem[]
   */
  protected array $items = [];

  /**
   * The grouped results.
   *
   * Each group is ['id' => string, 'label' => string, 'weight' => int,
   * 'items' => SearchResultItem[]].
   *
   * @var array
   */
  protected array $groups = [];

  /**
   * The search groups the backend knows, keyed by id.
   *
   * Each is ['id' => string, 'label' => string, 'weight' => int]. Supplies
   * labels and order to the `search_group` grouping mode.
   *
   * @var array
   */
  protected array $groupDefinitions = [];

  /**
   * The backend's full match count, when the plugin reported one.
   */
  protected ?int $total = NULL;

  /**
   * Match counts per group key, when the plugin reported them.
   *
   * @var int[]|null
   */
  protected ?array $groupCounts = NULL;

  /**
   * Adds an item.
   */
  public function addItem(SearchResultItem $item): static {
    $this->items[$item->id] = $item;
    return $this;
  }

  /**
   * Removes an item by id.
   */
  public function removeItem(string $id): static {
    unset($this->items[$id]);
    foreach ($this->groups as &$group) {
      $group['items'] = array_filter($group['items'], fn (SearchResultItem $item) => $item->id !== $id);
    }
    return $this;
  }

  /**
   * Gets the items.
   *
   * @return \Drupal\neo_search\SearchResultItem[]
   *   The items, keyed by item id.
   */
  public function getItems(): array {
    return $this->items;
  }

  /**
   * Replaces all items.
   *
   * @param \Drupal\neo_search\SearchResultItem[] $items
   *   The items.
   */
  public function setItems(array $items): static {
    $this->items = [];
    foreach ($items as $item) {
      $this->addItem($item);
    }
    return $this;
  }

  /**
   * Gets the groups.
   */
  public function getGroups(): array {
    return $this->groups;
  }

  /**
   * Sets the groups.
   *
   * @param array $groups
   *   Arrays of ['id', 'label', 'weight', 'items' => SearchResultItem[]].
   */
  public function setGroups(array $groups): static {
    $this->groups = $groups;
    return $this;
  }

  /**
   * Gets the search group definitions.
   *
   * @return array
   *   Arrays of ['id', 'label', 'weight'], keyed by id.
   */
  public function getGroupDefinitions(): array {
    return $this->groupDefinitions;
  }

  /**
   * Sets the search group definitions.
   *
   * @param array $definitions
   *   Arrays of ['id', 'label', 'weight'], keyed by id.
   */
  public function setGroupDefinitions(array $definitions): static {
    $this->groupDefinitions = $definitions;
    return $this;
  }

  /**
   * Gets the full match count.
   *
   * @return int|null
   *   The number of matches before any limit, or NULL when nobody reported
   *   one. Only set when the variation shows counts.
   */
  public function getTotal(): ?int {
    return $this->total;
  }

  /**
   * Sets the full match count.
   *
   * A results event subscriber that adds or removes items should adjust it.
   */
  public function setTotal(?int $total): static {
    $this->total = $total;
    return $this;
  }

  /**
   * Gets the match counts per group key.
   *
   * @return int[]|null
   *   Counts keyed the way the variation groups (a search group id when it
   *   groups by search group), or NULL when the plugin did not count.
   */
  public function getGroupCounts(): ?array {
    return $this->groupCounts;
  }

  /**
   * Sets the match counts per group key.
   *
   * @param int[]|null $counts
   *   Counts keyed by group key. NULL has the runner count the fetched items
   *   instead.
   */
  public function setGroupCounts(?array $counts): static {
    $this->groupCounts = $counts;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function count(): int {
    return count($this->items);
  }

}
