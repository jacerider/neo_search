<?php

declare(strict_types=1);

namespace Drupal\neo_search\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\neo_search\SearchItemData;

/**
 * Fired when card data is resolved for a search result entity.
 *
 * The data arrives with defaults already set: the label's first letter as the
 * initial and the bundle label as the kicker. Subscribers fill or override the
 * rest per bundle, and add whatever their values depend on to the data's
 * cacheability ($event->data->addCacheableDependency()).
 *
 * The context says who asked: "quick" for the quick-search panel, "list" for a
 * results view. Most subscribers can ignore it.
 */
class NeoSearchItemDataEvent extends Event {

  const EVENT_NAME = 'neo_search_item_data';

  /**
   * Constructs the event.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The result entity.
   * @param string $context
   *   The consumer: "quick" or "list".
   * @param \Drupal\neo_search\SearchItemData $data
   *   The data to fill.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account the data is resolved for.
   */
  public function __construct(
    public readonly EntityInterface $entity,
    public readonly string $context,
    public readonly SearchItemData $data,
    public readonly AccountInterface $account,
  ) {}

}
