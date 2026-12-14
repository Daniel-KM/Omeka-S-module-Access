<?php declare(strict_types=1);

namespace AccessTest\Job;

use Access\Entity\AccessStatus;
use Access\Job\AccessStatusRebuild;
use AccessTest\AccessTestTrait;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Tests for the AccessStatusRebuild job with resources without access status.
 *
 * @group job
 * @group cascade
 */
class AccessStatusRebuildTest extends AbstractHttpControllerTestCase
{
    use AccessTestTrait;

    protected bool $accessProperty;

    protected $accessPropertyLevels;

    protected array $embargoProperties;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $settings = $this->getSettings();
        $this->accessProperty = (bool) $settings->get('access_property');
        $this->accessPropertyLevels = $settings->get('access_property_levels');
        $this->embargoProperties = [
            'access_property_level' => $settings->get('access_property_level'),
            'access_property_embargo_start' => $settings->get('access_property_embargo_start'),
            'access_property_embargo_end' => $settings->get('access_property_embargo_end'),
        ];
    }

    public function tearDown(): void
    {
        $settings = $this->getSettings();
        $settings->set('access_property', $this->accessProperty);
        $settings->set('access_property_levels', $this->accessPropertyLevels);
        foreach ($this->embargoProperties as $name => $value) {
            $settings->set($name, $value);
        }
        $this->cleanupResources();
        $this->logout();
        parent::tearDown();
    }

    public function testCreatesMissingStatusesAsFree(): void
    {
        $itemSet = $this->createItemSet();
        $item = $this->createItem(['item_set' => $itemSet]);
        $this->setAccessLevelSet($itemSet->id(), AccessStatus::RESERVED);
        $this->getConnection()->executeStatement('DELETE FROM `access_status` WHERE `id` = ?', [$item->id()]);

        $this->runJob(AccessStatusRebuild::class, []);

        $this->assertSame(
            ['level' => AccessStatus::RESERVED, 'level_set' => AccessStatus::FREE],
            $this->getConnection()->fetchAssociative('SELECT `level`, `level_set` FROM `access_status` WHERE `id` = ?', [$item->id()])
        );
    }

    /**
     * In property mode, the missing statuses are created before the sync from
     * the property values, so the property level is applied.
     */
    public function testCreatesMissingStatusesBeforeSyncFromProperties(): void
    {
        $settings = $this->getSettings();
        $settings->set('access_property', true);
        $term = $settings->get('access_property_level') ?: 'dcterms:accessRights';
        $settings->set('access_property_level', $term);
        $labels = array_replace(['reserved' => 'reserved'], (array) $settings->get('access_property_levels', []));

        $item = $this->createItem();
        $this->api()->update('items', $item->id(), [
            $term => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId($term),
                '@value' => $labels['reserved'],
            ]],
        ], [], ['isPartial' => true, 'collectionAction' => 'append']);
        $this->getConnection()->executeStatement('DELETE FROM `access_status` WHERE `id` = ?', [$item->id()]);

        $this->runJob(AccessStatusRebuild::class, []);

        $this->assertSame(
            ['level' => AccessStatus::RESERVED, 'level_set' => AccessStatus::RESERVED],
            $this->getConnection()->fetchAssociative('SELECT `level`, `level_set` FROM `access_status` WHERE `id` = ?', [$item->id()])
        );
    }

    /**
     * With the option "copy_to_properties", the removed property values are
     * restored from the own statuses before the sync, so the levels are kept.
     */
    public function testCopiesStatusesIntoPropertiesBeforeSync(): void
    {
        $settings = $this->getSettings();
        $settings->set('access_property', true);
        $term = $settings->get('access_property_level') ?: 'dcterms:accessRights';
        $settings->set('access_property_level', $term);
        $labels = array_replace(['free' => 'free', 'forbidden' => 'forbidden'], (array) $settings->get('access_property_levels', []));
        $propertyId = $this->getPropertyId($term);

        $itemSet = $this->createItemSet();
        $item = $this->createItem(['item_set' => $itemSet]);
        $this->setAccessLevelSet($itemSet->id(), AccessStatus::FORBIDDEN);
        $this->getConnection()->executeStatement('DELETE FROM `value` WHERE `property_id` = ? AND `resource_id` IN (?, ?)', [$propertyId, $itemSet->id(), $item->id()]);

        $this->runJob(AccessStatusRebuild::class, ['copy_to_properties' => true]);

        $connection = $this->getConnection();
        $values = $connection->fetchAllKeyValue('SELECT `resource_id`, `value` FROM `value` WHERE `property_id` = ? AND `resource_id` IN (?, ?)', [$propertyId, $itemSet->id(), $item->id()]);
        $this->assertSame($labels['forbidden'], $values[$itemSet->id()] ?? null);
        $this->assertSame($labels['free'], $values[$item->id()] ?? null);
        $this->assertSame(AccessStatus::FORBIDDEN, $connection->fetchOne('SELECT `level_set` FROM `access_status` WHERE `id` = ?', [$itemSet->id()]));
        $this->assertSame(AccessStatus::FORBIDDEN, $connection->fetchOne('SELECT `level` FROM `access_status` WHERE `id` = ?', [$item->id()]));
    }

    /**
     * With a single embargo property, the start and the end are stored as one
     * value (interval, open interval or end date) and read back unchanged.
     */
    public function testSingleEmbargoPropertyRoundTrip(): void
    {
        $settings = $this->getSettings();
        $settings->set('access_property', true);
        $settings->set('access_property_level', $settings->get('access_property_level') ?: 'dcterms:accessRights');
        $settings->set('access_property_embargo_start', 'curation:embargo');
        $settings->set('access_property_embargo_end', 'curation:embargo');
        $propertyId = $this->getPropertyId('curation:embargo');

        $expected = [
            '2026-01-01/2027-06-30' => ['2026-01-01 00:00:00', '2027-06-30 23:59:59'],
            '2026-01-01/..' => ['2026-01-01 00:00:00', null],
            '2027-06-30' => [null, '2027-06-30 23:59:59'],
            '2027-06-30T12:00:00' => [null, '2027-06-30 12:00:00'],
        ];
        $connection = $this->getConnection();
        $ids = [];
        foreach ($expected as $value => [$start, $end]) {
            $id = $this->createItem()->id();
            $ids[$id] = $value;
            $connection->executeStatement(
                'UPDATE `access_status` SET `embargo_start_set` = ?, `embargo_end_set` = ? WHERE `id` = ?',
                [$start, $end, $id]
            );
        }

        $this->runJob(AccessStatusRebuild::class, ['copy_to_properties' => true]);

        foreach ($ids as $id => $value) {
            $this->assertSame([$value], $connection->fetchFirstColumn('SELECT `value` FROM `value` WHERE `property_id` = ? AND `resource_id` = ?', [$propertyId, $id]));
            $this->assertSame(
                ['embargo_start_set' => $expected[$value][0], 'embargo_end_set' => $expected[$value][1]],
                $connection->fetchAssociative('SELECT `embargo_start_set`, `embargo_end_set` FROM `access_status` WHERE `id` = ?', [$id])
            );
        }
    }

    /**
     * The embargo dates are the same when read on save (php) and on rebuild
     * (sql), for partial dates, numeric data types and edtf values.
     */
    public function testEmbargoDatesFromTypedValues(): void
    {
        $settings = $this->getSettings();
        $settings->set('access_property', true);
        $settings->set('access_property_level', $settings->get('access_property_level') ?: 'dcterms:accessRights');
        $settings->set('access_property_embargo_start', 'curation:embargo');
        $settings->set('access_property_embargo_end', 'curation:embargo');
        $propertyId = $this->getPropertyId('curation:embargo');
        $dataTypes = $this->getServiceLocator()->get('Omeka\DataTypeManager');

        $cases = [
            ['literal', '2027', null, '2027-12-31 23:59:59'],
            ['literal', '2026/2027-02', '2026-01-01 00:00:00', '2027-02-28 23:59:59'],
            ['numeric:timestamp', '2027-06', null, '2027-06-30 23:59:59'],
            ['numeric:interval', '2026-01-01/2027-06-30', '2026-01-01 00:00:00', '2027-06-30 23:59:59'],
            ['edtf', '2027?', null, '2027-12-31 23:59:59'],
            ['edtf', '2026-03/2027-21', '2026-03-01 00:00:00', '2027-05-31 23:59:59'],
        ];
        $expected = [];
        foreach ($cases as [$type, $value, $start, $end]) {
            if (!$dataTypes->has($type)) {
                continue;
            }
            $item = $this->createItem();
            $this->api()->update('items', $item->id(), [
                'curation:embargo' => [[
                    'type' => $type,
                    'property_id' => $propertyId,
                    '@value' => $value,
                ]],
            ], [], ['isPartial' => true, 'collectionAction' => 'append']);
            $expected[$item->id()] = ['embargo_start_set' => $start, 'embargo_end_set' => $end, 'value' => "$type $value"];
        }

        $connection = $this->getConnection();
        $read = function () use ($connection, $expected): array {
            $result = [];
            foreach ($expected as $id => $dates) {
                $result[$id] = $connection->fetchAssociative('SELECT `embargo_start_set`, `embargo_end_set` FROM `access_status` WHERE `id` = ?', [$id])
                    + ['value' => $dates['value']];
            }
            return $result;
        };
        $this->assertSame($expected, $read(), 'On save.');

        $this->runJob(AccessStatusRebuild::class, []);
        $this->assertSame($expected, $read(), 'On rebuild.');
    }

    /**
     * The statuses are moved from two embargo properties to a single one, with
     * the new labels and the type edtf when available, and the previous values
     * are removed.
     */
    public function testTransferToNewProperties(): void
    {
        $settings = $this->getSettings();
        $settings->set('access_property', true);
        $settings->set('access_property_level', 'dcterms:accessRights');
        $settings->set('access_property_levels', ['free' => 'free', 'reserved' => 'reserved', 'protected' => 'protected', 'forbidden' => 'forbidden']);
        $settings->set('access_property_embargo_start', 'curation:start');
        $settings->set('access_property_embargo_end', 'curation:end');
        $previous = [
            'access_property' => true,
            'access_property_level' => 'dcterms:accessRights',
            'access_property_levels' => $settings->get('access_property_levels'),
            'access_property_level_datatype' => null,
            'access_property_embargo_start' => 'curation:start',
            'access_property_embargo_end' => 'curation:end',
        ];

        $item = $this->createItem();
        $values = [];
        foreach (['dcterms:accessRights' => 'reserved', 'curation:start' => '2026', 'curation:end' => '2027-06-30'] as $term => $value) {
            $values[$term] = [['type' => 'literal', 'property_id' => $this->getPropertyId($term), '@value' => $value]];
        }
        $this->api()->update('items', $item->id(), $values, [], ['isPartial' => true, 'collectionAction' => 'append']);

        $settings->set('access_property_level', 'curation:access');
        $settings->set('access_property_levels', ['free' => 'Libre', 'reserved' => 'Réservé', 'protected' => 'Protégé', 'forbidden' => 'Interdit']);
        $settings->set('access_property_embargo_start', 'curation:embargo');
        $settings->set('access_property_embargo_end', 'curation:embargo');

        $this->runJob(AccessStatusRebuild::class, ['from_properties' => $previous, 'remove_previous' => true]);

        $connection = $this->getConnection();
        $valuesOf = fn (string $term) => $connection->fetchAllAssociative(
            'SELECT `type`, `value` FROM `value` WHERE `property_id` = ? AND `resource_id` = ?',
            [$this->getPropertyId($term), $item->id()]
        );
        $hasEdtf = $this->getServiceLocator()->get('Omeka\DataTypeManager')->has('edtf');
        $this->assertSame([['type' => 'literal', 'value' => 'Réservé']], $valuesOf('curation:access'));
        $this->assertSame([['type' => $hasEdtf ? 'edtf' : 'literal', 'value' => '2026-01-01/2027-06-30']], $valuesOf('curation:embargo'));
        $this->assertSame([], $valuesOf('dcterms:accessRights'));
        $this->assertSame([], $valuesOf('curation:start'));
        $this->assertSame([], $valuesOf('curation:end'));
        $this->assertSame(
            ['level_set' => 'reserved', 'embargo_start_set' => '2026-01-01 00:00:00', 'embargo_end_set' => '2027-06-30 23:59:59'],
            $connection->fetchAssociative('SELECT `level_set`, `embargo_start_set`, `embargo_end_set` FROM `access_status` WHERE `id` = ?', [$item->id()])
        );
        if ($hasEdtf) {
            $this->assertSame(1, (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM `data_type_edtf` WHERE `property_id` = ? AND `resource_id` = ?',
                [$this->getPropertyId('curation:embargo'), $item->id()]
            ));
        }

        // A rebuild reads the new properties with the same result.
        $this->runJob(AccessStatusRebuild::class, []);
        $this->assertSame(
            ['level_set' => 'reserved', 'embargo_start_set' => '2026-01-01 00:00:00', 'embargo_end_set' => '2027-06-30 23:59:59'],
            $connection->fetchAssociative('SELECT `level_set`, `embargo_start_set`, `embargo_end_set` FROM `access_status` WHERE `id` = ?', [$item->id()])
        );
    }

    /**
     * A rebuild does not reset the statuses when the properties are empty, for
     * example after a change of the properties without transfer.
     */
    public function testRebuildKeepsStatusesWhenPropertiesAreEmpty(): void
    {
        $settings = $this->getSettings();
        $settings->set('access_property', true);
        $settings->set('access_property_level', 'curation:access');
        $settings->set('access_property_embargo_start', 'curation:embargo');
        $settings->set('access_property_embargo_end', 'curation:embargo');
        $connection = $this->getConnection();
        $connection->executeStatement(
            'DELETE `value` FROM `value` JOIN `access_status` ON `access_status`.`id` = `value`.`resource_id` WHERE `value`.`property_id` IN (?, ?)',
            [$this->getPropertyId('curation:access'), $this->getPropertyId('curation:embargo')]
        );

        $item = $this->createItem();
        $connection->executeStatement(
            "UPDATE `access_status` SET `level_set` = 'forbidden', `embargo_end_set` = '2027-01-01 00:00:00' WHERE `id` = ?",
            [$item->id()]
        );

        $this->runJob(AccessStatusRebuild::class, []);

        $this->assertSame(
            ['level_set' => 'forbidden', 'embargo_end_set' => '2027-01-01 00:00:00'],
            $connection->fetchAssociative('SELECT `level_set`, `embargo_end_set` FROM `access_status` WHERE `id` = ?', [$item->id()])
        );
    }

    /**
     * A label shared by two levels maps to the first one, like the resource
     * save, not to the last one ("protected" instead of "reserved").
     */
    public function testSharedLabelMapsToFirstLevel(): void
    {
        $settings = $this->getSettings();
        $settings->set('access_property', true);
        $term = $settings->get('access_property_level') ?: 'dcterms:accessRights';
        $settings->set('access_property_level', $term);
        $settings->set('access_property_levels', [
            'free' => 'Open',
            'reserved' => 'Restricted',
            'protected' => 'Restricted',
            'forbidden' => 'Closed',
        ]);

        $item = $this->createItem();
        $this->api()->update('items', $item->id(), [
            $term => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId($term),
                '@value' => 'Restricted',
            ]],
        ], [], ['isPartial' => true, 'collectionAction' => 'append']);

        $this->runJob(AccessStatusRebuild::class, []);

        $this->assertSame(
            ['level' => AccessStatus::RESERVED, 'level_set' => AccessStatus::RESERVED],
            $this->getConnection()->fetchAssociative('SELECT `level`, `level_set` FROM `access_status` WHERE `id` = ?', [$item->id()])
        );
    }

    /**
     * The rebuild of the upgrade does not read the property values, so a
     * status without property value (copied from the item to its medias before
     * version 3.4.45) keeps its level and its embargo.
     */
    public function testRebuildWithoutResyncKeepsStatusesWithoutPropertyValue(): void
    {
        $settings = $this->getSettings();
        $settings->set('access_property', true);
        $term = $settings->get('access_property_level') ?: 'dcterms:accessRights';
        $settings->set('access_property_level', $term);

        $item = $this->createItem();
        $connection = $this->getConnection();
        $connection->executeStatement('DELETE FROM `value` WHERE `resource_id` = ? AND `property_id` = ?', [$item->id(), $this->getPropertyId($term)]);
        $connection->executeStatement(
            'UPDATE `access_status` SET `level_set` = ?, `embargo_end_set` = ? WHERE `id` = ?',
            [AccessStatus::RESERVED, '2099-12-31 23:59:59', $item->id()]
        );

        $this->runJob(AccessStatusRebuild::class, ['resync_properties' => false]);

        $this->assertSame(
            ['level' => AccessStatus::RESERVED, 'level_set' => AccessStatus::RESERVED, 'embargo_end' => '2099-12-31 23:59:59'],
            $connection->fetchAssociative('SELECT `level`, `level_set`, `embargo_end` FROM `access_status` WHERE `id` = ?', [$item->id()])
        );
    }
}
