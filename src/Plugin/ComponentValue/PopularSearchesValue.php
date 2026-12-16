<?php

declare(strict_types=1);

namespace Drupal\neo_search\Plugin\ComponentValue;

use Drupal\Core\DependencyInjection\DependencySerializationTrait;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\neo_alchemist\Attribute\ComponentValue;
use Drupal\neo_alchemist\Shape\ComponentShapePluginInterface;
use Drupal\neo_alchemist\Value\ComponentValuePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Fills an array prop with a search variation's popular searches.
 *
 * The same rows the quick-search panel shows for an empty query, so a results
 * page can offer them when nothing matched. Each row is
 * `{label, url}`: plain text and a resolved URL, as the panel's `popular` prop
 * receives them. The variation's settings are a cache dependency.
 *
 * @see \Drupal\neo_search\PopularSearches
 */
#[ComponentValue(
  id: 'neo_search_popular',
  label: new TranslatableMarkup('Search | Popular searches'),
  description: new TranslatableMarkup('Provide a search variation&#039;s popular searches as label/url rows.'),
  group: 'providers',
  prop_types: [
    ComponentShapePluginInterface::ARRAY,
  ],
)]
final class PopularSearchesValue extends ComponentValuePluginBase implements ContainerFactoryPluginInterface {

  use DependencySerializationTrait;

  /**
   * Constructs the provider.
   *
   * The services are looked up when used, not injected. Every applicable
   * value plugin is instantiated with its shape, configured or not, so an
   * injected settings repository would be built (and memoize the search
   * settings) on every array prop of every component that initializes.
   */
  public function __construct(
    $plugin_id,
    $plugin_definition,
    ComponentShapePluginInterface $shape,
    array $configuration,
    protected ContainerInterface $container,
  ) {
    parent::__construct($plugin_id, $plugin_definition, $shape, $configuration);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $plugin_id,
      $plugin_definition,
      $configuration['shape'],
      $configuration['settings'],
      $container,
    );
  }

  /**
   * {@inheritdoc}
   *
   * The rows come from the variation, never from an editor.
   */
  public function isEditable(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return [
      'variation' => '',
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function configurationForm(array $form, FormStateInterface $form_state, array &$complete_form): array {
    $options = [];
    foreach ($this->container->get('neo_search.settings')->getVariationEntities() as $variation) {
      $options[$variation->id()] = $variation->label();
    }
    $form['variation'] = [
      '#type' => 'select',
      '#title' => $this->t('Search variation'),
      '#description' => $this->t('The variation whose popular searches to provide. Each row is <code>label</code> (plain text) and <code>url</code>.'),
      '#options' => $options,
      '#empty_option' => $this->t('- Select -'),
      '#default_value' => $this->configuration['variation'],
      '#required' => TRUE,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * An empty list is a real answer (the variation has none), so the schema
   * example survives only in the editor preview.
   */
  public function modifyValue(mixed $value): mixed {
    $variation = (string) ($this->configuration['variation'] ?? '');
    if ($variation === '') {
      return $this->shape->getComponent()->isPreview() ? $value : [];
    }
    $list = $this->container->get('neo_search.popular')->get($variation);
    $this->shape->addCacheableDependency($list);
    if (!$list->rows && $this->shape->getComponent()->isPreview()) {
      return $value;
    }
    return $list->rows;
  }

}
