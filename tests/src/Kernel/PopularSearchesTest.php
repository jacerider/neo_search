<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_search\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\neo_search\Controller\SearchController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests popular searches: the service and the empty-query panel state.
 */
#[Group('neo_search')]
#[RunTestsInSeparateProcesses]
class PopularSearchesTest extends KernelTestBase {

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
    'neo_search_test',
  ];

  /**
   * The configured rows.
   */
  protected const ROWS = [
    ['term' => 'Pasta & wine', 'url' => ''],
    ['term' => 'Catering', 'url' => '/catering'],
    ['term' => '  ', 'url' => '/ignored'],
    ['term' => 'Elsewhere', 'url' => 'https://example.com/gifts?a=1'],
    ['term' => 'Bare path', 'url' => 'menu'],
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['neo_search']);
    $this->config('neo_search.settings')
      ->set('plugin', 'test')
      ->set('min_chars', 3)
      ->set('flood_enabled', FALSE)
      ->set('all_results_type', 'url')
      ->set('all_results_url', '/search?s=[query]&type=[group]')
      ->set('popular', self::ROWS)
      ->set('popular_label', 'Popular searches')
      ->save();
  }

  /**
   * Tests the rows the service returns, with their links resolved.
   */
  public function testServiceResolvesRows(): void {
    $list = $this->container->get('neo_search.popular')->get('neo_search');
    $this->assertSame('Popular searches', $list->label);
    $this->assertSame([
      // No link: the all-results URL for the term, without the group param.
      ['label' => 'Pasta & wine', 'url' => '/search?s=Pasta%20%26%20wine'],
      ['label' => 'Catering', 'url' => '/catering'],
      ['label' => 'Elsewhere', 'url' => 'https://example.com/gifts?a=1'],
      ['label' => 'Bare path', 'url' => '/menu'],
    ], $list->rows);
    $this->assertCount(4, $list);
    $this->assertContains('config:neo_search.settings', $list->getCacheTags());
  }

  /**
   * Tests that a row needing the all-results URL is dropped without one.
   */
  public function testServiceDropsRowsWithoutUrl(): void {
    $this->config('neo_search.settings')->set('all_results_type', 'none')->save();
    $list = $this->container->get('neo_search.popular')->get('neo_search');
    $this->assertSame(['Catering', 'Elsewhere', 'Bare path'], array_column($list->rows, 'label'));
  }

  /**
   * Tests an unknown variation and an empty list.
   */
  public function testServiceEmpty(): void {
    // Settings are read once per request, so configure before the first get.
    $this->config('neo_search.settings')->set('popular', [])->save();
    $service = $this->container->get('neo_search.popular');
    $this->assertCount(0, $service->get('no_such_variation'));
    $this->assertCount(0, $service->get('neo_search'));
  }

  /**
   * Tests the popular state: chips, no backend call, and a cached repeat.
   */
  public function testEmptyQueryRendersPopularState(): void {
    $runner = $this->container->get('neo_search.runner');
    $state = $this->container->get('state');

    $data = $runner->run('neo_search', '')->data;
    $this->assertSame('', $data['query']);
    $this->assertSame(4, $data['popular']);
    $this->assertFalse($data['empty']);
    $this->assertNull($data['emptyMessage']);

    $html = $data['html'];
    $this->assertStringContainsString('Popular searches', $html);
    preg_match_all('/<a href="([^"]*)" role="option"[^>]*>(.*?)<\/a>/s', $html, $matches);
    $this->assertSame([
      '/search?s=Pasta%20%26%20wine',
      '/catering',
      'https://example.com/gifts?a=1',
      '/menu',
    ], $matches[1]);
    // The label is plain text, escaped by twig.
    $this->assertSame('Pasta &amp; wine', trim($matches[2][0]));
    $this->assertSame(0, (int) $state->get('neo_search_test.calls', 0), 'The backend is never asked.');

    // Cached like any other query: a second run serves the same entry.
    $this->config('neo_search.settings')->set('popular_label', 'Changed')->save();
    $this->assertStringNotContainsString('Changed', $runner->run('neo_search', '')->data['html']);
  }

  /**
   * Tests that only the exact empty query bypasses the length gate.
   */
  public function testShortQueryStillGated(): void {
    $data = $this->container->get('neo_search.runner')->run('neo_search', 'pa')->data;
    $this->assertArrayNotHasKey('popular', $data);
    $this->assertTrue($data['empty']);
    $this->assertStringNotContainsString('role="option"', $data['html']);
    $this->assertSame(0, (int) $this->container->get('state')->get('neo_search_test.calls', 0));
  }

  /**
   * Tests that without popular searches the empty query is gated as before.
   */
  public function testEmptyQueryWithoutPopular(): void {
    $this->config('neo_search.settings')->set('popular', [])->save();
    $data = $this->container->get('neo_search.runner')->run('neo_search', '')->data;
    $this->assertArrayNotHasKey('popular', $data);
    $this->assertTrue($data['empty']);
    $this->assertSame(0, $data['total']);
  }

  /**
   * Tests the endpoint with an empty `q`.
   */
  public function testEndpoint(): void {
    $controller = SearchController::create($this->container);
    $response = $controller(Request::create('/api/neo/search/neo_search', 'GET', ['q' => '']), 'neo_search');
    $this->assertSame(200, $response->getStatusCode());
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame(4, $data['popular']);
    $this->assertStringContainsString('href="/catering"', $data['html']);
    $this->assertContains('url.query_args:q', $response->getCacheableMetadata()->getCacheContexts());
  }

}
