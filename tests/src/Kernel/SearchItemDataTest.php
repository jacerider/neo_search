<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_search\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\image\Entity\ImageStyle;
use Drupal\KernelTests\KernelTestBase;
use Drupal\neo_search\SearchItemDataResolver;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the item data resolver, its event and the panel's card data.
 */
#[Group('neo_search')]
#[RunTestsInSeparateProcesses]
class SearchItemDataTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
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
    'neo_search_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'image', 'neo_search']);
    $this->config('neo_search.settings')
      ->set('plugin', 'test')
      ->set('min_chars', 3)
      ->set('flood_enabled', FALSE)
      ->save();
    $this->setUpCurrentUser([], ['access content']);

    foreach (['page', 'insight', 'project'] as $type) {
      NodeType::create(['type' => $type, 'name' => ucfirst($type)])->save();
    }
    // The same ids, labels and bundles as the TestSearch fixtures, so its
    // results resolve to these nodes.
    $fixtures = [
      1 => ['Alpha page', 'page'],
      2 => ['Beta insight', 'insight'],
      3 => ['Gamma page', 'page'],
      4 => ['Delta project', 'project'],
    ];
    foreach ($fixtures as $nid => [$title, $type]) {
      Node::create([
        'nid' => $nid,
        'type' => $type,
        'title' => $title,
        'status' => 1,
      ])->save();
    }
  }

  /**
   * Gets the resolver.
   */
  protected function resolver(): SearchItemDataResolver {
    return $this->container->get('neo_search.item_data');
  }

  /**
   * Runs a query and returns the panel HTML.
   */
  protected function panel(string $query): string {
    return $this->container->get('neo_search.runner')
      ->run('neo_search', $query)->data['html'];
  }

  /**
   * Sets the test subscriber's per-bundle card data.
   */
  protected function setItemData(array $config): void {
    $this->container->get('state')->set('neo_search_test.item_data', $config);
  }

  /**
   * Tests the defaults with no subscriber data, and the memo.
   */
  public function testDefaults(): void {
    $node = Node::load(2);
    $data = $this->resolver()->resolve($node, 'quick');
    $this->assertSame('Insight', $data->kicker);
    $this->assertSame('B', $data->initial);
    $this->assertNull($data->meta);
    $this->assertNull($data->image);
    $this->assertSame([], $data->crumb);
    $this->assertSame([], $data->badges);
    $this->assertContains('node:2', $data->getCacheTags());

    // Memoized per context: a second call does not dispatch again, and hands
    // back its own copy.
    $again = $this->resolver()->resolve($node, 'quick');
    $this->assertNotSame($data, $again);
    $this->assertEquals($data->toProps(), $again->toProps());
    $this->assertSame(1, $this->container->get('state')->get('neo_search_test.item_data_calls'));
    $this->resolver()->resolve($node, 'list');
    $this->assertSame(2, $this->container->get('state')->get('neo_search_test.item_data_calls'));
  }

  /**
   * Tests that subscriber data reaches the panel.
   */
  public function testPanelShowsSubscriberData(): void {
    $this->setItemData([
      'page' => [
        'kicker' => 'Featured',
        'meta' => '$85.95',
        'badges' => ['Past'],
        'image' => ['public://card.png', 'A card', 40, 30],
      ],
    ]);
    $this->config('neo_search.settings')->set('item_data', TRUE)->save();

    $html = $this->panel('page');
    $this->assertStringContainsString('Featured', $html);
    $this->assertStringContainsString('$85.95', $html);
    $this->assertStringContainsString('Past', $html);
    $this->assertMatchesRegularExpression('#<img src="[^"]*/card\.png" alt="" width="40" height="30"#', $html);
    // The option contract still holds.
    preg_match_all('/<a[^>]*role="option"[^>]*>/', $html, $matches);
    $this->assertCount(2, $matches[0]);
    foreach ($matches[0] as $tag) {
      $this->assertStringContainsString('href="', $tag);
    }

    // A bundle without subscriber data gets the defaults: the bundle label as
    // the kicker, and the initial tile in place of an image.
    $html = $this->panel('insight');
    $this->assertStringContainsString('Insight', $html);
    $this->assertMatchesRegularExpression('#aria-hidden="true">B</span>#', $html);
    $this->assertStringNotContainsString('<img', $html);
  }

  /**
   * Tests the image style setting and the actions staying out of the panel.
   */
  public function testImageStyle(): void {
    ImageStyle::create([
      'name' => 'thumb',
      'label' => 'Thumb',
      'effects' => [
        'scale' => [
          'id' => 'image_scale',
          'uuid' => 'a7d4b8b2-0000-4000-8000-000000000001',
          'weight' => 0,
          'data' => ['width' => 20, 'height' => NULL, 'upscale' => FALSE],
        ],
      ],
    ])->save();
    $this->setItemData([
      'page' => [
        'image' => ['public://card.png', 'A card', 40, 30],
        'action' => '<form class="buy-now"></form>',
      ],
    ]);
    $this->config('neo_search.settings')
      ->set('item_data', TRUE)
      ->set('image_style', 'thumb')
      ->save();

    $payload = $this->container->get('neo_search.runner')->run('neo_search', 'page');
    $html = $payload->data['html'];
    $this->assertMatchesRegularExpression('#<img src="/[^"]*/styles/thumb/public/card\.png\?itok=[^"]+" alt="" width="20" height="15"#', $html);
    $this->assertContains('config:image.style.thumb', $payload->cacheability->getCacheTags());
    $this->assertStringNotContainsString('buy-now', $html);
  }

  /**
   * Tests that a dependency a subscriber adds invalidates the cached panel.
   */
  public function testSubscriberDependencyInvalidatesPanel(): void {
    $this->setItemData(['page' => ['parent' => ['node', 4]]]);
    $this->config('neo_search.settings')->set('item_data', TRUE)->save();

    $payload = $this->container->get('neo_search.runner')->run('neo_search', 'page');
    $this->assertStringContainsString('Delta project', $payload->data['html']);
    $this->assertContains('node:4', $payload->cacheability->getCacheTags());

    $parent = Node::load(4);
    $parent->setTitle('Renamed project')->save();
    // A new request would start with an empty memo.
    $this->resolver()->reset();
    $state = $this->container->get('state');
    $calls = $state->get('neo_search_test.calls');

    $html = $this->panel('page');
    $this->assertStringContainsString('Renamed project', $html);
    $this->assertStringNotContainsString('Delta project', $html);
    $this->assertSame($calls + 1, $state->get('neo_search_test.calls'), 'The cached panel was invalidated.');
  }

  /**
   * Tests setting the image from an image field.
   */
  public function testImageFromField(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_image',
      'entity_type' => 'node',
      'type' => 'image',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_image',
      'entity_type' => 'node',
      'bundle' => 'page',
    ])->save();
    $file = File::create(['uri' => 'public://photo.jpg']);
    $file->setPermanent();
    $file->save();
    $node = Node::load(1);
    $node->set('field_image', [
      'target_id' => $file->id(),
      'alt' => 'A photo',
      'width' => 800,
      'height' => 600,
    ])->save();
    $this->setItemData(['page' => ['image_field' => 'field_image']]);

    $data = $this->resolver()->resolve(Node::load(1), 'list');
    $this->assertSame('public://photo.jpg', $data->image['uri']);
    $this->assertSame('A photo', $data->image['alt']);
    $this->assertSame(800, $data->image['width']);
    $this->assertContains('file:' . $file->id(), $data->getCacheTags());

    // Unprepared, the image stays out of the props.
    $this->assertNull($data->toProps()['image']);
    $this->resolver()->prepareImage($data, '', $data);
    $props = $data->toProps();
    $this->assertStringEndsWith('/photo.jpg', $props['image']['url']);
    $this->assertStringStartsWith('/', $props['image']['url']);
  }

  /**
   * Tests that a max-age in the card data limits the cached envelope.
   *
   * An Experience turns "Past" at its end; the stored panel response must
   * not outlive that.
   */
  public function testMaxAgeLimitsCachedEnvelope(): void {
    $this->config('neo_search.settings')->set('item_data', TRUE)->save();
    // Kernel tests keep cache bins in memory; read the stored entries.
    $bin = $this->container->get('cache.neo_search');
    $expires = fn () => array_values(array_map(
      fn ($entry) => (string) $entry->expire,
      (fn () => $this->cache)->call($bin),
    ));

    $this->setItemData(['page' => ['max_age' => 60]]);
    $payload = $this->container->get('neo_search.runner')->run('neo_search', 'page');
    $this->assertSame(60, $payload->cacheability->getCacheMaxAge());
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->assertSame([(string) ($now + 60)], $expires());

    // Without a max-age the entry is permanent, as before. Each run starts
    // as a new request would: empty bin, empty resolver memo.
    $this->container->get('cache.neo_search')->deleteAll();
    $this->resolver()->reset();
    $this->setItemData(['page' => ['kicker' => 'Featured']]);
    $this->container->get('neo_search.runner')->run('neo_search', 'page');
    $this->assertSame(['-1'], $expires());

    // A max-age of 0 is not stored at all.
    $this->container->get('cache.neo_search')->deleteAll();
    $this->resolver()->reset();
    $this->setItemData(['page' => ['max_age' => 0]]);
    $this->container->get('neo_search.runner')->run('neo_search', 'page');
    $this->assertSame([], $expires());
  }

}
