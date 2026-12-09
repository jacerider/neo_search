<?php

declare(strict_types=1);

namespace Drupal\neo_search;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\neo_search\Event\NeoSearchItemDataEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Turns a result entity into card data.
 *
 * The one place both consumers get their image, kicker, meta, crumb and
 * badges from: the quick-search panel (context "quick") and the
 * neo_search_item_data Views field (context "list"). Defaults are filled here;
 * sites fill the rest per bundle through NeoSearchItemDataEvent.
 */
class SearchItemDataResolver implements ResetInterface {

  /**
   * The quick-search panel context.
   */
  const CONTEXT_QUICK = 'quick';

  /**
   * The results list context.
   */
  const CONTEXT_LIST = 'list';

  /**
   * Resolved data, keyed per entity, language, context and account.
   *
   * @var \Drupal\neo_search\SearchItemData[]
   */
  protected array $memo = [];

  /**
   * Constructs the resolver.
   */
  public function __construct(
    protected EventDispatcherInterface $eventDispatcher,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityTypeBundleInfoInterface $bundleInfo,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected AccountProxyInterface $currentUser,
  ) {}

  /**
   * Resolves the card data for an entity.
   *
   * Memoized per request, so the panel and a results view on the same page
   * resolve each entity once per context. Each call returns its own copy, so
   * a caller can prepare the image at its own style without affecting others.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The result entity.
   * @param string $context
   *   The consumer: self::CONTEXT_QUICK or self::CONTEXT_LIST.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   (optional) The account to resolve for. Defaults to the current user.
   *
   * @return \Drupal\neo_search\SearchItemData
   *   The data, carrying its own cacheability.
   */
  public function resolve(EntityInterface $entity, string $context = self::CONTEXT_LIST, ?AccountInterface $account = NULL): SearchItemData {
    $account ??= $this->currentUser->getAccount();
    $key = implode(':', [
      $entity->getEntityTypeId(),
      $entity->id() ?? spl_object_id($entity),
      $entity->language()->getId(),
      $context,
      $account->id(),
    ]);
    if (!isset($this->memo[$key])) {
      $this->memo[$key] = $this->build($entity, $context, $account);
    }
    return clone $this->memo[$key];
  }

  /**
   * Builds the data: defaults, then the event.
   */
  protected function build(EntityInterface $entity, string $context, AccountInterface $account): SearchItemData {
    $data = new SearchItemData();
    $data->addCacheableDependency($entity);

    $label = trim((string) $entity->label());
    $data->initial = $label === '' ? '' : mb_strtoupper(mb_substr($label, 0, 1));
    $data->kicker = $this->getBundleLabel($entity);
    // Bundle labels come from bundle config (or a hook), and this tag is
    // invalidated whenever bundle info is rebuilt.
    $data->addCacheTags(['entity_bundles']);

    $event = new NeoSearchItemDataEvent($entity, $context, $data, $account);
    $this->eventDispatcher->dispatch($event, NeoSearchItemDataEvent::EVENT_NAME);
    return $data;
  }

  /**
   * Gets the human bundle label, or the entity type label without bundles.
   */
  protected function getBundleLabel(EntityInterface $entity): ?string {
    $info = $this->bundleInfo->getBundleInfo($entity->getEntityTypeId());
    if (isset($info[$entity->bundle()]['label'])) {
      return (string) $info[$entity->bundle()]['label'];
    }
    return (string) $entity->getEntityType()->getLabel();
  }

  /**
   * Builds the image URL and dimensions at an image style.
   *
   * Sets $data->image['url'], and replaces the width and height with the
   * derivative's when the style can compute them. Without a style, or when the
   * image module or the style is missing, the original file is used. The URL
   * is root-relative, so a cached panel never carries one host's address to
   * another.
   *
   * @param \Drupal\neo_search\SearchItemData $data
   *   The data. Left untouched when it has no image.
   * @param string $imageStyle
   *   The image style id, or '' for the original file.
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface $cacheability
   *   Receives the image style as a dependency.
   */
  public function prepareImage(SearchItemData $data, string $imageStyle, RefinableCacheableDependencyInterface $cacheability): void {
    if (!$data->image) {
      return;
    }
    $uri = $data->image['uri'];
    $style = NULL;
    if ($imageStyle !== '' && $this->entityTypeManager->hasDefinition('image_style')) {
      /** @var \Drupal\image\ImageStyleInterface|null $style */
      $style = $this->entityTypeManager->getStorage('image_style')->load($imageStyle);
    }
    if ($style) {
      $cacheability->addCacheableDependency($style);
      $url = $style->buildUrl($uri);
      $dimensions = [
        'width' => $data->image['width'],
        'height' => $data->image['height'],
      ];
      $style->transformDimensions($dimensions, $uri);
      $data->image['width'] = $dimensions['width'] === NULL ? NULL : (int) $dimensions['width'];
      $data->image['height'] = $dimensions['height'] === NULL ? NULL : (int) $dimensions['height'];
    }
    else {
      $url = $this->fileUrlGenerator->generateString($uri);
    }
    $data->image['url'] = $this->fileUrlGenerator->transformRelative($url);
  }

  /**
   * Resolves, prepares and converts to props in one step.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The result entity.
   * @param string $context
   *   The consumer: self::CONTEXT_QUICK or self::CONTEXT_LIST.
   * @param string $imageStyle
   *   The image style id, or '' for the original file.
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface $cacheability
   *   Receives the data's cacheability and the image style's.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   (optional) The account to resolve for. Defaults to the current user.
   *
   * @return array
   *   The props, see SearchItemData::toProps().
   */
  public function buildProps(EntityInterface $entity, string $context, string $imageStyle, RefinableCacheableDependencyInterface $cacheability, ?AccountInterface $account = NULL): array {
    $data = $this->resolve($entity, $context, $account);
    $this->prepareImage($data, $imageStyle, $cacheability);
    $cacheability->addCacheableDependency($data);
    return $data->toProps();
  }

  /**
   * {@inheritdoc}
   */
  public function reset(): void {
    $this->memo = [];
  }

}
