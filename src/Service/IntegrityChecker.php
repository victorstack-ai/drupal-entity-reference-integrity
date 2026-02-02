<?php

namespace Drupal\entity_reference_integrity\Service;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException;
use Drupal\Component\Plugin\Exception\PluginNotFoundException;

/**
 * Scans entity reference fields for missing target entities.
 */
class IntegrityChecker {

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
   * Scans for broken entity references.
   *
   * @return array<int, array<string, string|int>>
   *   A list of broken references with source and target metadata.
   */
  public function scan(): array {
    $issues = [];
    $field_maps = [
      'entity_reference' => $this->entityFieldManager->getFieldMapByFieldType('entity_reference'),
      'entity_reference_revisions' => $this->entityFieldManager->getFieldMapByFieldType('entity_reference_revisions'),
    ];

    foreach ($field_maps as $field_type => $field_map) {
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

          foreach (array_chunk($entity_ids, 50) as $entity_id_chunk) {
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

}
