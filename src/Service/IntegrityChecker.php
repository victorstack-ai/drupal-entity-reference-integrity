<?php

namespace Drupal\entity_reference_integrity\Service;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException;
use Drupal\Component\Plugin\Exception\PluginNotFoundException;

/**
 * Scans entity reference fields for missing target entities.
 *
 * Provides both read-only scanning and an auto-fix mode that nullifies
 * broken reference values on the source entities. All operations process
 * entities in configurable batches to support large sites.
 */
class IntegrityChecker {

  /**
   * Default number of entities loaded per batch.
   */
  const BATCH_SIZE = 50;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The entity field manager.
   *
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * The logger channel.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected LoggerChannelInterface $logger;

  /**
   * Constructs a new IntegrityChecker.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entityFieldManager
   *   The entity field manager.
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The logger channel.
   */
  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    EntityFieldManagerInterface $entityFieldManager,
    LoggerChannelInterface $logger
  ) {
    $this->entityTypeManager = $entityTypeManager;
    $this->entityFieldManager = $entityFieldManager;
    $this->logger = $logger;
  }

  /**
   * Returns the field map for all entity reference field types.
   *
   * @return array<string, array<string, array<string, mixed>>>
   *   Keyed by field type, then entity type, then field name.
   */
  protected function getFieldMaps(): array {
    return [
      'entity_reference' => $this->entityFieldManager->getFieldMapByFieldType('entity_reference'),
      'entity_reference_revisions' => $this->entityFieldManager->getFieldMapByFieldType('entity_reference_revisions'),
    ];
  }

  /**
   * Scans for broken entity references.
   *
   * Entities are loaded in chunks of $batchSize to control memory usage
   * on large sites.
   *
   * @param int $batchSize
   *   Number of entities to load per batch. Defaults to self::BATCH_SIZE.
   *
   * @return array<int, array<string, string|int>>
   *   A list of broken references with source and target metadata.
   */
  public function scan(int $batchSize = self::BATCH_SIZE): array {
    $issues = [];

    foreach ($this->getFieldMaps() as $field_type => $field_map) {
      foreach ($field_map as $entity_type_id => $fields) {
        try {
          $source_storage = $this->entityTypeManager->getStorage($entity_type_id);
          $storage_definitions = $this->entityFieldManager->getFieldStorageDefinitions($entity_type_id);
        }
        catch (PluginNotFoundException | InvalidPluginDefinitionException $exception) {
          $this->logger->warning('Skipping entity type %type due to storage error: %message', [
            '%type' => $entity_type_id,
            '%message' => $exception->getMessage(),
          ]);
          continue;
        }

        foreach (array_keys($fields) as $field_name) {
          if (!isset($storage_definitions[$field_name])) {
            continue;
          }

          $field_storage = $storage_definitions[$field_name];
          if ($field_storage->isComputed() || !$field_storage->isQueryable()) {
            continue;
          }

          $target_type = $field_storage->getSetting('target_type');
          if (empty($target_type)) {
            continue;
          }

          try {
            $target_storage = $this->entityTypeManager->getStorage($target_type);
          }
          catch (PluginNotFoundException | InvalidPluginDefinitionException $exception) {
            $this->logger->warning('Skipping target type %type due to storage error: %message', [
              '%type' => $target_type,
              '%message' => $exception->getMessage(),
            ]);
            continue;
          }

          $query = $source_storage->getQuery()->accessCheck(FALSE);
          $query->condition($field_name . '.target_id', NULL, 'IS NOT NULL');
          $entity_ids = array_values($query->execute());

          if (empty($entity_ids)) {
            continue;
          }

          foreach (array_chunk($entity_ids, $batchSize) as $entity_id_chunk) {
            $entities = $source_storage->loadMultiple($entity_id_chunk);
            if (!$entities) {
              continue;
            }

            $target_ids = [];
            foreach ($entities as $entity) {
              if (!$entity->hasField($field_name)) {
                continue;
              }
              foreach ($entity->get($field_name) as $item) {
                $target_id = $item->target_id ?? NULL;
                if ($target_id !== NULL && $target_id !== '') {
                  $target_ids[(string) $target_id] = $target_id;
                }
              }
            }

            if (empty($target_ids)) {
              continue;
            }

            $existing_targets = $target_storage->loadMultiple(array_values($target_ids));
            $existing_lookup = array_fill_keys(array_keys($existing_targets), TRUE);

            foreach ($entities as $entity) {
              if (!$entity->hasField($field_name)) {
                continue;
              }
              $source_id = $entity->id();
              foreach ($entity->get($field_name) as $item) {
                $target_id = $item->target_id ?? NULL;
                if ($target_id === NULL || $target_id === '') {
                  continue;
                }
                if (!isset($existing_lookup[(string) $target_id])) {
                  $issues[] = [
                    'source_entity_type' => $entity_type_id,
                    'source_id' => $source_id,
                    'field_name' => $field_name,
                    'field_type' => $field_type,
                    'target_type' => $target_type,
                    'target_id' => $target_id,
                  ];
                }
              }
            }
          }
        }
      }
    }

    return $issues;
  }

  /**
   * Fixes broken entity references by nullifying invalid target IDs.
   *
   * For each broken reference found, the invalid field item is removed from
   * the entity's field item list and the entity is re-saved. Entities are
   * processed in batches of $batchSize.
   *
   * @param int $batchSize
   *   Number of entities to load per batch. Defaults to self::BATCH_SIZE.
   *
   * @return array<int, array<string, string|int>>
   *   The list of references that were fixed. Each entry carries the same
   *   keys as scan() plus a 'status' key set to 'fixed' or 'error'.
   */
  public function fix(int $batchSize = self::BATCH_SIZE): array {
    $results = [];

    foreach ($this->getFieldMaps() as $field_type => $field_map) {
      foreach ($field_map as $entity_type_id => $fields) {
        try {
          $source_storage = $this->entityTypeManager->getStorage($entity_type_id);
          $storage_definitions = $this->entityFieldManager->getFieldStorageDefinitions($entity_type_id);
        }
        catch (PluginNotFoundException | InvalidPluginDefinitionException $exception) {
          $this->logger->warning('Skipping entity type %type due to storage error: %message', [
            '%type' => $entity_type_id,
            '%message' => $exception->getMessage(),
          ]);
          continue;
        }

        foreach (array_keys($fields) as $field_name) {
          if (!isset($storage_definitions[$field_name])) {
            continue;
          }

          $field_storage = $storage_definitions[$field_name];
          if ($field_storage->isComputed() || !$field_storage->isQueryable()) {
            continue;
          }

          $target_type = $field_storage->getSetting('target_type');
          if (empty($target_type)) {
            continue;
          }

          try {
            $target_storage = $this->entityTypeManager->getStorage($target_type);
          }
          catch (PluginNotFoundException | InvalidPluginDefinitionException $exception) {
            $this->logger->warning('Skipping target type %type due to storage error: %message', [
              '%type' => $target_type,
              '%message' => $exception->getMessage(),
            ]);
            continue;
          }

          $query = $source_storage->getQuery()->accessCheck(FALSE);
          $query->condition($field_name . '.target_id', NULL, 'IS NOT NULL');
          $entity_ids = array_values($query->execute());

          if (empty($entity_ids)) {
            continue;
          }

          foreach (array_chunk($entity_ids, $batchSize) as $entity_id_chunk) {
            $entities = $source_storage->loadMultiple($entity_id_chunk);
            if (!$entities) {
              continue;
            }

            // Collect all target IDs referenced in this batch.
            $target_ids = [];
            foreach ($entities as $entity) {
              if (!$entity->hasField($field_name)) {
                continue;
              }
              foreach ($entity->get($field_name) as $item) {
                $target_id = $item->target_id ?? NULL;
                if ($target_id !== NULL && $target_id !== '') {
                  $target_ids[(string) $target_id] = $target_id;
                }
              }
            }

            if (empty($target_ids)) {
              continue;
            }

            $existing_targets = $target_storage->loadMultiple(array_values($target_ids));
            $existing_lookup = array_fill_keys(array_keys($existing_targets), TRUE);

            // Fix each entity that has broken references.
            foreach ($entities as $entity) {
              if (!$entity->hasField($field_name)) {
                continue;
              }

              $source_id = $entity->id();
              $field_list = $entity->get($field_name);
              $broken_deltas = [];

              // Walk the field items in reverse so that removing by delta
              // does not shift later indices.
              $count = $field_list->count();
              for ($delta = $count - 1; $delta >= 0; $delta--) {
                $item = $field_list->get($delta);
                if ($item === NULL) {
                  continue;
                }
                $target_id = $item->target_id ?? NULL;
                if ($target_id === NULL || $target_id === '') {
                  continue;
                }
                if (!isset($existing_lookup[(string) $target_id])) {
                  $broken_deltas[] = [
                    'delta' => $delta,
                    'target_id' => $target_id,
                  ];
                }
              }

              if (empty($broken_deltas)) {
                continue;
              }

              // Remove broken items (already sorted high-to-low).
              foreach ($broken_deltas as $info) {
                $field_list->removeItem($info['delta']);
              }

              try {
                $entity->save();
                foreach ($broken_deltas as $info) {
                  $results[] = [
                    'source_entity_type' => $entity_type_id,
                    'source_id' => $source_id,
                    'field_name' => $field_name,
                    'field_type' => $field_type,
                    'target_type' => $target_type,
                    'target_id' => $info['target_id'],
                    'status' => 'fixed',
                  ];
                }
                $this->logger->info('Fixed broken references on %type %id field %field.', [
                  '%type' => $entity_type_id,
                  '%id' => $source_id,
                  '%field' => $field_name,
                ]);
              }
              catch (\Exception $exception) {
                foreach ($broken_deltas as $info) {
                  $results[] = [
                    'source_entity_type' => $entity_type_id,
                    'source_id' => $source_id,
                    'field_name' => $field_name,
                    'field_type' => $field_type,
                    'target_type' => $target_type,
                    'target_id' => $info['target_id'],
                    'status' => 'error',
                  ];
                }
                $this->logger->error('Failed to fix %type %id field %field: %message', [
                  '%type' => $entity_type_id,
                  '%id' => $source_id,
                  '%field' => $field_name,
                  '%message' => $exception->getMessage(),
                ]);
              }
            }
          }
        }
      }
    }

    return $results;
  }

}
