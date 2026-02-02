<?php

namespace Drupal\entity_reference_integrity\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\entity_reference_integrity\Service\IntegrityChecker;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Builds the entity reference integrity report.
 */
class IntegrityReportController extends ControllerBase {

  /**
   * The integrity checker service.
   *
   * @var \Drupal\entity_reference_integrity\Service\IntegrityChecker
   */
  protected IntegrityChecker $checker;

  /**
   * Constructs a new IntegrityReportController.
   */
  public function __construct(IntegrityChecker $checker) {
    $this->checker = $checker;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new static(
      $container->get('entity_reference_integrity.checker')
    );
  }

  /**
   * Returns the integrity report page.
   */
  public function report(): array {
    $issues = $this->checker->scan();
    $count = count($issues);

    $build = [
      '#cache' => ['max-age' => 0],
    ];

    $build['summary'] = [
      '#markup' => $this->t('Found @count broken reference(s).', ['@count' => $count]),
    ];

    if ($count === 0) {
      $build['empty'] = [
        '#markup' => $this->t('No broken references found.'),
      ];
      return $build;
    }

    $rows = [];
    foreach ($issues as $issue) {
      $rows[] = [
        $issue['source_entity_type'],
        $issue['source_id'],
        $issue['field_name'],
        $issue['field_type'],
        $issue['target_type'],
        $issue['target_id'],
      ];
    }

    $build['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Source entity type'),
        $this->t('Source ID'),
        $this->t('Field name'),
        $this->t('Field type'),
        $this->t('Target entity type'),
        $this->t('Target ID'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No broken references found.'),
    ];

    return $build;
  }

}
