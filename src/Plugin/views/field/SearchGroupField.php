<?php

declare(strict_types=1);

namespace Drupal\neo_search\Plugin\views\field;

use Drupal\Core\Form\FormStateInterface;
use Drupal\neo_search\SearchGroupMap;
use Drupal\neo_search\SearchOverview;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Prints the search group of a Search API result row.
 *
 * The id by default, which is what a search_list binding maps into each
 * item's `group` so the grouped overview can bucket the items. The group is
 * resolved through the index's search group processor, so the index field
 * need not be retrieved from the backend.
 */
#[ViewsField('neo_search_group')]
class SearchGroupField extends FieldPluginBase {

  /**
   * The search group map.
   */
  protected SearchGroupMap $groupMap;

  /**
   * The overview service.
   */
  protected SearchOverview $overview;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->groupMap = $container->get('neo_search.group_map');
    $instance->overview = $container->get('neo_search.overview');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function defineOptions() {
    $options = parent::defineOptions();
    $options['display'] = ['default' => 'id'];
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function buildOptionsForm(&$form, FormStateInterface $form_state) {
    $form['display'] = [
      '#type' => 'radios',
      '#title' => $this->t('Display'),
      '#options' => [
        'id' => $this->t('Group id'),
        'label' => $this->t('Group label'),
      ],
      '#default_value' => $this->options['display'],
    ];
    parent::buildOptionsForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function query() {
    // Resolved per row in PHP; nothing to add to the query.
  }

  /**
   * {@inheritdoc}
   */
  public function getValue(ResultRow $values, $field = NULL) {
    $index = $this->overview->getIndex($this->view);
    return $index ? $this->overview->resolveRowGroup($index, $values) : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function render(ResultRow $values) {
    $group = $this->getValue($values);
    if ($group === NULL) {
      return '';
    }
    if ($this->options['display'] === 'label') {
      $groups = $this->groupMap->getGroups($this->overview->getIndex($this->view));
      $group = (string) ($groups[$group]['label'] ?? $group);
    }
    return ['#plain_text' => $group];
  }

}
