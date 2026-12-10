<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_search\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\search_api\Entity\Index;
use Drupal\Tests\search_api\Functional\ExampleContentTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests real counts from the search_api backend.
 *
 * Runs against a database-backed index with the search group processor on.
 * The database backend can facet, so it covers the facet path; taking the
 * facets feature away covers the over-fetch fallback. Either way each group's
 * count has to match a direct query filtered to that group.
 */
#[Group('neo_search')]
#[RunTestsInSeparateProcesses]
class SearchApiCountsTest extends KernelTestBase {

  use ExampleContentTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'field',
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
    $this->installSchema('node', ['node_access']);
    $this->installEntitySchema('entity_test_mulrev_changed');
    $this->installEntitySchema('search_api_task');
    $this->installEntitySchema('user');
    $this->installConfig([
      'search_api',
      'search_api_test_example_content',
      'search_api_test_db',
      'neo_search',
    ]);
    $this->setUpCurrentUser([], ['view test entity', 'use neo_search']);

    $this->setUpExampleStructure();
    $this->insertExampleContent();

    $index = Index::load('database_search_index');
    $index->addProcessor($this->container->get('search_api.plugin_helper')
      ->createProcessorPlugin($index, 'neo_search_group', [
        'groups' => [
          [
            'id' => 'items',
            'label' => 'Items',
            'weight' => 0,
            'keys' => ['entity:entity_test_mulrev_changed:item'],
          ],
          [
            'id' => 'articles',
            'label' => 'Articles',
            'weight' => 1,
            'keys' => ['entity:entity_test_mulrev_changed:article'],
          ],
        ],
      ]));
    $index->save();
    $this->indexItems('database_search_index');

    $this->config('neo_search.settings')
      ->set('plugin', 'search_api')
      ->set('plugin_settings', [
        'index' => 'database_search_index',
        'fulltext_fields' => [],
        'datasources' => [],
        'bundles' => [],
        'match_mode' => 'direct',
        'highlight' => FALSE,
      ])
      ->set('min_chars', 3)
      ->set('flood_enabled', FALSE)
      ->set('group_by', 'search_group')
      ->set('counts', TRUE)
      ->set('limit', 2)
      ->set('group_limit', 1)
      ->save();
  }

  /**
   * Counts the matches for "foo" directly, optionally within one group.
   */
  protected function directCount(?string $group = NULL): int {
    $query = Index::load('database_search_index')->query();
    $query->keys('foo');
    if ($group) {
      $query->addCondition('neo_search_group', $group);
    }
    return (int) $query->execute()->getResultCount();
  }

  /**
   * Asserts the recorded counts match direct queries.
   */
  protected function assertCountsMatchDirectQueries(array $data): void {
    $total = $this->directCount();
    $this->assertGreaterThan(2, $total, 'The query matches more than the limit.');
    $this->assertSame($total, $data['total']);

    $recorded = $this->container->get('state')->get('neo_search_test.results');
    $this->assertSame($total, $recorded['total']);
    $this->assertNotEmpty($recorded['groups']);
    foreach ($recorded['groups'] as $group => $count) {
      $this->assertSame($this->directCount($group), $count, "The $group count matches a direct query.");
    }
    // The per-group limit holds back items the counts still include.
    $this->assertSame(count($recorded['groups']), $data['shown']);
  }

  /**
   * Tests counts from a facet on the search group field.
   */
  public function testFacetCounts(): void {
    $data = $this->container->get('neo_search.runner')->run('neo_search', 'foo')->data;

    $query = $this->container->get('state')->get('neo_search_test.query');
    $this->assertSame(2, $query['range'], 'Only the limit is fetched.');
    $this->assertSame(['neo_search_group'], array_keys($query['facets']));
    $this->assertCountsMatchDirectQueries($data);
  }

  /**
   * Tests counts from over-fetched results when the server cannot facet.
   */
  public function testOverFetchFallback(): void {
    $this->container->get('state')->set('neo_search_test.no_facets', TRUE);
    $this->config('neo_search.settings')->set('count_fetch', 50)->save();

    $data = $this->container->get('neo_search.runner')->run('neo_search', 'foo')->data;

    $query = $this->container->get('state')->get('neo_search_test.query');
    $this->assertSame(50, $query['range'], 'The count fetch is fetched.');
    $this->assertNull($query['facets']);
    $this->assertCountsMatchDirectQueries($data);
  }

}
