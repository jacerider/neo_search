<?php

declare(strict_types=1);

namespace Drupal\neo_search_test\EventSubscriber;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\neo_search\Event\NeoSearchItemDataEvent;
use Drupal\neo_search\Event\NeoSearchResultsEvent;
use Drupal\neo_search\SearchResultItem;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Injects results for "inject-me", and fills card data from state.
 */
class NeoSearchTestSubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      NeoSearchResultsEvent::EVENT_NAME => 'onResults',
      NeoSearchItemDataEvent::EVENT_NAME => 'onItemData',
    ];
  }

  /**
   * Injects an item in a new group.
   */
  public function onResults(NeoSearchResultsEvent $event): void {
    if ($event->request->query !== 'inject-me') {
      return;
    }
    $item = new SearchResultItem(
      id: 'injected:1',
      label: 'Injected result',
      url: '/injected',
    );
    $event->results->addItem($item);
    $groups = $event->results->getGroups();
    $groups[] = [
      'id' => 'injected',
      'label' => 'Injected group',
      'weight' => 100,
      'items' => [$item],
    ];
    $event->results->setGroups($groups);
    $event->addCacheTags(['neo_search_test:injected']);
  }

  /**
   * Fills card data per bundle from the neo_search_test.item_data state.
   *
   * Keys per bundle: kicker, meta, crumb, badges, image (setImage()
   * arguments), image_field, parent ([entity type, id], whose label becomes
   * the meta) and action (markup).
   */
  public function onItemData(NeoSearchItemDataEvent $event): void {
    $state = \Drupal::state();
    $state->set('neo_search_test.item_data_calls', (int) $state->get('neo_search_test.item_data_calls', 0) + 1);
    $config = $state->get('neo_search_test.item_data', [])[$event->entity->bundle()] ?? NULL;
    if (!$config) {
      return;
    }
    $data = $event->data;
    $data->kicker = $config['kicker'] ?? $data->kicker;
    $data->meta = $config['meta'] ?? $data->meta;
    $data->crumb = $config['crumb'] ?? $data->crumb;
    $data->badges = $config['badges'] ?? $data->badges;
    if (isset($config['image'])) {
      $data->setImage(...$config['image']);
    }
    if (isset($config['image_field']) && $event->entity instanceof FieldableEntityInterface) {
      $data->setImageFromField($event->entity, $config['image_field'], $event->account);
    }
    if (isset($config['parent'])) {
      [$entityTypeId, $id] = $config['parent'];
      $parent = \Drupal::entityTypeManager()->getStorage($entityTypeId)->load($id);
      if ($parent) {
        $data->meta = $parent->label();
        $data->addCacheableDependency($parent);
      }
    }
    if (isset($config['action'])) {
      $data->actions['buy'] = ['#markup' => $config['action']];
    }
  }

}
