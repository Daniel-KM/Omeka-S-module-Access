<?php declare(strict_types=1);

namespace Access\Job;

use Access\Stdlib\AccessCascade;
use Omeka\Job\AbstractJob;

/**
 * Rebuild the effective access columns (level, embargo) of every resource from
 * the own columns and the hierarchy item set > item > media.
 *
 * Used by the 3.4.45 upgrade to materialize the cascade for the first time, and
 * available afterwards from the config form to repair the effective columns
 * after a bulk import or any direct database edit that bypassed the resource
 * save events.
 *
 * The recompute is set-based SQL (three ordered passes), so it does not load
 * entities and stays fast even on large bases.
 */
class AccessStatusRebuild extends AbstractJob
{
    use AccessPropertiesTrait;

    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connection;

    public function perform(): void
    {
        $services = $this->getServiceLocator();
        $logger = $services->get('Omeka\Logger');

        $referenceIdProcessor = new \Laminas\Log\Processor\ReferenceId();
        $referenceIdProcessor->setReferenceId('access/rebuild_' . $this->job->getId());
        $logger->addProcessor($referenceIdProcessor);

        /** @var \Access\Stdlib\AccessCascade $cascade */
        $cascade = $services->get(AccessCascade::class);
        $settings = $services->get('Omeka\Settings');
        $connection = $services->get('Omeka\Connection');

        // Create the missing statuses first, so the reset, the sync from the
        // properties and the recompute apply to all resources.
        $count = $cascade->createMissingStatuses();
        if ($count) {
            $logger->notice(
                '{count} resources without access status were set as free, so they follow the level of their parents.', // @translate
                ['count' => $count]
            );
        }

        $this->connection = $connection;
        $this->logger = $logger;
        $isPropertyMode = (bool) $settings->get('access_property');
        $previous = $this->getArg('from_properties');
        $isTransfer = $isPropertyMode && is_array($previous);

        if ($isTransfer) {
            // Move the statuses from the previous properties to the current
            // ones: read the previous values (unless the property mode was
            // off), then write the current values with the current format.
            $wasPropertyMode = !empty($previous['access_property']);
            if ($wasPropertyMode) {
                $this->resyncFromProperties($previous);
            }
            if ($this->prepareProperties(true)) {
                $this->copyIndexIntoPropertyValues();
                $logger->notice(
                    'The access statuses were copied into the property values.' // @translate
                );
                if ($wasPropertyMode && $this->getArg('remove_previous')) {
                    $easyMeta = $services->get('Common\EasyMeta');
                    $keys = ['access_property_level', 'access_property_embargo_start', 'access_property_embargo_end'];
                    $previousIds = array_map(fn ($key) => $easyMeta->propertyId($previous[$key] ?? null), $keys);
                    $removedIds = array_diff(array_filter($previousIds), [$this->propertyLevelId, $this->propertyEmbargoStartId, $this->propertyEmbargoEndId]);
                    if ($removedIds) {
                        $this->deleteAccessPropertyValues($removedIds);
                        $logger->notice(
                            'The values of the previous access properties were removed.' // @translate
                        );
                    }
                }
            }
        } elseif ($isPropertyMode && $this->getArg('copy_to_properties')) {
            // Restore the property values from the own statuses, for example
            // after a bug that removed them, before the sync below.
            if ($this->prepareProperties(true)) {
                $this->copyIndexIntoPropertyValues();
                $logger->notice(
                    'The access statuses were copied into the property values.' // @translate
                );
            }
        }

        // Snapshot the current effective level, to report afterwards how many
        // resources become more or less restrictive. On the 3.4.45 upgrade,
        // this reveals for instance the free files inside a reserved item set
        // that now inherit its level.
        $connection->executeStatement('DROP TEMPORARY TABLE IF EXISTS `access_level_before`');
        $connection->executeStatement(
            'CREATE TEMPORARY TABLE `access_level_before` (INDEX `idx_id` (`id`))'
            . ' AS SELECT `id`, `level` FROM `access_status`'
        );

        // Optional reset: neutralize the admin decision of whole resource
        // types, to switch an install to a "by collection" logic (reset items
        // and media) or a "by document" logic (reset item sets). In property
        // mode, also delete the corresponding property values so the reset is
        // not reverted on the next save.
        $reset = array_values(array_intersect(
            ['item_sets', 'items', 'media'],
            (array) $this->getArg('reset', [])
        ));

        if ($reset) {
            $cascade->resetSetColumns($reset);
            $logger->info(
                'Reset the access status of: {types}.', // @translate
                ['types' => implode(', ', $reset)]
            );
            if ($settings->get('access_property')) {
                $easyMeta = $services->get('Common\EasyMeta');
                $propertyIds = array_values(array_filter(array_map(
                    fn ($key) => $easyMeta->propertyId($settings->get($key)),
                    ['access_property_level', 'access_property_embargo_start', 'access_property_embargo_end']
                )));
                $cascade->clearPropertyValues($reset, $propertyIds);
            }
        } elseif ($isPropertyMode && !$isTransfer && $this->getArg('resync_properties', true)) {
            // In property-storage mode, resync the "set" columns from the
            // property values first, so a bulk edit of the properties that
            // bypassed the resource save events is taken into account.
            $this->resyncFromProperties([
                'access_property_level' => $settings->get('access_property_level'),
                'access_property_levels' => $settings->get('access_property_levels', []),
                'access_property_embargo_start' => $settings->get('access_property_embargo_start'),
                'access_property_embargo_end' => $settings->get('access_property_embargo_end'),
            ], true);
        }

        $cascade->recomputeAll();

        // Report how the effective access levels moved. A file that becomes
        // more restrictive is no longer downloadable by visitors who could
        // reach it before (e.g. a free file inside a reserved item set).
        $rankBefore = "FIELD(`b`.`level`, 'free', 'reserved', 'protected', 'forbidden')";
        $rankAfter = "FIELD(`access_status`.`level`, 'free', 'reserved', 'protected', 'forbidden')";
        $counts = $connection->executeQuery(
            <<<SQL
            SELECT
                SUM($rankAfter > $rankBefore) AS more_restrictive,
                SUM($rankAfter < $rankBefore) AS less_restrictive
            FROM `access_status`
            JOIN `access_level_before` `b` ON `b`.`id` = `access_status`.`id`
            SQL
        )->fetchAssociative();
        $connection->executeStatement('DROP TEMPORARY TABLE IF EXISTS `access_level_before`');

        $moreRestrictive = (int) ($counts['more_restrictive'] ?? 0);
        $lessRestrictive = (int) ($counts['less_restrictive'] ?? 0);

        if ($moreRestrictive) {
            $logger->warn(
                '{count} resources are now more restricted than before (for example free files inside a reserved item set now follow its level), so their files can no longer be downloaded by visitors who could reach them before.', // @translate
                ['count' => $moreRestrictive]
            );
        }
        if ($lessRestrictive) {
            $logger->notice(
                '{count} resources are now less restricted than before.', // @translate
                ['count' => $lessRestrictive]
            );
        }

        $cascade->triggerUpdated();

        $logger->info(
            'End of the access rebuild.' // @translate
        );
    }

    /**
     * Update the "set" columns from the values of the specified properties.
     *
     * @param array $properties The settings of the properties.
     * @param bool $checkValues Skip when the properties have no value while
     *   some resources have an access status, for example after a change of
     *   the properties, else all the statuses would be reset.
     */
    protected function resyncFromProperties(array $properties, bool $checkValues = false): void
    {
        $services = $this->getServiceLocator();
        $easyMeta = $services->get('Common\EasyMeta');
        $levelPropertyId = $easyMeta->propertyId($properties['access_property_level'] ?? null);
        if (!$levelPropertyId) {
            return;
        }
        $embargoStartPropertyId = $easyMeta->propertyId($properties['access_property_embargo_start'] ?? null);
        $embargoEndPropertyId = $easyMeta->propertyId($properties['access_property_embargo_end'] ?? null);

        if ($checkValues) {
            $hasValues = $this->connection->executeQuery(
                <<<'SQL'
                SELECT 1
                FROM `value`
                JOIN `access_status` ON `access_status`.`id` = `value`.`resource_id`
                WHERE `value`.`property_id` IN (:property_ids)
                LIMIT 1
                SQL,
                ['property_ids' => array_filter([$levelPropertyId, $embargoStartPropertyId, $embargoEndPropertyId])],
                ['property_ids' => \Doctrine\DBAL\Connection::PARAM_INT_ARRAY]
            )->fetchOne();
            $hasStatuses = $this->connection->fetchOne(
                <<<'SQL'
                SELECT 1
                FROM `access_status`
                WHERE `level_set` <> 'free'
                    OR `embargo_start_set` IS NOT NULL
                    OR `embargo_end_set` IS NOT NULL
                LIMIT 1
                SQL
            );
            if (!$hasValues && $hasStatuses) {
                $this->logger->warn(
                    'The access properties have no value, but some resources have an access status, so the statuses were not updated from the properties. Check the option to copy the access statuses into the properties to fill them.' // @translate
                );
                return;
            }
        }

        // access_property_levels maps the canonical level to its label used as
        // the property value; invert it to value => level.
        $levels = ['free' => 'free', 'reserved' => 'reserved', 'protected' => 'protected', 'forbidden' => 'forbidden'];
        $labels = array_intersect_key(array_replace($levels, (array) ($properties['access_property_levels'] ?? [])), $levels);
        $valueToLevel = [];
        // A label shared by two levels maps to the first one, like the resource
        // save (array_search).
        foreach ($labels as $level => $label) {
            $valueToLevel[(string) $label] ??= $level;
        }
        $services->get(AccessCascade::class)->resyncSetFromProperties(
            $levelPropertyId,
            $valueToLevel,
            $embargoStartPropertyId,
            $embargoEndPropertyId,
            $services->get('Omeka\DataTypeManager')->has('edtf')
        );
        $this->logger->info(
            'Updated the access levels from the property values.' // @translate
        );
    }
}
