<?php

declare(strict_types=1);

namespace Drupal\neo_search;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyTrait;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;

/**
 * Card data for one search result: image, kicker, meta, crumb and badges.
 *
 * Built by \Drupal\neo_search\SearchItemDataResolver and filled per bundle by
 * NeoSearchItemDataEvent subscribers. Every text value is plain text, escaped
 * where it is printed. The image is stored as a file URI rather than markup, so
 * each consumer renders it at its own image style through
 * SearchItemDataResolver::prepareImage().
 *
 * Whatever a value depends on beyond the entity itself (a referenced media
 * item, a parent entity, a price) must be added to this object's cacheability:
 * consumers merge it into their own, which is how a cached panel learns to
 * invalidate when that dependency changes.
 */
final class SearchItemData implements RefinableCacheableDependencyInterface {

  use RefinableCacheableDependencyTrait;

  /**
   * The image: uri, alt, width and height; url once prepared.
   *
   * @var array{uri: string, alt: string, width: ?int, height: ?int, url?: string}|null
   */
  public ?array $image = NULL;

  /**
   * A short label above the title, e.g. the bundle or a category.
   */
  public ?string $kicker = NULL;

  /**
   * A short line under the title, e.g. "$85.95" or "Sat, Mar 14 · 6:00 PM".
   */
  public ?string $meta = NULL;

  /**
   * Breadcrumb segments, outermost first.
   *
   * @var string[]
   */
  public array $crumb = [];

  /**
   * Short status labels, e.g. "Past" or "Sold out".
   *
   * @var string[]
   */
  public array $badges = [];

  /**
   * The fallback tile letter shown when there is no image.
   */
  public string $initial = '';

  /**
   * Facts about the item for site code and templates to branch on.
   *
   * E.g. ['simple' => TRUE] for a product that can go straight into the
   * cart. Values are scalars; keys are machine names.
   *
   * @var array<string, bool|int|float|string>
   */
  public array $flags = [];

  /**
   * Render arrays for consumers that allow interactive actions.
   *
   * The quick-search panel never prints these: every row there is a link, and
   * a form inside a link is invalid markup. Keyed by a machine name.
   *
   * @var array<string, array>
   */
  public array $actions = [];

  /**
   * Sets the image from a file URI.
   *
   * @return $this
   */
  public function setImage(string $uri, string $alt = '', ?int $width = NULL, ?int $height = NULL): static {
    $this->image = [
      'uri' => $uri,
      'alt' => $alt,
      'width' => $width,
      'height' => $height,
    ];
    return $this;
  }

  /**
   * Sets the image from an image, file or media reference field.
   *
   * Takes the first item the account can view. A media reference is followed
   * to its source field, so a media image field and a plain image field are
   * set the same way. The referenced media and file are added as cacheable
   * dependencies, along with the access results that decided them.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity holding the field.
   * @param string $fieldName
   *   The field name.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   (optional) The account to check access for. Defaults to the current user.
   *
   * @return bool
   *   TRUE when an image was set.
   */
  public function setImageFromField(FieldableEntityInterface $entity, string $fieldName, ?AccountInterface $account = NULL): bool {
    if (!$entity->hasField($fieldName)) {
      return FALSE;
    }
    $items = $entity->get($fieldName);
    $access = $items->access('view', $account, TRUE);
    $this->addCacheableDependency($access);
    if (!$access->isAllowed()) {
      return FALSE;
    }
    foreach ($items as $item) {
      $target = $item->entity ?? NULL;
      if ($target instanceof MediaInterface) {
        $mediaAccess = $target->access('view', $account, TRUE);
        $this->addCacheableDependency($mediaAccess);
        $this->addCacheableDependency($target);
        if (!$mediaAccess->isAllowed()) {
          continue;
        }
        $sourceField = $target->getSource()->getConfiguration()['source_field'] ?? NULL;
        if ($sourceField && $this->setImageFromField($target, $sourceField, $account)) {
          return TRUE;
        }
        continue;
      }
      if ($target instanceof FileInterface) {
        $this->addCacheableDependency($target);
        $values = $item->getValue();
        $alt = (string) ($values['alt'] ?? '');
        $width = isset($values['width']) ? (int) $values['width'] : NULL;
        $height = isset($values['height']) ? (int) $values['height'] : NULL;
        $this->setImage($target->getFileUri(), $alt, $width, $height);
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Converts the data to component props.
   *
   * Actions are left out: they are render arrays, and only consumers that
   * allow them read $actions directly. The image is only included once
   * prepared, because an unstyled URI is of no use to a template.
   *
   * @return array
   *   image (url, alt, width, height, or NULL), kicker, meta, crumb, badges,
   *   initial, flags.
   */
  public function toProps(): array {
    $image = NULL;
    if (isset($this->image['url'])) {
      $image = [
        'url' => $this->image['url'],
        'alt' => $this->image['alt'],
        'width' => $this->image['width'],
        'height' => $this->image['height'],
      ];
    }
    return [
      'image' => $image,
      'kicker' => $this->kicker,
      'meta' => $this->meta,
      'crumb' => array_values($this->crumb),
      'badges' => array_values($this->badges),
      'initial' => $this->initial,
      'flags' => $this->flags,
    ];
  }

}
