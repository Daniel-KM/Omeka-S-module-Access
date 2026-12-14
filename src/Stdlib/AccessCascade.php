<?php declare(strict_types=1);

namespace Access\Stdlib;

use Doctrine\DBAL\Connection;
use Laminas\EventManager\EventManagerInterface;

/**
 * Materialize the effective access columns of access_status from the "set"
 * columns and the hierarchy item set > item > media.
 *
 * The effective level of a resource is the strictest set level along its chain,
 * on the order free < reserved < protected < forbidden:
 *   - item set: effective = set (item sets have no parent);
 *   - item:     effective = max(item.set, max of its item sets set);
 *   - media:    effective = max(media.set, parent item effective).
 *
 * Embargo cascades the same way only when enabled (earliest set start, latest
 * set end along the chain); otherwise effective embargo = set embargo. The
 * level and the embargo are always materialized and checked independently.
 *
 * The recompute is set-based SQL, ordered item sets, then items, then media, so
 * each layer reads the already-updated effective value of its parent. It runs
 * on the whole base (rebuild job) or on a subtree (resource save events).
 *
 * At the end of a process, triggerUpdated() notifies the other modules with the
 * event "access.status.updated" and the ids of the recomputed resources (null
 * for all resources), so they can adapt their data (visibility of a text…).
 */
class AccessCascade
{
    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connection;

    /**
     * @var bool
     */
    protected $embargoCascade;

    /**
     * @var \Laminas\EventManager\EventManagerInterface
     */
    protected $eventManager;

    /**
     * @var bool|null Cached engine check (true for MySQL, false for MariaDB).
     */
    protected $isMysql;

    /**
     * @var int[]|null Ids recomputed since the last notification, null for all.
     */
    protected $recomputedIds = [];

    /**
     * SQL fragment ranking a level column on the documented order. FIELD
     * returns 1..4, or 0 for an unknown value, so COALESCE keeps it >= 1.
     */
    protected const RANK = "FIELD(%s, 'free', 'reserved', 'protected', 'forbidden')";

    /**
     * Maximum number of ids sent in the event, else all resources are sent.
     */
    protected const MAX_NOTIFIED_IDS = 10000;

    protected const UNRANK = "ELT(%s, 'free', 'reserved', 'protected', 'forbidden')";

    public function __construct(Connection $connection, EventManagerInterface $eventManager, bool $embargoCascade)
    {
        $this->connection = $connection;
        $this->eventManager = $eventManager;
        $this->embargoCascade = $embargoCascade;
    }

    /**
     * Notify the other modules that the effective access statuses changed.
     *
     * The param "resource_ids" lists the recomputed resources since the last
     * notification, or is null when all resources may have changed.
     *
     * @param bool $all Set true when the statuses were updated outside of the
     *   cascade.
     */
    public function triggerUpdated(bool $all = false): void
    {
        $ids = $all ? null : $this->recomputedIds;
        $this->recomputedIds = [];
        if ($ids === []) {
            return;
        }
        $this->eventManager->trigger('access.status.updated', $this, [
            'resource_ids' => $ids === null ? null : array_values(array_unique($ids)),
        ]);
    }

    /**
     * Create the missing access statuses of item sets, items and medias, with
     * the level free, so their effective level follows their parents.
     *
     * @return int The number of created statuses.
     */
    public function createMissingStatuses(): int
    {
        return $this->insertMissingStatuses(
            <<<'SQL'
            SELECT `id` FROM `resource`
            WHERE `resource_type` IN ("Omeka\\Entity\\ItemSet", "Omeka\\Entity\\Item", "Omeka\\Entity\\Media")
            SQL
        );
    }

    /**
     * Create the missing access statuses of the listed resources as free.
     *
     * @param string $idsSql A select of the resource ids as column "id".
     */
    protected function insertMissingStatuses(string $idsSql): int
    {
        return (int) $this->connection->executeStatement(
            <<<SQL
            INSERT INTO `access_status` (`id`, `level`, `level_set`)
            SELECT `ids`.`id`, 'free', 'free'
            FROM ($idsSql) `ids`
            LEFT JOIN `access_status` ON `access_status`.`id` = `ids`.`id`
            WHERE `access_status`.`id` IS NULL
            SQL
        );
    }

    /**
     * Recompute the effective columns for every access_status row.
     */
    public function recomputeAll(): void
    {
        $this->recomputeItemSets(null);
        $this->recomputeItems(null);
        $this->recomputeMediaSet(null);
    }

    /**
     * Neutralize the admin decision (set columns) of whole resource types, so
     * their access is driven only by the other levels of the hierarchy.
     *
     * Reset item sets to make the access driven by items and media ("by
     * document"); reset items and media to make it driven by item sets ("by
     * collection"). Call recomputeAll() afterwards to materialize the result.
     *
     * @param string[] $resourceTypes Any of 'item_sets', 'items', 'media'.
     */
    public function resetSetColumns(array $resourceTypes): void
    {
        $map = [
            'item_sets' => 'Omeka\\Entity\\ItemSet',
            'items' => 'Omeka\\Entity\\Item',
            'media' => 'Omeka\\Entity\\Media',
        ];
        $types = array_values(array_intersect_key($map, array_flip($resourceTypes)));
        if (!$types) {
            return;
        }
        $this->connection->executeStatement(
            <<<'SQL'
            UPDATE `access_status`
            JOIN `resource` ON `resource`.`id` = `access_status`.`id`
            SET `access_status`.`level_set` = 'free',
                `access_status`.`embargo_start_set` = NULL,
                `access_status`.`embargo_end_set` = NULL
            WHERE `resource`.`resource_type` IN (:types)
            SQL,
            ['types' => $types],
            ['types' => \Doctrine\DBAL\Connection::PARAM_STR_ARRAY]
        );
    }

    /**
     * Delete the access property values of whole resource types.
     *
     * Property-storage mode only, used with resetSetColumns() so the reset is
     * not reverted the next time a reset resource is saved and its property
     * value mirrors back into the set columns.
     *
     * @param string[] $resourceTypes Any of 'item_sets', 'items', 'media'.
     * @param int[] $propertyIds Level and embargo property ids.
     */
    public function clearPropertyValues(array $resourceTypes, array $propertyIds): void
    {
        $map = [
            'item_sets' => 'Omeka\\Entity\\ItemSet',
            'items' => 'Omeka\\Entity\\Item',
            'media' => 'Omeka\\Entity\\Media',
        ];
        $types = array_values(array_intersect_key($map, array_flip($resourceTypes)));
        $propertyIds = array_values(array_filter(array_map('intval', $propertyIds)));
        if (!$types || !$propertyIds) {
            return;
        }
        $this->connection->executeStatement(
            <<<'SQL'
            DELETE `value`
            FROM `value`
            JOIN `resource` ON `resource`.`id` = `value`.`resource_id`
            WHERE `resource`.`resource_type` IN (:types)
                AND `value`.`property_id` IN (:props)
            SQL,
            ['types' => $types, 'props' => $propertyIds],
            [
                'types' => \Doctrine\DBAL\Connection::PARAM_STR_ARRAY,
                'props' => \Doctrine\DBAL\Connection::PARAM_INT_ARRAY,
            ]
        );
    }

    /**
     * Resync the "set" columns from the property values, for the whole base.
     *
     * Only used in property-storage mode, before recomputeAll(), so a bulk edit
     * of the property values that bypassed the resource save events is
     * reflected into the set columns and then into the effective ones.
     *
     * @param int $levelPropertyId Property id holding the access level value.
     * @param array $valueToLevel Map of the property text value to the
     *   canonical level (free/reserved/protected/forbidden).
     * @param int|null $embargoStartPropertyId Property id of the embargo start.
     * @param int|null $embargoEndPropertyId Property id of the embargo end.
     * @param bool $useEdtf Read the values "edtf" from the index of module
     *   DataTypeEdtf.
     */
    public function resyncSetFromProperties(
        int $levelPropertyId,
        array $valueToLevel,
        ?int $embargoStartPropertyId,
        ?int $embargoEndPropertyId,
        bool $useEdtf = false
    ): void {
        // Reset the set columns, then fill them from the property values.
        $this->connection->executeStatement(
            'UPDATE `access_status` SET `level_set` = \'free\', `embargo_start_set` = NULL, `embargo_end_set` = NULL'
        );

        // Level: one CASE mapping every configured value to its level.
        $cases = '';
        $params = ['prop' => $levelPropertyId];
        $i = 0;
        foreach ($valueToLevel as $value => $level) {
            if (!in_array($level, ['free', 'reserved', 'protected', 'forbidden'], true)) {
                continue;
            }
            $cases .= " WHEN :val$i THEN :lvl$i";
            $params["val$i"] = (string) $value;
            $params["lvl$i"] = $level;
            ++$i;
        }
        if ($cases !== '') {
            $this->connection->executeStatement(
                <<<SQL
                UPDATE `access_status`
                JOIN `value` ON `value`.`resource_id` = `access_status`.`id`
                    AND `value`.`property_id` = :prop
                SET `access_status`.`level_set` = CASE `value`.`value`$cases ELSE 'free' END
                SQL,
                $params
            );
        }

        // Embargo start/end: the property value is an ISO string that may be
        // partial (year, year-month) and use a "T" separator. Normalize it to a
        // datetime (floor for the start, ceil for the end); an unrecognized
        // format becomes NULL, so a stray value neither crashes the migration
        // nor sets a bogus embargo.
        $isSingleProperty = $embargoStartPropertyId === $embargoEndPropertyId;
        [$startSql, $endSql] = EmbargoValue::sql("REPLACE(`value`.`value`, 'T', ' ')", $isSingleProperty);
        $notEdtf = $useEdtf ? "AND `value`.`type` <> 'edtf'" : '';
        foreach ([
            'embargo_start_set' => [$embargoStartPropertyId, false, $startSql],
            'embargo_end_set' => [$embargoEndPropertyId, true, $endSql],
        ] as $column => [$propertyId, $isEnd, $dateSql]) {
            if (!$propertyId) {
                continue;
            }
            $value = $this->normalizeIsoDateSql($dateSql, $isEnd);
            $this->connection->executeStatement(
                <<<SQL
                UPDATE `access_status`
                JOIN `value` ON `value`.`resource_id` = `access_status`.`id`
                    AND `value`.`property_id` = :prop
                SET `access_status`.`$column` = $value
                WHERE `value`.`value` IS NOT NULL AND `value`.`value` <> '' $notEdtf
                SQL,
                ['prop' => $propertyId]
            );
            if (!$useEdtf) {
                continue;
            }
            // The bounds of an edtf value (uncertain date, season, set…) are
            // read from the index of the module.
            $value = $isEnd
                ? EmbargoValue::sqlFromEdtf('`edtf`.`max_date`', '`edtf`.`max_time`')
                : EmbargoValue::sqlFromEdtf('`edtf`.`min_date`', '`edtf`.`min_time`');
            $onlyInterval = !$isEnd && $isSingleProperty ? "AND LOCATE('/', `value`.`value`) > 0" : '';
            $this->connection->executeStatement(
                <<<SQL
                UPDATE `access_status`
                JOIN `value` ON `value`.`resource_id` = `access_status`.`id`
                    AND `value`.`property_id` = :prop
                    AND `value`.`type` = 'edtf'
                JOIN (
                    SELECT `resource_id`,
                        MIN(`value_min_date`) AS `min_date`, MIN(`value_min_time`) AS `min_time`,
                        MAX(`value_max_date`) AS `max_date`, MAX(`value_max_time`) AS `max_time`
                    FROM `data_type_edtf`
                    WHERE `property_id` = :prop
                    GROUP BY `resource_id`
                ) AS `edtf` ON `edtf`.`resource_id` = `access_status`.`id`
                SET `access_status`.`$column` = $value
                WHERE 1 $onlyInterval
                SQL,
                ['prop' => $propertyId]
            );
        }
    }

    /**
     * Build a SQL expression normalizing an ISO date value (possibly partial)
     * to a datetime, or NULL when the format is not recognized.
     *
     * A year is padded to its first/last day, a year-month to its first/last
     * day of the month: floor when $isEnd is false (embargo start), ceil when
     * true (embargo end). A full datetime is kept as is.
     *
     * @param string $v SQL expression yielding the value, "T" already replaced.
     */
    protected function normalizeIsoDateSql(string $v, bool $isEnd): string
    {
        if ($isEnd) {
            $day = 'CONCAT(' . $v . ", ' 23:59:59')";
            $month = 'CONCAT(LAST_DAY(CONCAT(' . $v . ", '-01')), ' 23:59:59')";
            $year = 'CONCAT(' . $v . ", '-12-31 23:59:59')";
        } else {
            $day = 'CONCAT(' . $v . ", ' 00:00:00')";
            $month = 'CONCAT(' . $v . ", '-01 00:00:00')";
            $year = 'CONCAT(' . $v . ", '-01-01 00:00:00')";
        }
        return 'CASE'
            . ' WHEN ' . $v . " REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}' THEN " . $v
            . ' WHEN ' . $v . " REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN " . $day
            . ' WHEN ' . $v . " REGEXP '^[0-9]{4}-[0-9]{2}$' THEN " . $month
            . ' WHEN ' . $v . " REGEXP '^[0-9]{4}$' THEN " . $year
            . ' ELSE NULL END';
    }

    /**
     * Recompute an item set, its items and their media.
     */
    public function recomputeItemSet(int $itemSetId): void
    {
        // The subtree is selected via sql, because an item set may contain
        // millions of medias.
        $itemsSql = "SELECT `item_id` AS `id` FROM `item_item_set` WHERE `item_set_id` = $itemSetId";
        $mediaSql = "SELECT `media`.`id` FROM `item_item_set` JOIN `media` ON `media`.`item_id` = `item_item_set`.`item_id` WHERE `item_item_set`.`item_set_id` = $itemSetId";

        // The subtree may contain resources without status, for example after
        // a direct import or when the module was disabled.
        $this->insertMissingStatuses("SELECT $itemSetId AS `id` UNION $itemsSql UNION $mediaSql");

        $this->recomputeItemSets([$itemSetId]);
        $this->recomputeItems($itemsSql);
        $this->recomputeMediaSet($mediaSql);
    }

    /**
     * Recompute an item and its media.
     */
    public function recomputeItem(int $itemId): void
    {
        $this->insertMissingStatuses(
            <<<SQL
            SELECT $itemId AS `id`
            UNION SELECT `id` FROM `media` WHERE `item_id` = $itemId
            SQL
        );
        $this->recomputeItems([$itemId]);
        $this->recomputeMediaOfItems([$itemId]);
    }

    /**
     * Recompute a single media.
     */
    public function recomputeMedia(int $mediaId): void
    {
        $this->insertMissingStatuses("SELECT $mediaId AS `id`");
        $this->recomputeMediaSet([$mediaId]);
    }

    /**
     * @param int[]|string|null $ids A sql selecting the ids, or null for all.
     */
    protected function recomputeItemSets($ids): void
    {
        $this->trackRecomputedIds($ids);
        // Item sets have no parent, so the effective value equals the set one,
        // for the level and the embargo, whatever the cascade setting.
        $where = $this->whereIds('access_status.id', $ids)
            . ' AND `resource`.`resource_type` = "Omeka\\\\Entity\\\\ItemSet"';
        $this->connection->executeStatement(
            <<<SQL
            UPDATE `access_status`
            JOIN `resource` ON `resource`.`id` = `access_status`.`id`
            SET `access_status`.`level` = `access_status`.`level_set`,
                `access_status`.`embargo_start` = `access_status`.`embargo_start_set`,
                `access_status`.`embargo_end` = `access_status`.`embargo_end_set`
            WHERE $where
            SQL
        );
    }

    /**
     * @param int[]|string|null $ids A sql selecting the ids, or null for all.
     */
    protected function recomputeItems($ids): void
    {
        $this->trackRecomputedIds($ids);
        $setRank = sprintf(self::RANK, '`access_status`.`level_set`');
        $setsRank = sprintf(self::RANK, '`a_set`.`level_set`');
        $where = $this->whereIds('access_status.id', $ids)
            . ' AND `resource`.`resource_type` = "Omeka\\\\Entity\\\\Item"';

        if ($this->isMysql()) {
            // MySQL forbids reading the updated table in a subquery (error
            // 1093), so pre-aggregate the item sets ranks in a derived table
            // (its GROUP BY forces the materialization MySQL will not do).
            $parentWhere = $this->whereIds('iis.item_id', $ids);
            $unrank = sprintf(self::UNRANK, "GREATEST($setRank, COALESCE(`parent`.`rank_set`, 1))");
            $this->connection->executeStatement(
                <<<SQL
                UPDATE `access_status`
                JOIN `resource` ON `resource`.`id` = `access_status`.`id`
                LEFT JOIN (
                    SELECT `iis`.`item_id` AS `id`, MAX($setsRank) AS `rank_set`
                    FROM `item_item_set` `iis`
                    JOIN `access_status` `a_set` ON `a_set`.`id` = `iis`.`item_set_id`
                    WHERE $parentWhere
                    GROUP BY `iis`.`item_id`
                ) `parent` ON `parent`.`id` = `access_status`.`id`
                SET `access_status`.`level` = $unrank
                WHERE $where
                SQL
            );
        } else {
            // Standard engines (MariaDB, etc.): a correlated subquery on the
            // updated table, concise and scoped to the updated rows.
            $unrank = sprintf(self::UNRANK, "GREATEST($setRank, COALESCE((
                    SELECT MAX($setsRank)
                    FROM `item_item_set` `iis`
                    JOIN `access_status` `a_set` ON `a_set`.`id` = `iis`.`item_set_id`
                    WHERE `iis`.`item_id` = `access_status`.`id`
                ), 1))");
            $this->connection->executeStatement(
                <<<SQL
                UPDATE `access_status`
                JOIN `resource` ON `resource`.`id` = `access_status`.`id`
                SET `access_status`.`level` = $unrank
                WHERE $where
                SQL
            );
        }

        $this->recomputeItemsEmbargo($ids);
    }

    /**
     * @param int[]|string|null $ids
     */
    protected function recomputeItemsEmbargo($ids): void
    {
        $where = $this->whereIds('access_status.id', $ids)
            . ' AND `resource`.`resource_type` = "Omeka\\\\Entity\\\\Item"';

        if (!$this->embargoCascade) {
            $this->connection->executeStatement(
                <<<SQL
                UPDATE `access_status`
                JOIN `resource` ON `resource`.`id` = `access_status`.`id`
                SET `access_status`.`embargo_start` = `access_status`.`embargo_start_set`,
                    `access_status`.`embargo_end` = `access_status`.`embargo_end_set`
                WHERE $where
                SQL
            );
            return;
        }

        // Widest window: earliest set start, latest set end along the chain.
        if ($this->isMysql()) {
            // MySQL (error 1093): pre-aggregate the widest window per item in a
            // derived table instead of a subquery on the updated table.
            $parentWhere = $this->whereIds('iis.item_id', $ids);
            $this->connection->executeStatement(
                <<<SQL
                UPDATE `access_status`
                JOIN `resource` ON `resource`.`id` = `access_status`.`id`
                LEFT JOIN (
                    SELECT `iis`.`item_id` AS `id`,
                        MIN(`a_set`.`embargo_start_set`) AS `emin`,
                        MAX(`a_set`.`embargo_end_set`) AS `emax`
                    FROM `item_item_set` `iis`
                    JOIN `access_status` `a_set` ON `a_set`.`id` = `iis`.`item_set_id`
                    WHERE $parentWhere
                    GROUP BY `iis`.`item_id`
                ) `parent` ON `parent`.`id` = `access_status`.`id`
                SET `access_status`.`embargo_start` = LEAST(
                        COALESCE(`access_status`.`embargo_start_set`, `parent`.`emin`),
                        COALESCE(`parent`.`emin`, `access_status`.`embargo_start_set`)
                    ),
                    `access_status`.`embargo_end` = GREATEST(
                        COALESCE(`access_status`.`embargo_end_set`, `parent`.`emax`),
                        COALESCE(`parent`.`emax`, `access_status`.`embargo_end_set`)
                    )
                WHERE $where
                SQL
            );
            return;
        }

        // Standard engines (MariaDB, etc.): correlated subqueries on the chain.
        $this->connection->executeStatement(
            <<<SQL
            UPDATE `access_status`
            JOIN `resource` ON `resource`.`id` = `access_status`.`id`
            SET `access_status`.`embargo_start` = LEAST(
                    COALESCE(`access_status`.`embargo_start_set`, (
                        SELECT MIN(`a_set`.`embargo_start_set`)
                        FROM `item_item_set` `iis`
                        JOIN `access_status` `a_set` ON `a_set`.`id` = `iis`.`item_set_id`
                        WHERE `iis`.`item_id` = `access_status`.`id`
                    )),
                    COALESCE((
                        SELECT MIN(`a_set`.`embargo_start_set`)
                        FROM `item_item_set` `iis`
                        JOIN `access_status` `a_set` ON `a_set`.`id` = `iis`.`item_set_id`
                        WHERE `iis`.`item_id` = `access_status`.`id`
                    ), `access_status`.`embargo_start_set`)
                ),
                `access_status`.`embargo_end` = GREATEST(
                    COALESCE(`access_status`.`embargo_end_set`, (
                        SELECT MAX(`a_set`.`embargo_end_set`)
                        FROM `item_item_set` `iis`
                        JOIN `access_status` `a_set` ON `a_set`.`id` = `iis`.`item_set_id`
                        WHERE `iis`.`item_id` = `access_status`.`id`
                    )),
                    COALESCE((
                        SELECT MAX(`a_set`.`embargo_end_set`)
                        FROM `item_item_set` `iis`
                        JOIN `access_status` `a_set` ON `a_set`.`id` = `iis`.`item_set_id`
                        WHERE `iis`.`item_id` = `access_status`.`id`
                    ), `access_status`.`embargo_end_set`)
                )
            WHERE $where
            SQL
        );
    }

    /**
     * @param int[]|string|null $ids A sql selecting the ids, or null for all.
     */
    protected function recomputeMediaSet($ids): void
    {
        $this->trackRecomputedIds($ids);
        $mediaRank = sprintf(self::RANK, '`access_status`.`level_set`');
        $itemRank = sprintf(self::RANK, '`a_item`.`level`');
        $unrank = sprintf(self::UNRANK, "GREATEST($mediaRank, COALESCE($itemRank, 1))");
        $where = $this->whereIds('access_status.id', $ids);

        $this->connection->executeStatement(
            <<<SQL
            UPDATE `access_status`
            JOIN `media` ON `media`.`id` = `access_status`.`id`
            LEFT JOIN `access_status` `a_item` ON `a_item`.`id` = `media`.`item_id`
            SET `access_status`.`level` = $unrank
            WHERE $where
            SQL
        );

        $this->recomputeMediaEmbargo($ids);
    }

    /**
     * Recompute the media of the given items (targeted subtree).
     *
     * @param int[] $itemIds
     */
    protected function recomputeMediaOfItems(array $itemIds): void
    {
        $mediaIds = $this->connection
            ->executeQuery(
                'SELECT id FROM media WHERE item_id IN (:ids)',
                ['ids' => $itemIds],
                ['ids' => Connection::PARAM_INT_ARRAY]
            )
            ->fetchFirstColumn();
        $mediaIds = array_map('intval', $mediaIds);
        $this->recomputeMediaSet($mediaIds ?: [0]);
    }

    /**
     * @param int[]|string|null $ids
     */
    protected function recomputeMediaEmbargo($ids): void
    {
        $where = $this->whereIds('access_status.id', $ids);

        if (!$this->embargoCascade) {
            $this->connection->executeStatement(
                <<<SQL
                UPDATE `access_status`
                JOIN `media` ON `media`.`id` = `access_status`.`id`
                SET `access_status`.`embargo_start` = `access_status`.`embargo_start_set`,
                    `access_status`.`embargo_end` = `access_status`.`embargo_end_set`
                WHERE $where
                SQL
            );
            return;
        }

        // Widest window between the media set embargo and the parent item
        // effective embargo (already materialized).
        $this->connection->executeStatement(
            <<<SQL
            UPDATE `access_status`
            JOIN `media` ON `media`.`id` = `access_status`.`id`
            LEFT JOIN `access_status` `a_item` ON `a_item`.`id` = `media`.`item_id`
            SET `access_status`.`embargo_start` = LEAST(
                    COALESCE(`access_status`.`embargo_start_set`, `a_item`.`embargo_start`),
                    COALESCE(`a_item`.`embargo_start`, `access_status`.`embargo_start_set`)
                ),
                `access_status`.`embargo_end` = GREATEST(
                    COALESCE(`access_status`.`embargo_end_set`, `a_item`.`embargo_end`),
                    COALESCE(`a_item`.`embargo_end`, `access_status`.`embargo_end_set`)
                )
            WHERE $where
            SQL
        );
    }

    /**
     * @param int[]|string|null $ids A sql selecting the ids, or null for all.
     */
    protected function trackRecomputedIds($ids): void
    {
        // A big subtree is notified as all resources, to keep a small event.
        if (is_string($ids)) {
            $ids = $this->connection->fetchFirstColumn("SELECT `ids`.`id` FROM ($ids) `ids` LIMIT " . (self::MAX_NOTIFIED_IDS + 1));
            if (count($ids) > self::MAX_NOTIFIED_IDS) {
                $ids = null;
            }
        }
        if ($ids === null) {
            $this->recomputedIds = null;
        } elseif ($this->recomputedIds !== null) {
            $this->recomputedIds = array_merge($this->recomputedIds, array_filter(array_map('intval', $ids)));
        }
    }

    /**
     * Check if the database server is mysql.
     *
     * No version of mysql supports update with subquery that reads the updated
     * table (error 1093, because mysql does not materialize sub-query). MariaDB
     * and any other standard engine keep the concise correlated subquery.
     */
    protected function isMysql(): bool
    {
        if ($this->isMysql === null) {
            $version = (string) $this->connection->executeQuery('SELECT VERSION()')->fetchOne();
            // TODO  Connection::getServerVersion() is private in current dbal 2.13; mysql does not write its name in version; doctrine getDatabasePlatform()->getName() returns mysql for mariadb.
            $this->isMysql = stripos($version, 'mariadb') === false;
        }
        return $this->isMysql;
    }

    /**
     * Build a WHERE fragment scoping to a list of ids or to a sql selecting
     * them, or always-true for a full pass.
     *
     * @param int[]|string|null $ids
     */
    protected function whereIds(string $column, $ids): string
    {
        if ($ids === null) {
            return '1 = 1';
        }
        // The derived table is materialized by mysql (see isMysql()).
        if (is_string($ids)) {
            return sprintf('%s IN (SELECT `scope`.`id` FROM (%s) `scope`)', $column, $ids);
        }
        $ids = array_values(array_unique(array_map('intval', $ids))) ?: [0];
        return sprintf('%s IN (%s)', $column, implode(', ', $ids));
    }
}
