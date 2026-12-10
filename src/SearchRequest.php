<?php

declare(strict_types=1);

namespace Drupal\neo_search;

use Drupal\Core\Session\AccountInterface;

/**
 * A quick search request.
 */
final class SearchRequest {

  /**
   * Constructs a search request.
   *
   * @param string $query
   *   The normalized query (trimmed, whitespace collapsed, case preserved).
   * @param string $rawQuery
   *   The raw query as typed.
   * @param string $variationId
   *   The settings variation id (or the core instance id).
   * @param int $limit
   *   The maximum number of results.
   * @param string $langcode
   *   The interface langcode.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account the search runs as. Plugins MUST NOT bypass access for
   *   this account.
   * @param bool $counts
   *   Whether the variation shows real counts. A plugin that can should
   *   report the full match count with SearchResultSet::setTotal() and, when
   *   it can count per group cheaply, SearchResultSet::setGroupCounts().
   * @param int $countFetch
   *   How many items to fetch when counts are on and the plugin cannot count
   *   per group itself. The runner counts the fetched items per group and
   *   then keeps the best $limit of them. See ::fetchLimit().
   * @param string $groupBy
   *   The variation's grouping mode: none, bundle, entity_type or
   *   search_group.
   */
  public function __construct(
    public readonly string $query,
    public readonly string $rawQuery,
    public readonly string $variationId,
    public readonly int $limit,
    public readonly string $langcode,
    public readonly AccountInterface $account,
    public readonly bool $counts = FALSE,
    public readonly int $countFetch = 0,
    public readonly string $groupBy = 'none',
  ) {}

  /**
   * Gets how many items a plugin that cannot count per group should fetch.
   *
   * The limit itself unless counts are on, in which case the larger of the
   * limit and the count fetch, so the runner has enough items to count.
   */
  public function fetchLimit(): int {
    return $this->counts ? max($this->limit, $this->countFetch) : $this->limit;
  }

}
