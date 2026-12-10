<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_search\Kernel;

use Drupal\Core\Render\RenderContext;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\search_api\Functional\ExampleContentTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the neo_search_item_data Views field on a Search API view.
 *
 * Runs a real view against a database-backed index, so it covers the views
 * data registration, the field's config schema, and reading the row entity off
 * a Search API result.
 */
#[Group('neo_search')]
#[RunTestsInSeparateProcesses]
class SearchItemDataViewsFieldTest extends KernelTestBase {

  use ExampleContentTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'field',
    'file',
    'image',
    'filter',
    'link',
    'node',
    'options',
    'search_api',
    'search_api_db',
    'search_api_test',
    'search_api_test_db',
    'search_api_test_example_content',
    'system',
    'text',
    'user',
    'views',
    'neo',
    'neo_settings',
    'neo_color',
    'neo_alchemist',
    'neo_search',
    'neo_search_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('search_api', ['search_api_item']);
    $this->installEntitySchema('entity_test_mulrev_changed');
    $this->installEntitySchema('search_api_task');
    $this->installEntitySchema('user');
    $this->installConfig([
      'search_api',
      'search_api_test_example_content',
      'search_api_test_db',
    ]);
    $this->setUpCurrentUser([], ['view test entity']);

    $this->setUpExampleStructure();
    $this->insertExampleContent();
    $this->indexItems('database_search_index');

    $field = fn (string $id, array $options) => [
      'id' => $id,
      'table' => 'search_api_index_database_search_index',
      'field' => 'neo_search_item_data',
      'plugin_id' => 'neo_search_item_data',
    ] + $options;
    View::create([
      'id' => 'neo_search_cards',
      'label' => 'Cards',
      'base_table' => 'search_api_index_database_search_index',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_title' => 'Default',
          'display_plugin' => 'default',
          'position' => 0,
          'display_options' => [
            'query' => ['type' => 'search_api_query', 'options' => []],
            'style' => ['type' => 'default'],
            'row' => ['type' => 'fields'],
            'pager' => ['type' => 'none', 'options' => ['offset' => 0]],
            'sorts' => [
              'id' => [
                'id' => 'id',
                'table' => 'search_api_index_database_search_index',
                'field' => 'id',
                'plugin_id' => 'search_api',
                'order' => 'ASC',
              ],
            ],
            'fields' => [
              'kicker' => $field('kicker', ['key' => 'kicker']),
              'meta' => $field('meta', ['key' => 'meta']),
              'badges' => $field('badges', ['key' => 'badges', 'separator' => ' | ']),
              'image_url' => $field('image_url', ['key' => 'image_url']),
              'initial' => $field('initial', ['key' => 'initial']),
              'flags' => $field('flags', ['key' => 'flags']),
              'entity_id' => $field('entity_id', ['key' => 'entity_id']),
            ],
          ],
        ],
      ],
    ])->save();
  }

  /**
   * Tests the field values per row, and the whole data through getValue().
   */
  public function testFieldExposesItemData(): void {
    $this->container->get('state')->set('neo_search_test.item_data', [
      'article' => [
        'kicker' => 'From the journal',
        'meta' => 'Sat, Mar 14',
        'badges' => ['Past', 'New'],
        'image' => ['public://cover.png', 'Cover', 10, 10],
        'flags' => ['simple' => TRUE, 'gift' => FALSE, 'new' => TRUE],
      ],
    ]);

    $view = Views::getView('neo_search_cards');
    $renderer = $this->container->get('renderer');
    $rows = $renderer->executeInRenderContext(new RenderContext(), function () use ($view) {
      $view->execute();
      $rows = [];
      foreach ($view->result as $index => $row) {
        $entity = $row->_entity;
        $keys = [
          'kicker',
          'meta',
          'badges',
          'image_url',
          'initial',
          'flags',
          'entity_id',
        ];
        foreach ($keys as $key) {
          $rows[$entity->bundle()][$entity->id()][$key] = (string) $view->style_plugin->getField($index, $key);
        }
      }
      return $rows;
    });

    $this->assertCount(5, $view->result);
    foreach ($rows['article'] as $id => $values) {
      $this->assertSame((string) $id, $values['entity_id']);
      $this->assertSame('From the journal', $values['kicker']);
      $this->assertSame('Sat, Mar 14', $values['meta']);
      $this->assertSame('Past | New', $values['badges']);
      $this->assertSame('simple new', $values['flags']);
      $this->assertStringEndsWith('/cover.png', $values['image_url']);
    }
    // Items without subscriber data keep the defaults.
    foreach ($rows['item'] as $values) {
      $this->assertSame('item', $values['kicker']);
      $this->assertSame('', $values['meta']);
      $this->assertSame('', $values['image_url']);
      $this->assertNotSame('', $values['initial']);
      $this->assertSame('', $values['flags']);
    }

    // Code reads every key at once.
    $data = $view->field['kicker']->getValue($view->result[3]);
    $this->assertSame([
      'image',
      'kicker',
      'meta',
      'crumb',
      'badges',
      'initial',
      'flags',
    ], array_keys($data));
  }

}
