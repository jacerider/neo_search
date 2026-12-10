<?php

declare(strict_types=1);

namespace Drupal\neo_search\Plugin\views\field;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\Plugin\DataType\EntityAdapter;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\neo_search\SearchItemData;
use Drupal\neo_search\SearchItemDataResolver;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Exposes one key of a search result's card data as a column.
 *
 * Offered on every Search API index. The data comes from the same resolver the
 * quick-search panel uses (context "list"), so a results view and the panel
 * never need two mappings. Each instance renders one key, which is what lets
 * a neo_component view binding map it into a prop as a `_view:` column: add
 * one instance per key you need.
 *
 * Code that wants every key at once reads ::getItemData() or ::getValue(),
 * which return the whole data object and its props for a row.
 */
#[ViewsField('neo_search_item_data')]
class SearchItemDataField extends FieldPluginBase {

  /**
   * Resolved data per result row.
   *
   * @var array<int|string, \Drupal\neo_search\SearchItemData|null>
   */
  protected array $rowData = [];

  /**
   * The item data resolver.
   */
  protected SearchItemDataResolver $resolver;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->resolver = $container->get('neo_search.item_data');
    return $instance;
  }

  /**
   * The keys an instance can render.
   */
  public static function keyOptions(): array {
    return [
      'kicker' => new TranslatableMarkup('Kicker'),
      'meta' => new TranslatableMarkup('Meta'),
      'crumb' => new TranslatableMarkup('Crumb'),
      'badges' => new TranslatableMarkup('Badges'),
      'initial' => new TranslatableMarkup('Initial'),
      'image' => new TranslatableMarkup('Image'),
      'image_url' => new TranslatableMarkup('Image URL'),
      'image_alt' => new TranslatableMarkup('Image alt text'),
      'actions' => new TranslatableMarkup('Actions'),
      'flags' => new TranslatableMarkup('Flags (names of the true ones)'),
      'entity_id' => new TranslatableMarkup('Entity ID'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function defineOptions() {
    $options = parent::defineOptions();
    $options['key'] = ['default' => 'kicker'];
    $options['image_style'] = ['default' => ''];
    $options['separator'] = ['default' => ' › '];
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function buildOptionsForm(&$form, FormStateInterface $form_state) {
    $form['key'] = [
      '#type' => 'select',
      '#title' => $this->t('Key'),
      '#description' => $this->t('The part of the card data this column shows. Add one instance per key you need.'),
      '#options' => static::keyOptions(),
      '#default_value' => $this->options['key'],
    ];
    $styles = [];
    $entityTypeManager = \Drupal::entityTypeManager();
    if ($entityTypeManager->hasDefinition('image_style')) {
      foreach ($entityTypeManager->getStorage('image_style')->loadMultiple() as $id => $style) {
        $styles[$id] = $style->label();
      }
      asort($styles);
    }
    $form['image_style'] = [
      '#type' => 'select',
      '#title' => $this->t('Image style'),
      '#options' => $styles,
      '#empty_option' => $this->t('- Original image -'),
      '#empty_value' => '',
      '#default_value' => $this->options['image_style'],
      '#access' => (bool) $styles,
      '#states' => [
        'visible' => [
          ':input[name="options[key]"]' => [
            ['value' => 'image'],
            ['value' => 'image_url'],
          ],
        ],
      ],
    ];
    $form['separator'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Separator'),
      '#description' => $this->t('Joins the crumb segments or the badges.'),
      '#default_value' => $this->options['separator'],
      '#states' => [
        'visible' => [
          ':input[name="options[key]"]' => [
            ['value' => 'crumb'],
            ['value' => 'badges'],
          ],
        ],
      ],
    ];
    parent::buildOptionsForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function adminSummary() {
    $options = static::keyOptions();
    return $options[$this->options['key']] ?? $this->options['key'];
  }

  /**
   * {@inheritdoc}
   *
   * Nothing to add to the query: the data is resolved from the row's entity,
   * which Search API loads on demand.
   */
  public function query() {}

  /**
   * Gets the row's result entity.
   */
  protected function getRowEntity(ResultRow $row): ?EntityInterface {
    if (($row->_entity ?? NULL) instanceof EntityInterface) {
      return $row->_entity;
    }
    $object = $row->_object ?? NULL;
    if (!$object && isset($row->_item)) {
      $object = $row->_item->getOriginalObject();
    }
    return $object instanceof EntityAdapter ? $object->getEntity() : NULL;
  }

  /**
   * Gets the row's card data, with the image prepared at this field's style.
   *
   * @return \Drupal\neo_search\SearchItemData|null
   *   The data, or NULL when the row is not an entity.
   */
  public function getItemData(ResultRow $row): ?SearchItemData {
    $key = $row->index ?? spl_object_id($row);
    if (!array_key_exists($key, $this->rowData)) {
      $entity = $this->getRowEntity($row);
      $data = NULL;
      if ($entity) {
        $data = $this->resolver->resolve($entity, SearchItemDataResolver::CONTEXT_LIST);
        $this->resolver->prepareImage($data, (string) $this->options['image_style'], $data);
      }
      $this->rowData[$key] = $data;
    }
    return $this->rowData[$key];
  }

  /**
   * {@inheritdoc}
   *
   * @return array|null
   *   Every key of the row's card data, see SearchItemData::toProps().
   */
  public function getValue(ResultRow $values, $field = NULL) {
    return $this->getItemData($values)?->toProps();
  }

  /**
   * {@inheritdoc}
   */
  public function render(ResultRow $values) {
    $data = $this->getItemData($values);
    if (!$data) {
      return '';
    }
    $props = $data->toProps();
    $key = $this->options['key'];
    $cache = CacheableMetadata::createFromObject($data);

    if ($key === 'actions') {
      $build = $data->actions;
    }
    elseif ($key === 'image') {
      $build = !$props['image'] ? [] : [
        '#theme' => 'image',
        '#uri' => $props['image']['url'],
        '#alt' => $props['image']['alt'],
        '#width' => $props['image']['width'],
        '#height' => $props['image']['height'],
        '#attributes' => ['loading' => 'lazy'],
      ];
    }
    else {
      $text = match ($key) {
        'crumb', 'badges' => implode((string) $this->options['separator'], $props[$key]),
        'image_url' => $props['image']['url'] ?? '',
        'image_alt' => $props['image']['alt'] ?? '',
        'flags' => implode(' ', array_keys(array_filter($props['flags']))),
        'entity_id' => (string) $this->getRowEntity($values)?->id(),
        default => (string) ($props[$key] ?? ''),
      };
      $build = $text === '' ? [] : ['#plain_text' => $text];
    }
    // Applied even to an empty value, so a row that gains a value later (a
    // newly referenced image, say) still invalidates.
    $cache->applyTo($build);
    return $build;
  }

}
