<?php

declare(strict_types=1);

namespace Drupal\neo_search_test\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\State\StateInterface;
use Drupal\neo_search\Event\NeoSearchItemDataEvent;
use Drupal\neo_search\Event\NeoSearchResultsEvent;
use Drupal\neo_search\SearchResultItem;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Injects results for "inject-me", and fills card data from state.
 *
 * Also records what tests need to see from outside the runner: the groups
 * and counts the results event receives, and the Search API query the
 * search_api backend runs. And it can take the facets feature away from every
 * Search API server, to exercise the over-fetch fallback.
 */
class NeoSearchTestSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the subscriber.
   */
  public function __construct(
    protected StateInterface $state,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Search API events by name: their classes only autoload when
    // search_api is installed, and not every test installs it.
    return [
      NeoSearchResultsEvent::EVENT_NAME => 'onResults',
      NeoSearchItemDataEvent::EVENT_NAME => 'onItemData',
      'search_api.determining_server_features' => 'onServerFeatures',
      'search_api.query_pre_execute' => 'onQueryPreExecute',
    ];
  }

  /**
   * Injects an item in a new group.
   */
  public function onResults(NeoSearchResultsEvent $event): void {
    $groups = [];
    foreach ($event->results->getGroups() as $group) {
      $groups[$group['id']] = $group['count'] ?? NULL;
    }
    $this->state->set('neo_search_test.results', [
      'groups' => $groups,
      'total' => $event->results->getTotal(),
      'items' => count($event->results),
    ]);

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
   * Removes the facets feature when neo_search_test.no_facets is set.
   *
   * @param \Drupal\search_api\Event\DeterminingServerFeaturesEvent $event
   *   The event.
   */
  public function onServerFeatures($event): void {
    if ($this->state->get('neo_search_test.no_facets')) {
      $features = &$event->getFeatures();
      $features = array_values(array_diff($features, ['search_api_facets']));
    }
  }

  /**
   * Records the range and facets of a neo_search Search API query.
   *
   * @param \Drupal\search_api\Event\QueryPreExecuteEvent $event
   *   The event.
   */
  public function onQueryPreExecute($event): void {
    $query = $event->getQuery();
    if (!$query->hasTag('neo_search')) {
      return;
    }
    $this->state->set('neo_search_test.query', [
      'range' => $query->getOption('limit'),
      'facets' => $query->getOption('search_api_facets'),
    ]);
  }

  /**
   * Fills card data per bundle from the neo_search_test.item_data state.
   *
   * Keys per bundle: kicker, meta, crumb, badges, flags, max_age, image
   * (setImage() arguments), image_field, parent ([entity type, id], whose
   * label becomes the meta) and action (markup).
   */
  public function onItemData(NeoSearchItemDataEvent $event): void {
    $state = $this->state;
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
    $data->flags = $config['flags'] ?? $data->flags;
    if (isset($config['max_age'])) {
      $data->mergeCacheMaxAge($config['max_age']);
    }
    if (isset($config['image'])) {
      $data->setImage(...$config['image']);
    }
    if (isset($config['image_field']) && $event->entity instanceof FieldableEntityInterface) {
      $data->setImageFromField($event->entity, $config['image_field'], $event->account);
    }
    if (isset($config['parent'])) {
      [$entityTypeId, $id] = $config['parent'];
      $parent = $this->entityTypeManager->getStorage($entityTypeId)->load($id);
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
