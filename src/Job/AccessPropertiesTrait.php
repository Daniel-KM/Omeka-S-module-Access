<?php declare(strict_types=1);

namespace Access\Job;

use Access\Api\Representation\AccessStatusRepresentation;
use Common\Stdlib\PsrMessage;

trait AccessPropertiesTrait
{
    /**
     * @var \Omeka\Api\Manager
     */
    protected $api;

    /**
     * @var \Omeka\Mvc\Controller\Plugin\Logger
     */
    protected $logger;

    /**
     * @var bool
     */
    protected $hasNumericDataTypes;

    /**
     * @var bool
     */
    protected $accessViaProperty;

    /**
     * @var string
     */
    protected $propertyLevel;

    /**
     * @var int
     */
    protected $propertyLevelId;

    /**
     * @var string
     */
    protected $propertyEmbargoStart;

    /**
     * @var int
     */
    protected $propertyEmbargoStartId;

    /**
     * @var string
     */
    protected $propertyEmbargoEnd;

    /**
     * @var int
     */
    protected $propertyEmbargoEndId;

    /**
     * For mode property / level, list the possible levels.
     *
     * @var array
     */
    protected $accessLevels;

    /**
     * @var string
     */
    protected $levelDataType;

    protected function prepareProperties(bool $useLogger = false): bool
    {
        $services = $this->getServiceLocator();
        $this->api = $services->get('Omeka\ApiManager');
        $settings = $services->get('Omeka\Settings');

        if (!$useLogger) {
            /** @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger */
            $messenger = $services->get('ControllerPluginManager')->get('messenger');
        }

        /** @var \Omeka\Module\Manager $moduleManager */
        $moduleManager = $services->get('Omeka\ModuleManager');
        $module = $moduleManager->getModule('NumericDataTypes');
        $this->hasNumericDataTypes = $module
            && $module->getState() === \Omeka\Module\Manager::STATE_ACTIVE;

        $this->accessViaProperty = (bool) $settings->get('access_property');

        $this->propertyLevel = $settings->get('access_property_level');
        $this->propertyEmbargoStart = $settings->get('access_property_embargo_start');
        $this->propertyEmbargoEnd = $settings->get('access_property_embargo_end');
        $this->accessLevels = $settings->get('access_property_levels', []);
        $this->levelDataType = $settings->get('access_property_level_datatype');

        $hasError = false;

        if ($this->propertyLevel) {
            $this->propertyLevelId = $this->api->search('properties', ['term' => $this->propertyLevel], ['returnScalar' => 'id'])->getContent();
            if ($this->propertyLevelId) {
                $this->propertyLevelId = (int) reset($this->propertyLevelId);
            } else {
                $hasError = true;
                $message = new PsrMessage(
                    'Property {property} for level does not exist.', // @translate
                    ['property' => $this->propertyLevel]
                );
                $useLogger ? $this->logger->err($message->getMessage(), $message->getContext()) : $messenger->addError($message);
            }
        } else {
            $hasError = true;
            $message = new PsrMessage(
                'Property to set access level is not defined.' // @translate
            );
            $useLogger ? $this->logger->err($message->getMessage()) : $messenger->addError($message);
        }

        if ($this->propertyEmbargoStart) {
            $this->propertyEmbargoStartId = $this->api->search('properties', ['term' => $this->propertyEmbargoStart], ['returnScalar' => 'id'])->getContent();
            if ($this->propertyEmbargoStartId) {
                $this->propertyEmbargoStartId = (int) reset($this->propertyEmbargoStartId);
            } else {
                $hasError = true;
                $message = new PsrMessage(
                    'Property {property} for embargo start does not exist.', // @translate
                    ['property' => $this->propertyEmbargoStart]
                );
                $useLogger ? $this->logger->err($message->getMessage(), $message->getContext()) : $messenger->addError($message);
            }
        } else {
            $hasError = true;
            $message = new PsrMessage(
                'Property to set embargo start is not defined.' // @translate
            );
            $useLogger ? $this->logger->err($message->getMessage()) : $messenger->addError($message);
        }

        if ($this->propertyEmbargoEnd) {
            $this->propertyEmbargoEndId = $this->api->search('properties', ['term' => $this->propertyEmbargoEnd], ['returnScalar' => 'id'])->getContent();
            if ($this->propertyEmbargoEndId) {
                $this->propertyEmbargoEndId = (int) reset($this->propertyEmbargoEndId);
            } else {
                $hasError = true;
                $message = new PsrMessage(
                    'Property {property} for embargo end does not exist.', // @translate
                    ['property' => $this->propertyEmbargoEnd]
                );
                $useLogger ? $this->logger->err($message->getMessage(), $message->getContext()) : $messenger->addError($message);
            }
        } else {
            $hasError = true;
            $message = new PsrMessage(
                'Property to set embargo end is not defined.' // @translate
            );
            $useLogger ? $this->logger->err($message->getMessage()) : $messenger->addError($message);
        }

        // This is not an error since default levels may be used, but this is a
        // sensitive job because it modifies values, so stop it.
        if (count(array_intersect_key($this->accessLevels, AccessStatusRepresentation::LEVELS)) !== 4) {
            $hasError = true;
            $message = new PsrMessage(
                'List of property levels is incomplete, missing {strings}.', // @translate
                ['strings' => implode(', ', array_diff_key(AccessStatusRepresentation::LEVELS, $this->accessLevels))]
            );
            $useLogger ? $this->logger->err($message->getMessage(), $message->getContext()) : $messenger->addError($message);
        } else {
            $this->accessLevels = array_intersect_key(array_replace(AccessStatusRepresentation::LEVELS, $this->accessLevels), AccessStatusRepresentation::LEVELS);
        }

        if (!$this->levelDataType) {
            try {
                // Try to search a specific type for level in existing values.
                // TODO Improve query to get first value that is not literal.
                $anyLevel = $this->api->read('values', ['property' => $this->propertyLevelId], [], ['responseContent' => 'resource'])->getContent();
                $this->levelDataType = $anyLevel->getType();
            } catch (\Throwable $e) {
                $this->levelDataType = 'literal';
            }
            $message = new PsrMessage(
                'The data type for property level is not set, so {data_type} will be used by default when it is not set in metadata.', // @translate
                ['data_type' => $this->levelDataType]
            );
            $useLogger ? $this->logger->warn($message->getMessage(), $message->getContext()) : $messenger->addWarning($message);
        }

        // Don't repeat messages.
        $this->accessViaProperty = $this->accessViaProperty
            && $this->propertyLevelId
            && $this->propertyEmbargoStartId
            && $this->propertyEmbargoEndId;

        return !$hasError;
    }

    /**
     * Copy the own access statuses into the property values.
     */
    protected function copyIndexIntoPropertyValues(): self
    {
        $quotedList = [];
        foreach ($this->accessLevels as $key => $value) {
            $quotedList[$key] = $this->connection->quote($value);
        }

        $intType = \Doctrine\DBAL\ParameterType::INTEGER;
        $strType = \Doctrine\DBAL\ParameterType::STRING;
        $timestampType = $this->hasNumericDataTypes ? 'numeric:timestamp' : 'literal';
        $intervalType = $this->hasNumericDataTypes ? 'numeric:interval' : 'literal';
        $isSingleProperty = $this->propertyEmbargoStartId === $this->propertyEmbargoEndId;

        // Each statement is executed separately: PDO emulated prepares does not
        // reliably bind named params across multiple statements in one call.

        $this->connection->transactional(function () use ($quotedList, $intType, $strType, $timestampType, $intervalType, $isSingleProperty) {
            // Remove all level and embargo values.
            $this->connection->executeStatement(
                <<<SQL
                DELETE `value`
                FROM `value`
                JOIN `resource` ON `resource`.`id` = `value`.`resource_id`
                JOIN `access_status` ON `access_status`.`id` = `value`.`resource_id`
                WHERE `value`.`property_id` IN (:property_level, :property_embargo_start, :property_embargo_end)
                SQL,
                [
                    'property_level' => $this->propertyLevelId,
                    'property_embargo_start' => $this->propertyEmbargoStartId,
                    'property_embargo_end' => $this->propertyEmbargoEndId,
                ],
                [
                    'property_level' => $intType,
                    'property_embargo_start' => $intType,
                    'property_embargo_end' => $intType,
                ]
            );

            // The values are rewritten without type "edtf", so remove the index
            // of module DataTypeEdtf too, even inactive.
            $tables = $this->hasNumericDataTypes ? ['numeric_data_types_timestamp', 'numeric_data_types_interval'] : [];
            if ($this->connection->fetchOne("SHOW TABLES LIKE 'data_type_edtf'")) {
                $tables[] = 'data_type_edtf';
            }
            foreach ($tables as $table) {
                $this->connection->executeStatement(
                    <<<SQL
                    DELETE `$table`
                    FROM `$table`
                    JOIN `access_status` ON `access_status`.`id` = `$table`.`resource_id`
                    WHERE `$table`.`property_id` IN (:property_embargo_start, :property_embargo_end)
                    SQL,
                    [
                        'property_embargo_start' => $this->propertyEmbargoStartId,
                        'property_embargo_end' => $this->propertyEmbargoEndId,
                    ],
                    [
                        'property_embargo_start' => $intType,
                        'property_embargo_end' => $intType,
                    ]
                );
            }

            // Set all levels.
            $this->connection->executeStatement(
                <<<SQL
                INSERT INTO `value` (`resource_id`, `property_id`, `type`, `value`, `is_public`)
                SELECT
                    `access_status`.`id`,
                    :property_level,
                    :level_type,
                    CASE `access_status`.`level_set`
                        WHEN "free" THEN {$quotedList['free']}
                        WHEN "reserved" THEN {$quotedList['reserved']}
                        WHEN "protected" THEN {$quotedList['protected']}
                        WHEN "forbidden" THEN {$quotedList['forbidden']}
                        ELSE {$quotedList['free']}
                    END,
                    1
                FROM `access_status`
                SQL,
                [
                    'property_level' => $this->propertyLevelId,
                    'level_type' => $this->levelDataType,
                ],
                [
                    'property_level' => $intType,
                    'level_type' => $strType,
                ]
            );

            $start = $this->embargoDateSql('`access_status`.`embargo_start_set`');
            $end = $this->embargoDateSql('`access_status`.`embargo_end_set`');

            if ($isSingleProperty) {
                // A single value: "start/end", "start/.." or the end alone.
                $this->connection->executeStatement(
                    <<<SQL
                    INSERT INTO `value` (`resource_id`, `property_id`, `type`, `value`, `is_public`)
                    SELECT
                        `access_status`.`id`,
                        :property_embargo,
                        CASE
                            WHEN `access_status`.`embargo_start_set` IS NULL THEN :timestamp_type
                            WHEN `access_status`.`embargo_end_set` IS NULL THEN 'literal'
                            ELSE :interval_type
                        END,
                        CASE
                            WHEN `access_status`.`embargo_start_set` IS NULL THEN $end
                            WHEN `access_status`.`embargo_end_set` IS NULL THEN CONCAT($start, '/..')
                            ELSE CONCAT($start, '/', $end)
                        END,
                        1
                    FROM `access_status`
                    WHERE `access_status`.`embargo_start_set` IS NOT NULL
                        OR `access_status`.`embargo_end_set` IS NOT NULL
                    SQL,
                    [
                        'property_embargo' => $this->propertyEmbargoEndId,
                        'timestamp_type' => $timestampType,
                        'interval_type' => $intervalType,
                    ],
                    [
                        'property_embargo' => $intType,
                        'timestamp_type' => $strType,
                        'interval_type' => $strType,
                    ]
                );
                if ($this->hasNumericDataTypes) {
                    $this->connection->executeStatement(
                        <<<SQL
                        INSERT INTO `numeric_data_types_timestamp` (`resource_id`, `property_id`, `value`)
                        SELECT `access_status`.`id`, :property_embargo, UNIX_TIMESTAMP(`access_status`.`embargo_end_set`)
                        FROM `access_status`
                        WHERE `access_status`.`embargo_start_set` IS NULL
                            AND UNIX_TIMESTAMP(`access_status`.`embargo_end_set`) IS NOT NULL
                        SQL,
                        ['property_embargo' => $this->propertyEmbargoEndId],
                        ['property_embargo' => $intType]
                    );
                    $this->connection->executeStatement(
                        <<<SQL
                        INSERT INTO `numeric_data_types_interval` (`resource_id`, `property_id`, `value`, `value2`)
                        SELECT `access_status`.`id`, :property_embargo,
                            UNIX_TIMESTAMP(`access_status`.`embargo_start_set`),
                            UNIX_TIMESTAMP(`access_status`.`embargo_end_set`)
                        FROM `access_status`
                        WHERE UNIX_TIMESTAMP(`access_status`.`embargo_start_set`) IS NOT NULL
                            AND UNIX_TIMESTAMP(`access_status`.`embargo_end_set`) IS NOT NULL
                        SQL,
                        ['property_embargo' => $this->propertyEmbargoEndId],
                        ['property_embargo' => $intType]
                    );
                }
                return;
            }

            foreach ([
                [$this->propertyEmbargoStartId, '`access_status`.`embargo_start_set`', $start],
                [$this->propertyEmbargoEndId, '`access_status`.`embargo_end_set`', $end],
            ] as [$propertyId, $column, $date]) {
                $this->connection->executeStatement(
                    <<<SQL
                    INSERT INTO `value` (`resource_id`, `property_id`, `type`, `value`, `is_public`)
                    SELECT `access_status`.`id`, :property_embargo, :timestamp_type, $date, 1
                    FROM `access_status`
                    WHERE $column IS NOT NULL
                    SQL,
                    [
                        'property_embargo' => $propertyId,
                        'timestamp_type' => $timestampType,
                    ],
                    [
                        'property_embargo' => $intType,
                        'timestamp_type' => $strType,
                    ]
                );
                if ($this->hasNumericDataTypes) {
                    $this->connection->executeStatement(
                        <<<SQL
                        INSERT INTO `numeric_data_types_timestamp` (`resource_id`, `property_id`, `value`)
                        SELECT `access_status`.`id`, :property_embargo, UNIX_TIMESTAMP($column)
                        FROM `access_status`
                        WHERE UNIX_TIMESTAMP($column) IS NOT NULL
                        SQL,
                        ['property_embargo' => $propertyId],
                        ['property_embargo' => $intType]
                    );
                }
            }
        });

        return $this;
    }

    /**
     * Build the sql expression of an embargo date as an iso value.
     *
     * Partial dates stored in datetime columns ("2070-00-00") are reduced to
     * the year or the year-month.
     */
    protected function embargoDateSql(string $column): string
    {
        return "CASE
            WHEN MONTH($column) = 0 THEN CAST(YEAR($column) AS CHAR)
            WHEN DAYOFMONTH($column) = 0 THEN DATE_FORMAT($column, '%Y-%m')
            WHEN TIME($column) = '00:00:00' THEN DATE_FORMAT($column, '%Y-%m-%d')
            ELSE DATE_FORMAT($column, '%Y-%m-%dT%H:%i:%s')
        END";
    }
}
