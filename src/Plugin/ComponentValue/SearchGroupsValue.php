<?php

declare(strict_types=1);

namespace Drupal\neo_search\Plugin\ComponentValue;

use Drupal\Component\Utility\Html;
use Drupal\Core\DependencyInjection\DependencySerializationTrait;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\neo_alchemist\Attribute\ComponentValue;
use Drupal\neo_alchemist\Plugin\ComponentValue\ViewsContextValueBase;
use Drupal\neo_alchemist\Shape\ComponentShapePluginInterface;
use Drupal\neo_search\SearchOverview;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Turns a bound search view into grouped overview sections.
 *
 * Two jobs, at two stages. At shape init it claims the bound view for an
 * overview, which only takes effect when the view has overview settings and
 * no group filter is applied (see SearchOverview). That is why the `groups`
 * prop has to be declared before the views-bound prop: the views provider
 * executes its view while its own shape initializes.
 *
 * The groups themselves, with the mapped items placed in them, are assembled
 * in neo_search_neo_component_build_alter(), once every prop has resolved:
 * the items are another prop's value, which a provider cannot read.
 *
 * @see \Drupal\neo_search\SearchOverview
 * @see neo_search_neo_component_build_alter()
 */
#[ComponentValue(
  id: 'neo_search_groups',
  label: new TranslatableMarkup('Search | Grouped overview'),
  description: new TranslatableMarkup('Group a bound search view into sections when no group filter is applied.'),
  group: 'late',
  prop_types: [
    ComponentShapePluginInterface::ARRAY,
  ],
  provider: 'views',
)]
final class SearchGroupsValue extends ViewsContextValueBase implements ContainerFactoryPluginInterface {

  use DependencySerializationTrait;

  /**
   * Constructs the provider.
   */
  public function __construct(
    $plugin_id,
    $plugin_definition,
    ComponentShapePluginInterface $shape,
    array $configuration,
    protected SearchOverview $overview,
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
      $container->get('neo_search.overview'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return [
      'context' => '',
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function configurationForm(array $form, FormStateInterface $form_state, array &$complete_form): array {
    $form = parent::configurationForm($form, $form_state, $complete_form);
    $form['#id'] = Html::getId(implode('-', $form['#parents']) . '-' . $this->getPluginId());
    $form['info'] = [
      '#markup' => '<p>' . $this->t('Sections the bound search view by search group when no group filter is applied. The overview settings (group filter, cap, items per group) live on the view, as <code>third_party_settings.neo_search.overview</code>. This prop must be declared before the views-bound prop in the component schema.') . '</p>',
      '#weight' => -10,
    ];
    return $this->buildContextFormElement($form);
  }

  /**
   * {@inheritdoc}
   */
  public function onShapeInit() {
    $context = (string) ($this->configuration['context'] ?? '');
    $viewId = $context ? $this->findViewId($this->shape->getComponent()->getPropShapeSettings($context)) : NULL;
    if ($viewId) {
      $this->overview->claim($viewId);
    }
  }

  /**
   * {@inheritdoc}
   *
   * The build alter fills the prop; this keeps the schema example for the
   * editor preview and leaves the prop out otherwise.
   */
  public function modifyValue(mixed $value): mixed {
    return $this->shape->getComponent()->isPreview() ? $value : [];
  }

  /**
   * Finds the view a prop's `views` provider binds.
   */
  protected function findViewId(array $settings): ?string {
    foreach ($settings['plugins'] ?? [] as $plugins) {
      foreach ((array) $plugins as $plugin) {
        if (is_array($plugin) && ($plugin['id'] ?? NULL) === 'views' && !empty($plugin['settings']['view_id'])) {
          return (string) $plugin['settings']['view_id'];
        }
      }
    }
    return NULL;
  }

}
