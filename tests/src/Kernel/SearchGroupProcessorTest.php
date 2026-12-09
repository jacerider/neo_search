<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_search\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\IndexInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the "Search group" Search API processor and the group map.
 */
#[Group('neo_search')]
#[RunTestsInSeparateProcesses]
class SearchGroupProcessorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'options',
    'link',
    'views',
    'search_api',
    'neo',
    'neo_settings',
    'neo_color',
    'neo_alchemist',
    'neo_search',
  ];

  /**
   * The groups the test index maps.
   *
   * The node wildcard sits before the exact page key on purpose: an exact
   * bundle key has to win regardless of group order.
   */
  protected const GROUPS = [
    [
      'id' => 'events',
      'label' => 'Events',
      'weight' => 0,
      'keys' => ['entity:node:event'],
    ],
    [
      'id' => 'content',
      'label' => 'Content',
      'weight' => 1,
      'keys' => ['entity:node:*'],
    ],
    [
      'id' => 'pages',
      'label' => 'Pages',
      'weight' => 2,
      'keys' => ['entity:node:page'],
    ],
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('search_api_task');
    $this->installSchema('search_api', ['search_api_item']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['search_api']);
    foreach (['page', 'article', 'event'] as $type) {
      NodeType::create(['type' => $type, 'name' => ucfirst($type)])->save();
    }
  }

  /**
   * Creates and saves a test index with the processor enabled.
   */
  protected function createIndex(array $configuration): IndexInterface {
    $index = Index::create([
      'id' => 'test',
      'name' => 'Test',
      'tracker_settings' => ['default' => []],
    ]);
    $helper = $this->container->get('search_api.plugin_helper');
    $index->setDatasources($helper->createDatasourcePlugins($index, ['entity:node']));
    $index->addProcessor($helper->createProcessorPlugin($index, 'neo_search_group', $configuration));
    $index->save();
    return Index::load('test');
  }

  /**
   * Gets the indexed search group values of a node.
   */
  protected function groupValues(IndexInterface $index, Node $node): array {
    $item = $this->container->get('search_api.fields_helper')
      ->createItemFromObject($index, $node->getTypedData(), NULL, $index->getDatasource('entity:node'));
    return $item->getField('neo_search_group')->getValues();
  }

  /**
   * Tests the added field, its values and its options.
   */
  public function testIndexedValues(): void {
    $index = $this->createIndex(['groups' => self::GROUPS]);

    // Enabling the processor added the field.
    $field = $index->getField('neo_search_group');
    $this->assertNotNull($field);
    $this->assertSame('string', $field->getType());

    $values = [];
    foreach (['page', 'article', 'event'] as $type) {
      $node = Node::create(['type' => $type, 'title' => $type]);
      $node->save();
      $values[$type] = $this->groupValues($index, $node);
    }
    // Exact bundle key beats the earlier wildcard.
    $this->assertSame(['pages'], $values['page']);
    $this->assertSame(['content'], $values['article']);
    $this->assertSame(['events'], $values['event']);

    // The allowed values drive Search API's views options filter.
    $this->assertSame(
      ['events' => 'Events', 'content' => 'Content', 'pages' => 'Pages'],
      $field->getDataDefinition()->getSetting('allowed_values'),
    );
    $filter = $this->container->get('views.views_data')
      ->get('search_api_index_test')['neo_search_group']['filter'];
    $this->assertSame('search_api_options', $filter['id']);
    $options = call_user_func_array(
      $filter['options callback'],
      $filter['options arguments'],
    );
    $this->assertSame(['events', 'content', 'pages'], array_keys($options));
  }

  /**
   * Tests unmapped items and the fallback group.
   */
  public function testFallback(): void {
    $groups = [self::GROUPS[2]];
    $index = $this->createIndex(['groups' => $groups]);
    $article = Node::create(['type' => 'article', 'title' => 'A']);
    $article->save();
    $this->assertSame([], $this->groupValues($index, $article));

    $processor = $index->getProcessor('neo_search_group');
    $processor->setConfiguration(['groups' => $groups, 'fallback' => 'pages']);
    $this->assertSame('pages', $processor->resolveGroup('entity:node', 'article'));
    // A fallback that names no group is ignored.
    $processor->setConfiguration(['groups' => $groups, 'fallback' => 'gone']);
    $this->assertNull($processor->resolveGroup('entity:node', 'article'));
    // A bare datasource key matches every bundle.
    $all = [
      'id' => 'all',
      'label' => 'All',
      'weight' => 0,
      'keys' => ['entity:node'],
    ];
    $processor->setConfiguration(['groups' => [$all]]);
    $this->assertSame('all', $processor->resolveGroup('entity:node', 'article'));
  }

  /**
   * Tests that a change to the map asks for a reindex.
   */
  public function testRequiresReindexing(): void {
    $index = $this->createIndex(['groups' => self::GROUPS]);
    $processor = $index->getProcessor('neo_search_group');
    $config = $processor->getConfiguration();
    $this->assertTrue($processor->requiresReindexing(NULL, $config));
    $this->assertFalse($processor->requiresReindexing($config, $config));
    // Weights alone (search_api's own key) don't change values.
    $this->assertFalse($processor->requiresReindexing($config, ['weights' => ['add_properties' => 5]] + $config));
    $changed = $config;
    $changed['groups'][0]['keys'] = ['entity:node:page'];
    $this->assertTrue($processor->requiresReindexing($config, $changed));
  }

  /**
   * Tests the group map service.
   */
  public function testGroupMap(): void {
    $map = $this->container->get('neo_search.group_map');
    $this->assertSame([], $map->getGroups('missing'));
    $this->assertNull($map->getFieldId('missing'));

    $this->createIndex(['groups' => self::GROUPS]);
    $this->assertSame('neo_search_group', $map->getFieldId('test'));
    $this->assertSame(
      [
        'events' => ['id' => 'events', 'label' => 'Events', 'weight' => 0],
        'content' => ['id' => 'content', 'label' => 'Content', 'weight' => 1],
        'pages' => ['id' => 'pages', 'label' => 'Pages', 'weight' => 2],
      ],
      $map->getGroups('test'),
    );
    $this->assertSame('pages', $map->resolve('test', 'entity:node', 'page'));
  }

}
