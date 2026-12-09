<?php

declare(strict_types=1);

namespace Drupal\neo_search\Plugin\search_api\processor;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Attribute\SearchApiProcessor;
use Drupal\search_api\Datasource\DatasourceInterface;
use Drupal\search_api\Item\ItemInterface;
use Drupal\search_api\Plugin\PluginFormTrait;
use Drupal\search_api\Processor\ProcessorPluginBase;
use Drupal\search_api\Processor\ProcessorProperty;

/**
 * Sorts every indexed item into one configured search group.
 *
 * A search group is a site-level section ("Market", "Pages", ...) that can
 * span datasources and bundles. The mapping lives here, once, so the quick
 * search panel (group_by: search_group) and a views exposed filter on the
 * added field agree on which section an item belongs to.
 *
 * Map keys are "{datasource}:{bundle}" (entity:node:page), "{datasource}:*"
 * or a bare datasource id; an exact bundle key wins over a wildcard.
 */
#[SearchApiProcessor(
  id: 'neo_search_group',
  label: new TranslatableMarkup('Search group'),
  description: new TranslatableMarkup('Sorts each item into a named group (a site section) mapped from its datasource and bundle. Used by Neo Search grouping and filters.'),
  stages: [
    'add_properties' => 0,
    'pre_index_save' => 0,
  ],
)]
class SearchGroup extends ProcessorPluginBase implements PluginFormInterface {

  use PluginFormTrait;

  /**
   * The property path of the added field.
   */
  public const PROPERTY = 'neo_search_group';

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return [
      'groups' => [],
      'fallback' => '',
    ];
  }

  /**
   * Gets the configured groups, in weight order.
   *
   * @return array<string, array{id: string, label: string, weight: int, keys: string[]}>
   *   The groups, keyed by id.
   */
  public function getGroups(): array {
    $groups = [];
    foreach ($this->configuration['groups'] ?? [] as $group) {
      if (empty($group['id'])) {
        continue;
      }
      $groups[$group['id']] = [
        'id' => (string) $group['id'],
        'label' => (string) ($group['label'] ?? $group['id']),
        'weight' => (int) ($group['weight'] ?? 0),
        'keys' => array_values(array_map('strval', $group['keys'] ?? [])),
      ];
    }
    uasort($groups, fn (array $a, array $b) => $a['weight'] <=> $b['weight']);
    return $groups;
  }

  /**
   * Gets the group labels keyed by id, in weight order.
   *
   * @return array<string, string>
   *   The options.
   */
  public function getOptions(): array {
    return array_map(fn (array $group) => $group['label'], $this->getGroups());
  }

  /**
   * Resolves the group of an item from its datasource and bundle.
   *
   * @param string $datasourceId
   *   The datasource id, e.g. "entity:node".
   * @param string|null $bundle
   *   The item's bundle, if the datasource has bundles.
   *
   * @return string|null
   *   The group id, the fallback group, or NULL when nothing claims it.
   */
  public function resolveGroup(string $datasourceId, ?string $bundle): ?string {
    $groups = $this->getGroups();
    if ($bundle !== NULL && $bundle !== '') {
      $exact = $datasourceId . ':' . $bundle;
      foreach ($groups as $id => $group) {
        if (in_array($exact, $group['keys'], TRUE)) {
          return $id;
        }
      }
    }
    $wildcards = [$datasourceId . ':*', $datasourceId];
    foreach ($groups as $id => $group) {
      if (array_intersect($wildcards, $group['keys'])) {
        return $id;
      }
    }
    $fallback = (string) ($this->configuration['fallback'] ?? '');
    return $fallback !== '' && isset($groups[$fallback]) ? $fallback : NULL;
  }

  /**
   * {@inheritdoc}
   *
   * The allowed values make Search API's views integration pick its options
   * filter for the field, listing the group labels as choices.
   */
  public function getPropertyDefinitions(?DatasourceInterface $datasource = NULL): array {
    $properties = [];
    if (!$datasource) {
      $property = new ProcessorProperty([
        'label' => $this->t('Search group'),
        'description' => $this->t('The search group (site section) the item belongs to.'),
        'type' => 'string',
        'processor_id' => $this->getPluginId(),
      ]);
      $property->setSetting('allowed_values', $this->getOptions());
      $properties[self::PROPERTY] = $property;
    }
    return $properties;
  }

  /**
   * {@inheritdoc}
   */
  public function addFieldValues(ItemInterface $item) {
    try {
      $datasource = $item->getDatasource();
      $bundle = $datasource->getItemBundle($item->getOriginalObject());
    }
    catch (\Exception) {
      return;
    }
    $group = $this->resolveGroup($item->getDatasourceId(), $bundle);
    if ($group === NULL) {
      return;
    }
    $fields = $this->getFieldsHelper()
      ->filterForPropertyPath($item->getFields(FALSE), NULL, self::PROPERTY);
    foreach ($fields as $field) {
      $field->addValue($group);
    }
  }

  /**
   * {@inheritdoc}
   *
   * Enabling the processor is enough: the field it feeds is added for you.
   */
  public function preIndexSave() {
    $this->ensureField(NULL, self::PROPERTY, 'string');
  }

  /**
   * {@inheritdoc}
   *
   * The group is resolved at index time, so any change to the map (or turning
   * the processor on or off) leaves stored values stale.
   */
  public function requiresReindexing(?array $old_settings = NULL, ?array $new_settings = NULL) {
    if ($old_settings === NULL || $new_settings === NULL) {
      return TRUE;
    }
    $strip = fn (array $settings) => array_intersect_key($settings, $this->defaultConfiguration());
    return $strip($old_settings) != $strip($new_settings);
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $lines = [];
    foreach ($this->getGroups() as $group) {
      $lines[] = $group['id'] . '|' . $group['label'] . '|' . implode(', ', $group['keys']);
    }
    $form['groups'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Groups'),
      '#rows' => max(5, count($lines) + 1),
      '#default_value' => implode("\n", $lines),
      '#description' => $this->t('One group per line, in display order: <code>id|Label|key, key</code>. A key is <code>datasource:bundle</code>, <code>datasource:*</code> or a bare datasource id; an exact bundle key wins over a wildcard. Available keys: @keys', [
        '@keys' => implode(', ', $this->getAvailableKeys()) ?: $this->t('none (add a datasource first)'),
      ]),
    ];
    $form['fallback'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Fallback group'),
      '#default_value' => $this->configuration['fallback'],
      '#description' => $this->t('The id of the group that items no key matches go to. Leave empty to leave them without a group.'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state) {
    $groups = [];
    $lines = preg_split('/\R/', (string) $form_state->getValue('groups')) ?: [];
    foreach ($lines as $number => $line) {
      $line = trim($line);
      if ($line === '') {
        continue;
      }
      $parts = array_map('trim', explode('|', $line));
      if (count($parts) !== 3) {
        $form_state->setError($form['groups'], $this->t('Line @n must read id|Label|keys.', ['@n' => $number + 1]));
        continue;
      }
      [$id, $label, $keys] = $parts;
      if (!preg_match('/^[a-z0-9_]+$/', $id)) {
        $form_state->setError($form['groups'], $this->t('Group id "@id" may only contain lowercase letters, numbers and underscores.', ['@id' => $id]));
        continue;
      }
      if (isset($groups[$id])) {
        $form_state->setError($form['groups'], $this->t('Group id "@id" is used twice.', ['@id' => $id]));
        continue;
      }
      $keys = array_values(array_filter(array_map('trim', explode(',', $keys))));
      if (!$keys) {
        $form_state->setError($form['groups'], $this->t('Group "@id" maps no keys.', ['@id' => $id]));
        continue;
      }
      $groups[$id] = [
        'id' => $id,
        'label' => $label === '' ? $id : $label,
        'weight' => count($groups),
        'keys' => $keys,
      ];
    }
    $fallback = trim((string) $form_state->getValue('fallback'));
    if ($fallback !== '' && !isset($groups[$fallback])) {
      $form_state->setError($form['fallback'], $this->t('The fallback group must be one of the groups above.'));
    }
    $form_state->setValue('groups', array_values($groups));
    $form_state->setValue('fallback', $fallback);
  }

  /**
   * Lists the map keys the index's datasources offer.
   *
   * @return string[]
   *   The keys.
   */
  protected function getAvailableKeys(): array {
    $keys = [];
    foreach ($this->index->getDatasources() as $datasourceId => $datasource) {
      $bundles = $datasource->getBundles();
      if (!$bundles) {
        $keys[] = $datasourceId;
        continue;
      }
      $keys[] = $datasourceId . ':*';
      foreach (array_keys($bundles) as $bundle) {
        $keys[] = $datasourceId . ':' . $bundle;
      }
    }
    return $keys;
  }

}
