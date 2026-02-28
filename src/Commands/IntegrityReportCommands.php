<?php

namespace Drupal\entity_reference_integrity\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\entity_reference_integrity\Service\IntegrityChecker;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for entity reference integrity reports.
 */
final class IntegrityReportCommands extends DrushCommands {

  /**
   * Construct the command class.
   */
  public function __construct(
    private readonly IntegrityChecker $checker,
  ) {
    parent::__construct();
  }

  /**
   * Print a report of broken entity references.
   *
   * @param array $options
   *   An associative array of options.
   *
   * @command entity-reference-integrity:report
   * @aliases eri:report,eri-report
   * @option fix Automatically remove broken references from source entities.
   * @option batch-size Number of entities to process per batch (default: 50).
   * @usage drush entity-reference-integrity:report
   *   Display broken entity references.
   * @usage drush entity-reference-integrity:report --fix
   *   Fix broken entity references by removing invalid target IDs.
   * @usage drush entity-reference-integrity:report --batch-size=100
   *   Process 100 entities per batch instead of the default 50.
   * @default-format table
   * @field-labels
   *   source_entity_type: 'Source entity type'
   *   source_id: 'Source ID'
   *   field_name: 'Field name'
   *   field_type: 'Field type'
   *   target_type: 'Target entity type'
   *   target_id: 'Target ID'
   *   status: 'Status'
   */
  public function report(array $options = [
    'fix' => FALSE,
    'batch-size' => IntegrityChecker::BATCH_SIZE,
  ]): RowsOfFields {
    $batchSize = (int) $options['batch-size'];

    if ($options['fix']) {
      $this->logger()->warning('Running in fix mode. Broken references will be removed from source entities.');

      $results = $this->checker->fix($batchSize);

      if (empty($results)) {
        $this->logger()->success('No broken references detected. Nothing to fix.');
        return new RowsOfFields([]);
      }

      $fixed = count(array_filter($results, static fn(array $r) => $r['status'] === 'fixed'));
      $errors = count(array_filter($results, static fn(array $r) => $r['status'] === 'error'));

      $this->logger()->success(dt('Fixed @fixed broken reference(s). Errors: @errors.', [
        '@fixed' => $fixed,
        '@errors' => $errors,
      ]));

      return new RowsOfFields($results);
    }

    $issues = $this->checker->scan($batchSize);

    if (!$issues) {
      $this->logger()->success('No broken references detected.');
      return new RowsOfFields([]);
    }

    usort(
      $issues,
      static function (array $a, array $b): int {
        return [
          $a['source_entity_type'],
          (string) $a['source_id'],
          $a['field_name'],
          $a['target_type'],
          (string) $a['target_id'],
        ] <=> [
          $b['source_entity_type'],
          (string) $b['source_id'],
          $b['field_name'],
          $b['target_type'],
          (string) $b['target_id'],
        ];
      }
    );

    $this->logger()->notice(dt('Found @count broken reference(s).', [
      '@count' => count($issues),
    ]));

    return new RowsOfFields($issues);
  }

}
