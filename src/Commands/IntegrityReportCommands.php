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
   * @command entity-reference-integrity:report
   * @aliases eri:report,eri-report
   * @usage drush entity-reference-integrity:report
   *   Display broken entity references.
   * @default-format table
   * @field-labels
   *   source_entity_type: 'Source entity type'
   *   source_id: 'Source ID'
   *   field_name: 'Field name'
   *   field_type: 'Field type'
   *   target_type: 'Target entity type'
   *   target_id: 'Target ID'
   */
  public function report(): RowsOfFields {
    $issues = $this->checker->scan();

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

    return new RowsOfFields($issues);
  }

}
