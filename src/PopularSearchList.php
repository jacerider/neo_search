<?php

declare(strict_types=1);

namespace Drupal\neo_search;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyTrait;

/**
 * A variation's popular searches, with their links resolved.
 *
 * Carries the cacheability of everything the rows depend on: the variation's
 * config, the search view behind a term without its own link, and whatever a
 * resolved link bubbles.
 */
final class PopularSearchList implements RefinableCacheableDependencyInterface, \Countable, \IteratorAggregate {

  use RefinableCacheableDependencyTrait;

  /**
   * Constructs the list.
   *
   * @param array $rows
   *   Arrays of ['label' => string, 'url' => string], in configured order.
   * @param string $label
   *   The configured heading, e.g. "Popular searches".
   */
  public function __construct(
    public readonly array $rows = [],
    public readonly string $label = '',
  ) {}

  /**
   * {@inheritdoc}
   */
  public function count(): int {
    return count($this->rows);
  }

  /**
   * {@inheritdoc}
   */
  public function getIterator(): \ArrayIterator {
    return new \ArrayIterator($this->rows);
  }

}
