<?php

declare(strict_types=1);

namespace Drupal\neo_search;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Builds a variation's all-results URL.
 *
 * Shared by the runner (the all-results link and the jump links) and the
 * popular searches service (a popular term without its own link).
 */
class SearchResultsUrl {

  /**
   * Constructs the builder.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Builds the all-results URL template, if configured.
   *
   * The template carries the `[query]` token, and `[group]` when a custom URL
   * names one. See ::fill().
   *
   * @param array $values
   *   The variation settings.
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface $cacheability
   *   Collects what the template depends on (the search view).
   *
   * @return string|null
   *   The template, or NULL when the variation has no all-results link.
   */
  public function template(array $values, RefinableCacheableDependencyInterface $cacheability): ?string {
    $type = $values['all_results_type'] ?? 'none';
    if ($type === 'url' && !empty($values['all_results_url'])) {
      return (string) $values['all_results_url'];
    }
    if ($type === 'view' && !empty($values['all_results_view']) && str_contains($values['all_results_view'], ':')) {
      [$viewId, $displayId] = explode(':', $values['all_results_view'], 2);
      if (!$this->entityTypeManager->hasDefinition('view')) {
        return NULL;
      }
      /** @var \Drupal\views\ViewEntityInterface|null $view */
      $view = $this->entityTypeManager->getStorage('view')->load($viewId);
      if (!$view) {
        return NULL;
      }
      $cacheability->addCacheableDependency($view);
      $display = $view->getDisplay($displayId);
      $default = $view->getDisplay('default');
      $path = $display['display_options']['path'] ?? NULL;
      if (!$path) {
        return NULL;
      }
      $filters = ($display['display_options']['filters'] ?? []) ?: ($default['display_options']['filters'] ?? []);
      $identifier = NULL;
      foreach ($filters as $filter) {
        if (($filter['plugin_id'] ?? '') === 'search_api_fulltext' && !empty($filter['exposed'])) {
          $identifier = $filter['expose']['identifier'] ?? NULL;
          break;
        }
      }
      if (!$identifier) {
        return NULL;
      }
      return '/' . ltrim($path, '/') . '?' . rawurlencode($identifier) . '=[query]';
    }
    return NULL;
  }

  /**
   * Fills a template for a query and, optionally, a group.
   *
   * Without a group, every query parameter that carries the `[group]` token is
   * dropped, so the all-results link does not send an empty filter value.
   *
   * @param string $template
   *   The template from ::template().
   * @param string $query
   *   The search text, as typed.
   * @param string|null $groupId
   *   The group id for a jump link, or NULL.
   */
  public function fill(string $template, string $query, ?string $groupId = NULL): string {
    if ($groupId === NULL && str_contains($template, '[group]')) {
      $fragment = '';
      if (($hash = strpos($template, '#')) !== FALSE) {
        $fragment = substr($template, $hash);
        $template = substr($template, 0, $hash);
      }
      $parts = explode('?', $template, 2);
      $params = isset($parts[1]) ? array_filter(
        explode('&', $parts[1]),
        fn (string $param): bool => $param !== '' && !str_contains($param, '[group]'),
      ) : [];
      $template = str_replace('[group]', '', $parts[0]) . ($params ? '?' . implode('&', $params) : '') . $fragment;
    }
    return str_replace(
      ['[query]', '[group]'],
      [rawurlencode($query), rawurlencode((string) $groupId)],
      $template,
    );
  }

}
