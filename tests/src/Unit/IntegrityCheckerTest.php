<?php

namespace Drupal\Tests\entity_reference_integrity\Unit;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\entity_reference_integrity\Service\IntegrityChecker;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for IntegrityChecker.
 *
 * @coversDefaultClass \Drupal\entity_reference_integrity\Service\IntegrityChecker
 * @group entity_reference_integrity
 */
class IntegrityCheckerTest extends TestCase {

  /**
   * The mocked entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $entityTypeManager;

  /**
   * The mocked entity field manager.
   *
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $entityFieldManager;

  /**
   * The mocked logger.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $logger;

  /**
   * The integrity checker under test.
   *
   * @var \Drupal\entity_reference_integrity\Service\IntegrityChecker
   */
  protected IntegrityChecker $checker;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->entityFieldManager = $this->createMock(EntityFieldManagerInterface::class);
    $this->logger = $this->createMock(LoggerChannelInterface::class);

    $this->checker = new IntegrityChecker(
      $this->entityTypeManager,
      $this->entityFieldManager,
      $this->logger
    );
  }

  /**
   * Tests scan() returns empty when there are no entity reference fields.
   *
   * @covers ::scan
   */
  public function testScanReturnsEmptyWhenNoFields(): void {
    $this->entityFieldManager
      ->method('getFieldMapByFieldType')
      ->willReturnMap([
        ['entity_reference', []],
        ['entity_reference_revisions', []],
      ]);

    $result = $this->checker->scan();
    $this->assertSame([], $result);
  }

  /**
   * Tests scan() returns empty when all references are valid.
   *
   * @covers ::scan
   */
  public function testScanReturnsEmptyWhenAllReferencesValid(): void {
    $this->entityFieldManager
      ->method('getFieldMapByFieldType')
      ->willReturnMap([
        ['entity_reference', [
          'node' => [
            'field_author' => ['type' => 'entity_reference'],
          ],
        ]],
        ['entity_reference_revisions', []],
      ]);

    // Source storage.
    $sourceStorage = $this->createMock(EntityStorageInterface::class);
    // Target storage.
    $targetStorage = $this->createMock(EntityStorageInterface::class);

    $this->entityTypeManager
      ->method('getStorage')
      ->willReturnMap([
        ['node', $sourceStorage],
        ['user', $targetStorage],
      ]);

    // Field storage definition.
    $fieldStorageDef = $this->createMock(FieldStorageDefinitionInterface::class);
    $fieldStorageDef->method('isComputed')->willReturn(FALSE);
    $fieldStorageDef->method('isQueryable')->willReturn(TRUE);
    $fieldStorageDef->method('getSetting')
      ->with('target_type')
      ->willReturn('user');

    $this->entityFieldManager
      ->method('getFieldStorageDefinitions')
      ->with('node')
      ->willReturn(['field_author' => $fieldStorageDef]);

    // Query returns entity IDs.
    $query = $this->createMockEntityQuery(['10', '20']);
    $sourceStorage->method('getQuery')->willReturn($query);

    // Build source entities with valid references.
    $entity10 = $this->createMockEntity('10', 'field_author', ['5']);
    $entity20 = $this->createMockEntity('20', 'field_author', ['7']);
    $sourceStorage->method('loadMultiple')
      ->with(['10', '20'])
      ->willReturn(['10' => $entity10, '20' => $entity20]);

    // All targets exist.
    $target5 = $this->createMock(ContentEntityInterface::class);
    $target7 = $this->createMock(ContentEntityInterface::class);
    $targetStorage->method('loadMultiple')
      ->with(['5', '7'])
      ->willReturn(['5' => $target5, '7' => $target7]);

    $result = $this->checker->scan();
    $this->assertSame([], $result);
  }

  /**
   * Tests scan() detects a broken reference.
   *
   * @covers ::scan
   */
  public function testScanDetectsBrokenReference(): void {
    $this->entityFieldManager
      ->method('getFieldMapByFieldType')
      ->willReturnMap([
        ['entity_reference', [
          'node' => [
            'field_category' => ['type' => 'entity_reference'],
          ],
        ]],
        ['entity_reference_revisions', []],
      ]);

    $sourceStorage = $this->createMock(EntityStorageInterface::class);
    $targetStorage = $this->createMock(EntityStorageInterface::class);

    $this->entityTypeManager
      ->method('getStorage')
      ->willReturnMap([
        ['node', $sourceStorage],
        ['taxonomy_term', $targetStorage],
      ]);

    $fieldStorageDef = $this->createMock(FieldStorageDefinitionInterface::class);
    $fieldStorageDef->method('isComputed')->willReturn(FALSE);
    $fieldStorageDef->method('isQueryable')->willReturn(TRUE);
    $fieldStorageDef->method('getSetting')
      ->with('target_type')
      ->willReturn('taxonomy_term');

    $this->entityFieldManager
      ->method('getFieldStorageDefinitions')
      ->with('node')
      ->willReturn(['field_category' => $fieldStorageDef]);

    $query = $this->createMockEntityQuery(['1']);
    $sourceStorage->method('getQuery')->willReturn($query);

    // Entity 1 references taxonomy_term 99, which does not exist.
    $entity1 = $this->createMockEntity('1', 'field_category', ['99']);
    $sourceStorage->method('loadMultiple')
      ->with(['1'])
      ->willReturn(['1' => $entity1]);

    // Target 99 does not exist -- loadMultiple returns empty.
    $targetStorage->method('loadMultiple')
      ->with(['99'])
      ->willReturn([]);

    $result = $this->checker->scan();

    $this->assertCount(1, $result);
    $this->assertSame('node', $result[0]['source_entity_type']);
    $this->assertSame('1', $result[0]['source_id']);
    $this->assertSame('field_category', $result[0]['field_name']);
    $this->assertSame('entity_reference', $result[0]['field_type']);
    $this->assertSame('taxonomy_term', $result[0]['target_type']);
    $this->assertSame('99', $result[0]['target_id']);
  }

  /**
   * Tests scan() skips computed and non-queryable fields.
   *
   * @covers ::scan
   */
  public function testScanSkipsComputedFields(): void {
    $this->entityFieldManager
      ->method('getFieldMapByFieldType')
      ->willReturnMap([
        ['entity_reference', [
          'node' => [
            'field_computed' => ['type' => 'entity_reference'],
          ],
        ]],
        ['entity_reference_revisions', []],
      ]);

    $sourceStorage = $this->createMock(EntityStorageInterface::class);
    $this->entityTypeManager
      ->method('getStorage')
      ->with('node')
      ->willReturn($sourceStorage);

    $fieldStorageDef = $this->createMock(FieldStorageDefinitionInterface::class);
    $fieldStorageDef->method('isComputed')->willReturn(TRUE);
    $fieldStorageDef->method('isQueryable')->willReturn(TRUE);

    $this->entityFieldManager
      ->method('getFieldStorageDefinitions')
      ->with('node')
      ->willReturn(['field_computed' => $fieldStorageDef]);

    $result = $this->checker->scan();
    $this->assertSame([], $result);
  }

  /**
   * Tests scan() handles multiple broken references on a single entity.
   *
   * @covers ::scan
   */
  public function testScanMultipleBrokenRefsOnOneEntity(): void {
    $this->entityFieldManager
      ->method('getFieldMapByFieldType')
      ->willReturnMap([
        ['entity_reference', [
          'node' => [
            'field_tags' => ['type' => 'entity_reference'],
          ],
        ]],
        ['entity_reference_revisions', []],
      ]);

    $sourceStorage = $this->createMock(EntityStorageInterface::class);
    $targetStorage = $this->createMock(EntityStorageInterface::class);

    $this->entityTypeManager
      ->method('getStorage')
      ->willReturnMap([
        ['node', $sourceStorage],
        ['taxonomy_term', $targetStorage],
      ]);

    $fieldStorageDef = $this->createMock(FieldStorageDefinitionInterface::class);
    $fieldStorageDef->method('isComputed')->willReturn(FALSE);
    $fieldStorageDef->method('isQueryable')->willReturn(TRUE);
    $fieldStorageDef->method('getSetting')
      ->with('target_type')
      ->willReturn('taxonomy_term');

    $this->entityFieldManager
      ->method('getFieldStorageDefinitions')
      ->with('node')
      ->willReturn(['field_tags' => $fieldStorageDef]);

    $query = $this->createMockEntityQuery(['5']);
    $sourceStorage->method('getQuery')->willReturn($query);

    // Entity 5 references terms 10, 20, 30 -- only 20 exists.
    $entity5 = $this->createMockEntity('5', 'field_tags', ['10', '20', '30']);
    $sourceStorage->method('loadMultiple')
      ->with(['5'])
      ->willReturn(['5' => $entity5]);

    $existingTarget = $this->createMock(ContentEntityInterface::class);
    $targetStorage->method('loadMultiple')
      ->willReturn(['20' => $existingTarget]);

    $result = $this->checker->scan();

    $this->assertCount(2, $result);

    $brokenIds = array_column($result, 'target_id');
    $this->assertContains('10', $brokenIds);
    $this->assertContains('30', $brokenIds);
  }

  /**
   * Tests scan() processes entities in batches.
   *
   * @covers ::scan
   */
  public function testScanBatchProcessing(): void {
    $this->entityFieldManager
      ->method('getFieldMapByFieldType')
      ->willReturnMap([
        ['entity_reference', [
          'node' => [
            'field_ref' => ['type' => 'entity_reference'],
          ],
        ]],
        ['entity_reference_revisions', []],
      ]);

    $sourceStorage = $this->createMock(EntityStorageInterface::class);
    $targetStorage = $this->createMock(EntityStorageInterface::class);

    $this->entityTypeManager
      ->method('getStorage')
      ->willReturnMap([
        ['node', $sourceStorage],
        ['user', $targetStorage],
      ]);

    $fieldStorageDef = $this->createMock(FieldStorageDefinitionInterface::class);
    $fieldStorageDef->method('isComputed')->willReturn(FALSE);
    $fieldStorageDef->method('isQueryable')->willReturn(TRUE);
    $fieldStorageDef->method('getSetting')
      ->with('target_type')
      ->willReturn('user');

    $this->entityFieldManager
      ->method('getFieldStorageDefinitions')
      ->with('node')
      ->willReturn(['field_ref' => $fieldStorageDef]);

    // 3 entity IDs, batch size 2 -> two batches.
    $query = $this->createMockEntityQuery(['1', '2', '3']);
    $sourceStorage->method('getQuery')->willReturn($query);

    // Batch 1: entities 1,2; Batch 2: entity 3.
    $entity1 = $this->createMockEntity('1', 'field_ref', ['100']);
    $entity2 = $this->createMockEntity('2', 'field_ref', ['101']);
    $entity3 = $this->createMockEntity('3', 'field_ref', ['100']);

    $sourceStorage->method('loadMultiple')
      ->willReturnCallback(function (array $ids) use ($entity1, $entity2, $entity3) {
        $map = ['1' => $entity1, '2' => $entity2, '3' => $entity3];
        $result = [];
        foreach ($ids as $id) {
          if (isset($map[$id])) {
            $result[$id] = $map[$id];
          }
        }
        return $result;
      });

    // Target 100 exists, 101 does not.
    $existingTarget = $this->createMock(ContentEntityInterface::class);
    $targetStorage->method('loadMultiple')
      ->willReturnCallback(function (array $ids) use ($existingTarget) {
        $result = [];
        foreach ($ids as $id) {
          if ((string) $id === '100') {
            $result['100'] = $existingTarget;
          }
        }
        return $result;
      });

    // Use batch size 2.
    $result = $this->checker->scan(2);

    // Only entity 2 referencing target 101 is broken.
    $this->assertCount(1, $result);
    $this->assertSame('2', $result[0]['source_id']);
    $this->assertSame('101', $result[0]['target_id']);
  }

  /**
   * Tests fix() removes broken references and saves entities.
   *
   * @covers ::fix
   */
  public function testFixRemovesBrokenReferences(): void {
    $this->entityFieldManager
      ->method('getFieldMapByFieldType')
      ->willReturnMap([
        ['entity_reference', [
          'node' => [
            'field_ref' => ['type' => 'entity_reference'],
          ],
        ]],
        ['entity_reference_revisions', []],
      ]);

    $sourceStorage = $this->createMock(EntityStorageInterface::class);
    $targetStorage = $this->createMock(EntityStorageInterface::class);

    $this->entityTypeManager
      ->method('getStorage')
      ->willReturnMap([
        ['node', $sourceStorage],
        ['user', $targetStorage],
      ]);

    $fieldStorageDef = $this->createMock(FieldStorageDefinitionInterface::class);
    $fieldStorageDef->method('isComputed')->willReturn(FALSE);
    $fieldStorageDef->method('isQueryable')->willReturn(TRUE);
    $fieldStorageDef->method('getSetting')
      ->with('target_type')
      ->willReturn('user');

    $this->entityFieldManager
      ->method('getFieldStorageDefinitions')
      ->with('node')
      ->willReturn(['field_ref' => $fieldStorageDef]);

    $query = $this->createMockEntityQuery(['1']);
    $sourceStorage->method('getQuery')->willReturn($query);

    // Build a fixable entity: references user 50 (missing) and user 60 (exists).
    $fieldItemList = $this->createMockFieldItemList(['50', '60']);
    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('id')->willReturn('1');
    $entity->method('hasField')->with('field_ref')->willReturn(TRUE);
    $entity->method('get')->with('field_ref')->willReturn($fieldItemList);
    // Expect save to be called.
    $entity->expects($this->once())->method('save');

    $sourceStorage->method('loadMultiple')
      ->with(['1'])
      ->willReturn(['1' => $entity]);

    $existingTarget = $this->createMock(ContentEntityInterface::class);
    $targetStorage->method('loadMultiple')
      ->with(['50', '60'])
      ->willReturn(['60' => $existingTarget]);

    // Expect removeItem to be called for delta 0 (target_id 50).
    $fieldItemList->expects($this->once())
      ->method('removeItem')
      ->with(0);

    $result = $this->checker->fix();

    $this->assertCount(1, $result);
    $this->assertSame('fixed', $result[0]['status']);
    $this->assertSame('50', $result[0]['target_id']);
    $this->assertSame('1', $result[0]['source_id']);
  }

  /**
   * Tests fix() reports error status when entity save fails.
   *
   * @covers ::fix
   */
  public function testFixReportsErrorOnSaveFailure(): void {
    $this->entityFieldManager
      ->method('getFieldMapByFieldType')
      ->willReturnMap([
        ['entity_reference', [
          'node' => [
            'field_ref' => ['type' => 'entity_reference'],
          ],
        ]],
        ['entity_reference_revisions', []],
      ]);

    $sourceStorage = $this->createMock(EntityStorageInterface::class);
    $targetStorage = $this->createMock(EntityStorageInterface::class);

    $this->entityTypeManager
      ->method('getStorage')
      ->willReturnMap([
        ['node', $sourceStorage],
        ['user', $targetStorage],
      ]);

    $fieldStorageDef = $this->createMock(FieldStorageDefinitionInterface::class);
    $fieldStorageDef->method('isComputed')->willReturn(FALSE);
    $fieldStorageDef->method('isQueryable')->willReturn(TRUE);
    $fieldStorageDef->method('getSetting')
      ->with('target_type')
      ->willReturn('user');

    $this->entityFieldManager
      ->method('getFieldStorageDefinitions')
      ->with('node')
      ->willReturn(['field_ref' => $fieldStorageDef]);

    $query = $this->createMockEntityQuery(['1']);
    $sourceStorage->method('getQuery')->willReturn($query);

    $fieldItemList = $this->createMockFieldItemList(['50']);
    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('id')->willReturn('1');
    $entity->method('hasField')->with('field_ref')->willReturn(TRUE);
    $entity->method('get')->with('field_ref')->willReturn($fieldItemList);
    // Save throws exception.
    $entity->method('save')
      ->willThrowException(new \RuntimeException('Database error'));

    $sourceStorage->method('loadMultiple')
      ->with(['1'])
      ->willReturn(['1' => $entity]);

    $targetStorage->method('loadMultiple')
      ->with(['50'])
      ->willReturn([]);

    $this->logger->expects($this->atLeastOnce())->method('error');

    $result = $this->checker->fix();

    $this->assertCount(1, $result);
    $this->assertSame('error', $result[0]['status']);
    $this->assertSame('50', $result[0]['target_id']);
  }

  /**
   * Tests that the BATCH_SIZE constant has a sensible default.
   *
   * @covers ::scan
   */
  public function testDefaultBatchSize(): void {
    $this->assertSame(50, IntegrityChecker::BATCH_SIZE);
  }

  /**
   * Creates a mock entity query that returns the given IDs.
   *
   * @param string[] $entityIds
   *   The entity IDs to return.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject
   *   A mock entity query.
   */
  protected function createMockEntityQuery(array $entityIds) {
    $query = $this->createMock(\Drupal\Core\Entity\Query\QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('execute')->willReturn(array_combine($entityIds, $entityIds));
    return $query;
  }

  /**
   * Creates a mock content entity with a single reference field.
   *
   * @param string $id
   *   The entity ID.
   * @param string $fieldName
   *   The field name.
   * @param string[] $targetIds
   *   The target IDs referenced by the field.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface|\PHPUnit\Framework\MockObject\MockObject
   *   A mocked entity.
   */
  protected function createMockEntity(string $id, string $fieldName, array $targetIds) {
    $items = [];
    foreach ($targetIds as $targetId) {
      $item = $this->createMock(FieldItemInterface::class);
      $item->target_id = $targetId;
      $items[] = $item;
    }

    $fieldItemList = $this->createMock(FieldItemListInterface::class);
    $fieldItemList->method('getIterator')
      ->willReturn(new \ArrayIterator($items));

    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('id')->willReturn($id);
    $entity->method('hasField')->with($fieldName)->willReturn(TRUE);
    $entity->method('get')->with($fieldName)->willReturn($fieldItemList);

    return $entity;
  }

  /**
   * Creates a mock field item list that supports count, get, and removeItem.
   *
   * @param string[] $targetIds
   *   The target IDs for field items.
   *
   * @return \Drupal\Core\Field\FieldItemListInterface|\PHPUnit\Framework\MockObject\MockObject
   *   A mocked field item list.
   */
  protected function createMockFieldItemList(array $targetIds) {
    $items = [];
    foreach ($targetIds as $targetId) {
      $item = $this->createMock(FieldItemInterface::class);
      $item->target_id = $targetId;
      $items[] = $item;
    }

    $fieldItemList = $this->createMock(FieldItemListInterface::class);
    $fieldItemList->method('getIterator')
      ->willReturn(new \ArrayIterator($items));
    $fieldItemList->method('count')
      ->willReturn(count($items));
    $fieldItemList->method('get')
      ->willReturnCallback(function (int $delta) use ($items) {
        return $items[$delta] ?? NULL;
      });

    return $fieldItemList;
  }

}
