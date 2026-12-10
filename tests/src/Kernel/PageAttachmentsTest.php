<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_search\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the per-variation behavior settings sent to the browser.
 */
#[Group('neo_search')]
#[RunTestsInSeparateProcesses]
class PageAttachmentsTest extends KernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['neo_search']);
    $this->config('neo_search.settings')
      ->set('selectors', '#site-search')
      ->save();
    $this->setUpCurrentUser([], ['use neo_search']);
  }

  /**
   * Builds the page attachments and returns the base variation's settings.
   */
  protected function variation(): array {
    // The repository reads its core settings once, at construction.
    $this->container->set('neo_search.settings', NULL);
    $attachments = [];
    neo_search_page_attachments($attachments);
    $variations = $attachments['#attached']['drupalSettings']['neoSearch']['variations'] ?? [];
    $this->assertArrayHasKey('neo_search', $variations);
    return $variations['neo_search'];
  }

  /**
   * Tests that panel alignment defaults to start and carries end through.
   */
  public function testPanelAlign(): void {
    $this->assertSame('start', $this->variation()['panelAlign']);

    $this->config('neo_search.settings')->set('panel_align', 'end')->save();
    $this->assertSame('end', $this->variation()['panelAlign']);

    // Anything else is treated as the default rather than passed through.
    $this->config('neo_search.settings')->set('panel_align', 'left')->save();
    $this->assertSame('start', $this->variation()['panelAlign']);
  }

}
