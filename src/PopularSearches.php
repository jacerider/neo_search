<?php

declare(strict_types=1);

namespace Drupal\neo_search;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Url;
use Drupal\neo_settings\SettingsRepositoryInterface;

/**
 * Reads a variation's curated popular searches.
 *
 * The quick search panel shows them when the input is empty, and anything
 * else (a results page with no results, say) can show the same list.
 */
class PopularSearches {

  /**
   * Constructs the service.
   */
  public function __construct(
    protected SettingsRepositoryInterface $settingsRepository,
    protected SearchResultsUrl $resultsUrl,
  ) {}

  /**
   * Gets a variation's popular searches.
   *
   * A row with its own link keeps it: an internal path (`/menu`), any URI
   * Drupal understands (`internal:/menu`, `entity:node/1`) or an external URL.
   * A row without one links to the variation's all-results URL for its term,
   * and is dropped when the variation has none. A link that does not resolve
   * drops its row too.
   *
   * @param string $variation
   *   The variation id, with or without the plugin id prefix.
   *
   * @return \Drupal\neo_search\PopularSearchList
   *   The rows. Empty for an unknown variation or an empty list, which means
   *   the feature is off.
   */
  public function get(string $variation): PopularSearchList {
    $settings = $this->settingsRepository->get($variation, FALSE);
    if (!$settings) {
      return new PopularSearchList();
    }
    $values = $settings->getValues();
    $cacheability = (new CacheableMetadata())->addCacheTags(['config:neo_search.settings']);
    if ($settings->isVariation()) {
      $cacheability->addCacheTags(['config:neo_settings.variation.' . $settings->id()]);
    }

    $rows = [];
    $template = NULL;
    foreach ($values['popular'] ?? [] as $row) {
      $term = trim((string) ($row['term'] ?? ''));
      if ($term === '') {
        continue;
      }
      $link = trim((string) ($row['url'] ?? ''));
      if ($link === '') {
        $template ??= $this->resultsUrl->template($values, $cacheability) ?? '';
        if ($template !== '') {
          $rows[] = ['label' => $term, 'url' => $this->resultsUrl->fill($template, $term)];
        }
        continue;
      }
      try {
        $url = parse_url($link, PHP_URL_SCHEME)
          ? Url::fromUri($link)
          : Url::fromUserInput(str_starts_with($link, '/') || str_starts_with($link, '?') || str_starts_with($link, '#') ? $link : '/' . $link);
        $generated = $url->toString(TRUE);
      }
      catch (\InvalidArgumentException) {
        continue;
      }
      $cacheability->addCacheableDependency($generated);
      $rows[] = ['label' => $term, 'url' => $generated->getGeneratedUrl()];
    }

    $list = new PopularSearchList($rows, trim((string) ($values['popular_label'] ?? '')));
    return $list->addCacheableDependency($cacheability);
  }

}
