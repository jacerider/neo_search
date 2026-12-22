<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_search\Kernel;

use Drupal\Core\Render\RenderContext;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests the search_list binding: the flat list, and the grouped overview.
 *
 * Renders the real search_list component through the binding `drush
 * neo:search:setup` creates, against a database-backed node index.
 */
#[Group('neo_search')]
#[RunTestsInSeparateProcesses]
class SearchListOverviewTest extends KernelTestBase {

  use UserCreationTrait;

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
    'link',
    'linkit',
    'options',
    'views',
    'search_api',
    'search_api_db',
    'neo',
    'neo_icon',
    'neo_twig',
    'neo_settings',
    'neo_color',
    'neo_alchemist',
    'neo_search',
    'neo_search_test',
  ];

  /**
   * The groups the test index maps.
   */
  protected const GROUPS = [
    [
      'id' => 'pages',
      'label' => 'Pages',
      'weight' => 0,
      'keys' => ['entity:node:page'],
    ],
    [
      'id' => 'articles',
      'label' => 'Articles',
      'weight' => 1,
      'keys' => ['entity:node:article'],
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
    $this->installConfig(['search_api', 'node', 'filter']);
    $this->setUpCurrentUser([], ['access content']);

    foreach (['page', 'article'] as $type) {
      NodeType::create(['type' => $type, 'name' => ucfirst($type)])->save();
    }

    Server::create([
      'id' => 'db',
      'name' => 'Database',
      'backend' => 'search_api_db',
      'backend_config' => [
        'database' => 'default:default',
        'min_chars' => 1,
        'matching' => 'words',
      ],
    ])->save();
    $index = Index::create([
      'id' => 'site',
      'name' => 'Site',
      'server' => 'db',
      'datasource_settings' => ['entity:node' => []],
      'tracker_settings' => ['default' => []],
      'field_settings' => [
        'title' => [
          'label' => 'Title',
          'datasource_id' => 'entity:node',
          'property_path' => 'title',
          'type' => 'text',
          'boost' => 1.0,
        ],
      ],
      'options' => ['index_directly' => FALSE],
    ]);
    $index->save();

    // Scores fall in creation order: the more often a title repeats the
    // term, the better it scores. An article holds the best match, so best
    // match puts articles first although the groups list pages first.
    $titles = [
      ['article', 'foo foo foo foo article one'],
      ['page', 'foo foo foo page one'],
      ['page', 'foo foo page two'],
      ['article', 'foo article two'],
      ['page', 'foo page three'],
      ['page', 'unrelated page'],
    ];
    foreach ($titles as [$type, $title]) {
      Node::create(['type' => $type, 'title' => $title, 'status' => 1])->save();
    }
  }

  /**
   * Enables the search group processor and indexes the content.
   */
  protected function enableGroups(array $groups = self::GROUPS): void {
    $index = Index::load('site');
    $index->addProcessor($this->container->get('search_api.plugin_helper')
      ->createProcessorPlugin($index, 'neo_search_group', ['groups' => $groups]));
    $index->save();
  }

  /**
   * Indexes everything.
   */
  protected function index(): void {
    Index::load('site')->indexItems();
  }

  /**
   * Creates the search view and the search_list binding, as setup does.
   *
   * @param array $overview
   *   Overrides for the overview settings setup writes when the index has
   *   the group processor.
   * @param bool $multiple
   *   Whether the `type` group filter accepts several values.
   */
  protected function createSearch(array $overview = [], bool $multiple = FALSE): void {
    $setup = $this->container->get('neo_search.setup');
    $values = $setup->buildViewValues(Index::load('site'), 'search');
    $values['display']['default']['display_options']['pager']['options']['items_per_page'] = 2;
    foreach ($values['display']['default']['display_options']['filters'] as &$filter) {
      if (($filter['expose']['identifier'] ?? NULL) === 'type') {
        $filter['expose']['multiple'] = $multiple;
      }
    }
    unset($filter);
    if (isset($values['third_party_settings']['neo_search']['overview'])) {
      $values['third_party_settings']['neo_search']['overview'] = $overview + $values['third_party_settings']['neo_search']['overview'];
    }
    View::create($values)->save();
    $setup->ensureBinding('neo_search:search_list', 'search', 's');
  }

  /**
   * Renders the search_list binding for a query string.
   */
  protected function renderSearch(array $query): string {
    $request = Request::create('/search', 'GET', $query);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $component = $this->container->get('entity_type.manager')->getStorage('neo_component')->load('search_list');
    $renderer = $this->container->get('renderer');
    $html = (string) $renderer->executeInRenderContext(new RenderContext(), function () use ($component, $renderer) {
      $build = $component->toRenderable();
      return $renderer->render($build);
    });
    return $html;
  }

  /**
   * Tests that a search whose index is disabled renders without results.
   *
   * Search API builds no query then, and both alters used to expect one.
   */
  public function testDisabledIndexRendersNothing(): void {
    $this->enableGroups();
    $this->index();
    $this->createSearch();
    Index::load('site')->disable()->save();
    $html = $this->renderSearch(['s' => 'foo']);
    $this->assertStringNotContainsString('foo article one', $html);
  }

  /**
   * Strips per-render noise so markup can be compared.
   */
  protected function normalize(string $html): string {
    $html = (string) preg_replace('/\s(?:data-neo-[a-z-]*uuid|id)="[^"]*"/', '', $html);
    $html = (string) preg_replace('/form-[a-zA-Z0-9_-]{20,}/', 'form-TOKEN', $html);
    return $html;
  }

  /**
   * Tests that the list renders as before without the overview.
   *
   * The fixture was captured before the overview existed.
   */
  public function testListOutputUnchanged(): void {
    $this->index();
    $this->createSearch();
    $html = $this->normalize($this->renderSearch(['s' => 'foo']));
    $fixture = dirname(__DIR__, 2) . '/fixtures/search-list.html';
    if (getenv('NEO_SEARCH_CAPTURE')) {
      file_put_contents($fixture, $html);
    }
    $this->assertSame(file_get_contents($fixture), $html);
  }

  /**
   * Parses rendered markup for XPath queries.
   */
  protected function dom(string $html): \DOMXPath {
    $dom = new \DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    return new \DOMXPath($dom);
  }

  /**
   * Reads the overview sections: label, count text, titles, view-all href.
   */
  protected function sections(string $html): array {
    $xpath = $this->dom($html);
    $sections = [];
    foreach ($xpath->query('//section[@aria-label]') as $section) {
      $titles = [];
      foreach ($xpath->query('.//li//a', $section) as $link) {
        $titles[] = trim($link->textContent);
      }
      $all = $xpath->query('./a', $section)->item(0);
      $sections[] = [
        'label' => $section->getAttribute('aria-label'),
        'count' => trim($xpath->query('.//h3/following-sibling::span', $section)->item(0)->textContent),
        'titles' => $titles,
        'all' => $all?->getAttribute('href'),
      ];
    }
    return $sections;
  }

  /**
   * Reads the titles of the flat list.
   */
  protected function listTitles(string $html): array {
    $titles = [];
    foreach ($this->dom($html)->query('//ol/li//a') as $link) {
      $titles[] = trim($link->textContent);
    }
    return $titles;
  }

  /**
   * Tests that setup wires the overview only when the index has groups.
   */
  public function testSetupWiresOverview(): void {
    $setup = $this->container->get('neo_search.setup');
    $values = $setup->buildViewValues(Index::load('site'), 'search');
    $this->assertArrayNotHasKey('third_party_settings', $values);
    $this->assertArrayHasKey('neo_search_result_group', $values['display']['default']['display_options']['fields']);

    $this->enableGroups();
    $values = $setup->buildViewValues(Index::load('site'), 'search');
    $this->assertSame([
      'group_filter' => 'type',
      'group_field' => 'neo_search_group',
      'cap' => 200,
      'per_group' => 6,
    ], $values['third_party_settings']['neo_search']['overview']);
    $filter = $values['display']['default']['display_options']['filters']['neo_search_group'];
    $this->assertSame('type', $filter['expose']['identifier']);

    $this->createSearch();
    $settings = $this->container->get('entity_type.manager')->getStorage('neo_component')->load('search_list')->get('settings');
    $this->assertSame('neo_search_groups', $settings['props']['groups']['plugins']['groups']['neo_search_groups']['id']);
    $fields = $settings['props']['items']['plugins']['items']['views']['settings']['shape_fields'];
    $this->assertSame(['field' => '_view:neo_search_result_group'], $fields['group']);
  }

  /**
   * Tests the grouped overview: order, per-group cut, counts, view-all links.
   */
  public function testOverviewSections(): void {
    $this->enableGroups();
    $this->index();
    $this->createSearch(['per_group' => 2]);
    $html = $this->renderSearch(['s' => 'foo', 'page' => '1']);

    $this->assertSame([
      [
        'label' => 'Articles',
        'count' => '2',
        'titles' => ['foo foo foo foo article one', 'foo article two'],
        'all' => NULL,
      ],
      [
        'label' => 'Pages',
        'count' => '3',
        'titles' => ['foo foo foo page one', 'foo foo page two'],
        'all' => '/search?s=foo&type=pages',
      ],
    ], $this->sections($html));
    $this->assertStringContainsString('5 results', $html);
    // The pager does not render in the overview.
    $this->assertStringNotContainsString('pager', $html);
  }

  /**
   * Tests that counts stay exact past the cap, through facets.
   */
  public function testCountsPastCap(): void {
    $this->enableGroups();
    $this->index();
    $this->createSearch(['cap' => 2]);
    $sections = $this->sections($this->renderSearch(['s' => 'foo']));

    $this->assertSame(['Articles', 'Pages'], array_column($sections, 'label'));
    $this->assertSame(['2', '3'], array_column($sections, 'count'));
    $this->assertSame([['foo foo foo foo article one'], ['foo foo foo page one']], array_column($sections, 'titles'));
    $this->assertSame('/search?s=foo&type=articles', $sections[0]['all']);
  }

  /**
   * Tests that a group filter gives the flat paged list for that group.
   */
  public function testGroupFilterGivesPagedList(): void {
    $this->enableGroups();
    $this->index();
    $this->createSearch();
    $html = $this->renderSearch(['s' => 'foo', 'type' => 'pages']);

    $this->assertSame([], $this->sections($html));
    $this->assertSame(['foo foo foo page one', 'foo foo page two'], $this->listTitles($html));
    $this->assertStringContainsString('3 results', $html);
    $this->assertStringContainsString('pager', $html);
  }

  /**
   * Tests a multi-value group filter: one group lists, several overview.
   */
  public function testMultipleGroupFilter(): void {
    $this->enableGroups();
    $this->index();
    $this->createSearch(['per_group' => 2], TRUE);

    $html = $this->renderSearch(['s' => 'foo', 'type' => ['pages']]);
    $this->assertSame([], $this->sections($html));
    $this->assertSame(['foo foo foo page one', 'foo foo page two'], $this->listTitles($html));

    $sections = $this->sections($this->renderSearch(['s' => 'foo', 'type' => ['articles', 'pages']]));
    $this->assertSame(['Articles', 'Pages'], array_column($sections, 'label'));
    $this->assertSame(['2', '3'], array_column($sections, 'count'));
    // View all narrows to the one group, in the filter's array form.
    $this->assertSame('/search?s=foo&type%5B0%5D=pages', $sections[1]['all']);
  }

  /**
   * Tests that a binding without the groups provider keeps the flat list.
   *
   * This is every binding created before the overview existed, and every
   * theme copy of search_list that lacks the `groups` prop.
   */
  public function testBindingWithoutGroupsKeepsList(): void {
    $this->enableGroups();
    $this->index();
    $this->createSearch();
    $component = $this->container->get('entity_type.manager')->getStorage('neo_component')->load('search_list');
    $settings = $component->get('settings');
    unset($settings['props']['groups']['plugins']);
    $component->set('settings', $settings)->save();

    $html = $this->renderSearch(['s' => 'foo']);
    $this->assertSame([], $this->sections($html));
    $this->assertSame(['foo foo foo foo article one', 'foo foo foo page one'], $this->listTitles($html));
    $this->assertStringContainsString('5 results', $html);
  }

  /**
   * Runs the search view and reads the `type` filter's option values.
   *
   * @param array $input
   *   The exposed input.
   * @param bool $facet
   *   Whether the view lists `type` in its facet_filters.
   */
  protected function typeOptions(array $input, bool $facet = TRUE): array {
    $storage = View::load('search');
    $storage->setThirdPartySetting('neo_search', 'facet_filters', $facet ? ['type'] : []);
    $storage->save();
    $view = Views::getView('search');
    $view->setDisplay('default');
    $view->setExposedInput($input);
    $view->execute();
    $options = array_map('strval', array_keys($view->exposed_widgets['type']['#options'] ?? []));
    return array_values(array_diff($options, ['All']));
  }

  /**
   * Tests that facet_filters narrows a filter's options to the results.
   */
  public function testFacetFiltersNarrowOptions(): void {
    $groups = self::GROUPS;
    $groups[] = [
      'id' => 'events',
      'label' => 'Events',
      'weight' => 2,
      'keys' => ['entity:node:event'],
    ];
    $this->enableGroups($groups);
    $this->index();
    $this->createSearch([], TRUE);

    // Off: every option, including a group with no content at all.
    $this->assertSame(['pages', 'articles', 'events'], $this->typeOptions(['s' => 'foo'], FALSE));
    // On: only the groups with results for the keys.
    $this->assertSame(['pages', 'articles'], $this->typeOptions(['s' => 'foo']));
    $this->assertSame(['articles'], $this->typeOptions(['s' => 'article']));
    // An applied option does not narrow its own filter: the sibling stays
    // on offer while the filter is applied.
    $this->assertSame(['pages', 'articles'], $this->typeOptions(['s' => 'foo', 'type' => ['articles']]));
    // Still so when the applied option leaves no results: the keys alone
    // match articles, which a visitor can switch to.
    $this->assertSame(['pages', 'articles'], $this->typeOptions(['s' => 'article', 'type' => ['pages']]));
    // Nothing matches the keys: only what is applied, so it can be unticked.
    $this->assertSame(['pages'], $this->typeOptions(['s' => 'nothing', 'type' => ['pages']]));
    $this->assertSame([], $this->typeOptions(['s' => 'nothing']));
  }

}
