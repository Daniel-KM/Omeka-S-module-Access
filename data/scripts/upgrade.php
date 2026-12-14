<?php declare(strict_types=1);

namespace Access;

use Common\Stdlib\PsrMessage;

/**
 * @var Module $this
 * @var \Laminas\ServiceManager\ServiceLocatorInterface $services
 * @var string $newVersion
 * @var string $oldVersion
 *
 * @var \Omeka\Api\Manager $api
 * @var \Omeka\View\Helper\Url $url
 * @var \Laminas\Log\Logger $logger
 * @var \Omeka\Settings\Settings $settings
 * @var \Laminas\I18n\View\Helper\Translate $translate
 * @var \Doctrine\DBAL\Connection $connection
 * @var \Laminas\Mvc\I18n\Translator $translator
 * @var \Doctrine\ORM\EntityManager $entityManager
 * @var \Omeka\Settings\SiteSettings $siteSettings
 * @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger
 */
$plugins = $services->get('ControllerPluginManager');
$helpers = $services->get('ViewHelperManager');
$url = $helpers->get('url');
$api = $plugins->get('api');
$logger = $services->get('Omeka\Logger');
$settings = $services->get('Omeka\Settings');
$translate = $plugins->get('translate');
$translator = $services->get('MvcTranslator');
$connection = $services->get('Omeka\Connection');
$messenger = $plugins->get('messenger');
$siteSettings = $services->get('Omeka\Settings\Site');
$entityManager = $services->get('Omeka\EntityManager');

$config = $services->get('Config');
$configLocal = require dirname(__DIR__, 2) . '/config/module.config.php';

if (!method_exists($this, 'checkModuleActiveVersion') || !$this->checkModuleActiveVersion('Common', '3.4.98')) {
    $message = new \Omeka\Stdlib\Message(
        $translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
        'Common', '3.4.98'
    );
    $messenger->addError($message);
    throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
}

/**
 * Dispatch a background job during module upgrade.
 *
 * The module state handling (temporarily activating the module so the spawned
 * process can bootstrap it, then restoring its state) is centralized in the
 * Common service; only the module-specific job files to load are provided.
 */
$upgradeJobDispatch = $services->get('Common\UpgradeJobDispatch');
$jobDir = dirname(__DIR__, 2) . '/src/Job/';
$dispatchJobDuringUpgrade = fn (string $jobClass, array $args = []): \Omeka\Entity\Job =>
    $upgradeJobDispatch($jobClass, $args, [
        $jobDir . 'AccessPropertiesTrait.php',
        $jobDir . substr(strrchr('\\' . $jobClass, '\\'), 1) . '.php',
    ]);

// Several versions require a rebuild of the access statuses, that is dispatched
// once at the end, so the jobs do not run concurrently on the same table.
$rebuildReasons = [];
// The "set" columns already hold the current statuses, so the property values
// are not read: they may lack the statuses copied from the item to its new
// medias before version 3.4.45, that would be reset to free.
$rebuildArgs = ['resync_properties' => false];

if (version_compare((string) $oldVersion, '3.4.19', '<')) {
    // Update vocabulary via sql.
    foreach ([
        'curation:dateStart' => 'curation:start',
        'curation:dateEnd' => 'curation:end',
    ] as $propertyOld => $propertyNew) {
        $propertyOld = $api->searchOne('properties', ['term' => $propertyOld])->getContent();
        $propertyNew = $api->searchOne('properties', ['term' => $propertyNew])->getContent();
        if ($propertyOld && $propertyNew) {
            // Remove the new property, it will be created below.
            $connection->executeStatement('UPDATE `value` SET `property_id` = :property_id_1 WHERE `property_id` = :property_id_2;', [
                'property_id_1' => $propertyOld->id(),
                'property_id_2' => $propertyNew->id(),
            ]);
            $connection->executeStatement('UPDATE `resource_template_property` SET `property_id` = :property_id_1 WHERE `property_id` = :property_id_2;', [
                'property_id_1' => $propertyOld->id(),
                'property_id_2' => $propertyNew->id(),
            ]);
            try {
                $connection->executeStatement('UPDATE `resource_template_property_data` SET `resource_template_property_id` = :property_id_1 WHERE `property_id` = :property_id_2;', [
                    'property_id_1' => $propertyOld->id(),
                    'property_id_2' => $propertyNew->id(),
                ]);
            } catch (\Throwable $e) {
                // Already done.
            }
            $connection->executeStatement('DELETE FROM `property` WHERE id = :property_id;', [
                'property_id' => $propertyNew->id(),
            ]);
        }
    }

    $sql = <<<'SQL'
        UPDATE `vocabulary`
        SET
            `comment` = 'Generic and common properties that are useful in Omeka for the curation of resources. The use of more common or more precise ontologies is recommended when it is possible.'
        WHERE `prefix` = 'curation'
        ;
        UPDATE `property`
        JOIN `vocabulary` on `vocabulary`.`id` = `property`.`vocabulary_id`
        SET
            `property`.`local_name` = 'start',
            `property`.`label` = 'Start',
            `property`.`comment` = 'A start related to the resource, for example the start of an embargo.'
        WHERE
            `vocabulary`.`prefix` = 'curation'
            AND `property`.`local_name` = 'dateStart'
        ;
        UPDATE `property`
        JOIN `vocabulary` on `vocabulary`.`id` = `property`.`vocabulary_id`
        SET
            `property`.`local_name` = 'end',
            `property`.`label` = 'End',
            `property`.`comment` = 'A end related to the resource, for example the end of an embargo.'
        WHERE
            `vocabulary`.`prefix` = 'curation'
            AND `property`.`local_name` = 'dateEnd'
        ;
        SQL;
    foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $sql) {
        $connection->executeStatement($sql);
    }

    // The properties were renamed or deleted via sql, but the entities loaded
    // above keep their old names, so the update of the vocabulary on install
    // would create the renamed properties again (duplicate entry).
    $propertyEntities = $entityManager->getUnitOfWork()->getIdentityMap()[\Omeka\Entity\Property::class] ?? [];
    foreach ($propertyEntities as $propertyEntity) {
        $connection->fetchOne('SELECT 1 FROM `property` WHERE `id` = ?', [$propertyEntity->getId()])
            ? $entityManager->refresh($propertyEntity)
            : $entityManager->detach($propertyEntity);
    }

    $levels = [
        'free' => 'free',
        'reserved' => 'reserved',
        'protected' => 'protected',
        'forbidden' => 'forbidden',
    ];
    $accessLevels = $settings->get('access_property_levels', []);
    $accessLevels = array_intersect_key(array_replace($levels, $accessLevels), $levels);
    $settings->set('access_property_levels', $accessLevels);

    $settings->set('access_modes', $settings->get('access_access_modes', []));
    $settings->delete('access_access_modes');
}

if (version_compare((string) $oldVersion, '3.4.21', '<')) {
    $sql = <<<'SQL'
        ALTER TABLE `access_request`
            ADD `name` VARCHAR(190) DEFAULT NULL AFTER `end`,
            ADD `message` LONGTEXT DEFAULT NULL AFTER `name`,
            ADD `fields` LONGTEXT DEFAULT NULL COMMENT '(DC2Type:json_array)' AFTER `message`
        ;
        SQL;
    $connection->executeStatement($sql);

    $messageUserUpdated = $settings->get('access_message_user_request_updated') ?: $configLocal['access']['settings']['access_message_user_request_accepted'];
    $settings->delete('access_message_user_request_updated');
    $settings->set('access_message_user_request_accepted', $messageUserUpdated);
    $settings->set('access_message_user_request_rejected', $configLocal['access']['settings']['access_message_user_request_rejected']);
    $settings->set('access_message_visitor_subject', $configLocal['access']['settings']['access_message_visitor_subject']);
    $settings->set('access_message_visitor_request_created', $configLocal['access']['settings']['access_message_visitor_request_created']);
    $settings->set('access_message_visitor_request_accepted', $configLocal['access']['settings']['access_message_visitor_request_accepted']);
    $settings->set('access_message_visitor_request_rejected', $configLocal['access']['settings']['access_message_visitor_request_rejected']);

    $message = new PsrMessage(
        'It is now possible to add a page block to request an access.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'New messages were added to make a distinction between user/visitor and accepted/rejected. Check main settings to adapt them.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare((string) $oldVersion, '3.4.22', '<')) {
    // Fix for upgrade of 3.4.21.
    $settings->set('access_message_user_request_accepted', $settings->get('access_message_user_request_accepted') ?: $configLocal['access']['settings']['access_message_user_request_accepted']);
    $settings->set('access_message_user_request_rejected', $settings->get('access_message_user_request_rejected') ?: $configLocal['access']['settings']['access_message_user_request_rejected']);
    $settings->set('access_message_visitor_subject', $settings->get('access_message_visitor_subject') ?: $configLocal['access']['settings']['access_message_visitor_subject']);
    $settings->set('access_message_visitor_request_created', $settings->get('access_message_visitor_request_created') ?: $configLocal['access']['settings']['access_message_visitor_request_created']);
    $settings->set('access_message_visitor_request_accepted', $settings->get('access_message_visitor_request_accepted') ?: $configLocal['access']['settings']['access_message_visitor_request_accepted']);
    $settings->set('access_message_visitor_request_rejected', $settings->get('access_message_visitor_request_rejected') ?: $configLocal['access']['settings']['access_message_visitor_request_rejected']);

    $message = new PsrMessage(
        'The module manages now http requests "Content Range" that allow to read files faster.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.25', '<')) {
    $accessModes = $settings->get('access_modes') ?: [];
    $newAccessModes = [
        'external' => 'auth_external',
        'cas' => 'auth_cas',
        'ldap' => 'auth_ldap',
        'sso' => 'auth_sso',
    ];
    foreach ($accessModes as &$accessMode) {
        if (isset($newAccessModes[$accessMode])) {
            $accessMode = $newAccessModes[$accessMode];
        }
    }
    unset($accessMode);
    $settings->set('access_modes', $accessModes);

    $message = new PsrMessage(
        'A new access mode allows to limit access to medias to users with a specific email via regex.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.27', '<')) {
    // Check themes that use "$heading" and templates in block.
    $logger = $services->get('Omeka\Logger');
    $pageRepository = $entityManager->getRepository(\Omeka\Entity\SitePage::class);

    $viewHelpers = $services->get('ViewHelperManager');
    $escape = $viewHelpers->get('escapeHtml');
    $hasBlockPlus = $this->isModuleActive('BlockPlus');

    $pagesUpdated = [];
    $pagesUpdated2 = [];
    foreach ($pageRepository->findAll() as $page) {
        $pageSlug = $page->getSlug();
        $siteSlug = $page->getSite()->getSlug();
        $position = 0;
        foreach ($page->getBlocks() as $block) {
            $block->setPosition(++$position);
            $layout = $block->getLayout();
            if ($layout !== 'accessRequest') {
                continue;
            }
            $data = $block->getData() ?: [];

            $heading = $data['heading'] ?? '';
            if (strlen($heading)) {
                $b = new \Omeka\Entity\SitePageBlock();
                $b->setPage($page);
                $b->setPosition(++$position);
                if ($hasBlockPlus) {
                    $b->setLayout('heading');
                    $b->setData([
                        'text' => $heading,
                        'level' => 2,
                    ]);
                } else {
                    $b->setLayout('html');
                    $b->setData([
                        'html' => '<h2>' . $escape($heading) . '</h2>',
                    ]);
                }
                $entityManager->persist($b);
                $block->setPosition(++$position);
                $pagesUpdated[$siteSlug][$pageSlug] = $pageSlug;
            }
            unset($data['heading']);

            $template = $data['template'] ?? '';
            $layoutData = $block->getLayoutData() ?? [];
            $existingTemplateName = $layoutData['template_name'] ?? null;
            $templateName = pathinfo($template, PATHINFO_FILENAME);
            $templateCheck = 'sso-login-link';
            if ($templateName
                && $templateName !== $templateCheck
                && (!$existingTemplateName || $existingTemplateName === $templateCheck)
            ) {
                $layoutData['template_name'] = $templateName;
                $pagesUpdated2[$siteSlug][$pageSlug] = $pageSlug;
            }
            unset($data['template']);

            $block->setData($data);
            $block->setLayoutData($layoutData);
        }
    }

    $entityManager->flush();

    if ($pagesUpdated) {
        $result = array_map('array_values', $pagesUpdated);
        $message = new PsrMessage(
            'The settings "heading" was removed from block Access request. New blocks "Heading" or "Html" were prepended to all blocks that had a filled heading. You may check pages for styles: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }

    if ($pagesUpdated2) {
        $result = array_map('array_values', $pagesUpdated2);
        $message = new PsrMessage(
            'The setting "template" was moved to the new block layout settings available since Omeka S v4.1. You may check pages for styles: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());

        $message = new PsrMessage(
            'The template files for the block Access request should be moved from "view/common/block-layout" to "view/common/block-template" in your themes. You may check your themes for pages: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addError($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }

    // Update existing ip reserved.
    $this->prepareIpItemSets();
    $settings->delete('access_ip_reserved');

    $message = new PsrMessage(
        'It is now possible to define accesses by sso idps and item sets.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'It is now possible to define excluded item sets for accesses by ip and sso idp.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.31', '<')) {
    $message = new PsrMessage(
        'When no time is set to an date of end of embargo, the check is now done against 23:59:59 and no more 00:00:00.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare((string) $oldVersion, '3.4.32', '<')) {
    // New default property.
    if (!$settings->get('access_property') || !$settings->get('access_property_level')) {
        $settings->set('access_property_level', 'dcterms:accessRights');
    }
}

if (version_compare((string) $oldVersion, '3.4.35', '<')) {
    $sql = <<<'SQL'
        ALTER TABLE `access_status`
        ADD INDEX `IDX_898BF02E41CE64D3` (`embargo_start`),
        ADD INDEX `IDX_898BF02E197EE67A` (`embargo_end`);
        SQL;
    try {
        $connection->executeStatement($sql);
    } catch (\Throwable $e) {
        // Already done.
    }

    $settings->set('access_embargo_free', 'keep_keep');

    $message = new PsrMessage(
        'A new option allows to update the status level and to remove the embargo metadata when it ends. Default option is to keep them.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'A job is run once a day to update accesses when embargo ends.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.36', '<')) {
    // Migrate from access_embargo_free to the two new settings.
    // Only if the process is not already done.
    if (!$settings->get('access_embargo_ended_level')) {
        $accessEmbargoFree = $settings->get('access_embargo_free', 'free_keep');
        $parts = explode('_', $accessEmbargoFree);
        $modeLevel = $parts[0] ?? 'free';
        $modeDate = $parts[1] ?? 'keep';
        // Validate and set defaults if invalid.
        if (!in_array($modeLevel, ['free', 'under', 'keep'], true)) {
            $modeLevel = 'free';
        }
        if (!in_array($modeDate, ['clear', 'keep'], true)) {
            $modeDate = 'keep';
        }
        $settings->set('access_embargo_ended_level', $modeLevel);
        $settings->set('access_embargo_ended_date', $modeDate);
        $settings->delete('access_embargo_free');
    }

    $searchFields = $settings->get('advancedsearch_search_fields');
    if ($searchFields !== null) {
        $searchFields[] = 'common/advanced-search/access';
        $settings->set('advancedsearch_search_fields', $searchFields);
    }

    $message = new PsrMessage(
        'The three criteria to access a media are now fully independant: visibility of item and media should be public; access level should be free (or reserved for authorized users); resource should not be under embargo.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare((string) $oldVersion, '3.4.38', '<')) {
    // Detect protected types from existing .htaccess rule and save as setting.
    $htaccessPath = OMEKA_PATH . '/.htaccess';
    $htaccess = @file_get_contents($htaccessPath);
    $detectedTypes = [];
    $knownTypes = ['original', 'large', 'medium', 'square'];
    if ($htaccess !== false) {
        $marker = '# Module Access: protect files.';
        if (strpos($htaccess, $marker) !== false
            && preg_match('/' . preg_quote($marker, '/') . '\s*\n\s*RewriteRule\s+"\^files\/\(([^)]+)\)\//', $htaccess, $matches)
        ) {
            $detectedTypes = explode('|', $matches[1]);
        } else {
            // Legacy rules: grouped format files/(original|large)/ or individual files/original/.
            if (preg_match_all('/^\s*RewriteRule\s+.*files\/\(([^)]+)\).*\/access\/files\//m', $htaccess, $matches)) {
                foreach ($matches[1] as $group) {
                    $detectedTypes = array_merge($detectedTypes, explode('|', $group));
                }
            }
            if (preg_match_all('/^\s*RewriteRule\s+["\^]*files\/(' . implode('|', $knownTypes) . ')\/.*\/access\/files\//m', $htaccess, $matches)) {
                $detectedTypes = array_merge($detectedTypes, $matches[1]);
            }
            $detectedTypes = array_values(array_unique(array_intersect($detectedTypes, $knownTypes)));
        }
    }
    if (empty($detectedTypes)) {
        $detectedTypes = ['original', 'large'];
    }
    $settings->set('access_htaccess_types', $detectedTypes);
    if (strpos($htaccess, $marker) !== false) {
        $message = new PsrMessage(
            'The .htaccess rule is managed by the module and protects file types: {types}.', // @translate
            ['types' => implode(', ', $detectedTypes)]
        );
        $messenger->addSuccess($message);
    } elseif ($htaccess !== false && preg_match('/RewriteRule.*\/access\/files\//', $htaccess)) {
        $message = new PsrMessage(
            'A legacy .htaccess rule was detected for file types: {types}. It is recommended to open the module configuration form and save it to convert the rule to the managed format.', // @translate
            ['types' => implode(', ', $detectedTypes)]
        );
        $messenger->addWarning($message);
    } else {
        $message = new PsrMessage(
            'The .htaccess rule is not yet set. Open the module configuration form to manage it. Default file types: {types}.', // @translate
            ['types' => implode(', ', $detectedTypes)]
        );
        $messenger->addWarning($message);
    }
}

if (version_compare((string) $oldVersion, '3.4.39', '<')) {
    // The old Statistics module (before the split into Statistics + Analytics)
    // managed .htaccess rules. Since version 3.4.12, this part has moved to
    // module Analytics. Block upgrade if old Statistics is active.
    $moduleManager = $services->get('Omeka\ModuleManager');
    $statisticsModule = $moduleManager->getModule('Statistics');
    if ($statisticsModule
        && $statisticsModule->getState() === \Omeka\Module\Manager::STATE_ACTIVE
        && version_compare($statisticsModule->getIni('version') ?? '', '3.4.12', '<')
    ) {
        $message = new PsrMessage(
            'The module {module} should be upgraded to version {version} or later.', // @translate
            ['module' => 'Statistics', 'version' => '3.4.12']
        );
        throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $message->setTranslator($translator));
    }
}

if (version_compare((string) $oldVersion, '3.4.40', '<')) {
    // A bug in previous versions caused the daily embargo job to delete all
    // access property values (curation:access, start, end) without re-creating
    // them. The rebuild restores them first, then reads them.
    if ($settings->get('access_property')) {
        $rebuildArgs['copy_to_properties'] = true;
        $rebuildReasons[] = new PsrMessage(
            'A previous bug may have removed access property values. They are restored from the indexes.' // @translate
        );
    }
}

// Check for old module.
if (!empty($config['accessresource'])) {
    $message = new PsrMessage(
        'The key "accessresource" in the file config/local.config.php at the root of Omeka can be removed.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare($oldVersion, '3.4.41', '<')) {
    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        $siteSettings->set('access_placement', ['after/items', 'after/media', 'after/item_sets', 'browse/items', 'browse/item_sets']);
    }
}

if (version_compare($oldVersion, '3.4.42', '<')) {
    $message = new PsrMessage(
        'The module configuration now warns when a reverse proxy is detected but no trusted proxy is configured, when private/loopback IPs are listed in access rules, or when the current request IP matches a rule. Review the Access config page to check these warnings.' // @translate
    );
    $messenger->addWarning($message);

    $message = new PsrMessage(
        'A new sidebar allows to search quickly in access requests when individual mode is enabled.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'The access status of a resource is now displayed in the right sidebar of admin resource.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'A new authorization endpoint is available at url /access/authorize for external services to check access to a media. It can be used by any third party media or image server like Cantaloupe.' // @translate
    );
    $messenger->addSuccess($message);

    // The boolean option access_ip_proxy has been replaced by the presence of
    // entries in access_ip_proxy_trusted. A non-empty list enables the proxy
    // mode; an empty list disables it.
    $settings->delete('access_ip_proxy');

    $message = new PsrMessage(
        'Proxy header handling has been hardened against spoofing. The option "Use proxy to get client IP" has been replaced by "Trusted proxies", filled with the internal IPs of the reverse proxy. It enables proxy mode, so X-Forwarded-For and X-Real-IP are only honored when the request comes from a listed IP. Without it, every visitor is seen with REMOTE_ADDR.' // @translate
    );
    $messenger->addWarning($message);

    \Common\Stdlib\TrustedProxies::autoDetect($services);
}

if (version_compare($oldVersion, '3.4.44', '<')) {
    $message = new PsrMessage(
        'The status "protected" has been clarified: a "reserved" file is granted to global bypass modes, while a "protected" file requires an approved individual access request and no global bypass applies.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.45', '<')) {
    // Split the access status into an "own" level (the admin decision, before
    // inheritance) and an effective level (the materialized cascade item set >
    // item > media). The effective columns keep their names so every existing
    // reader (file gating, facets in Reference / Solr, custom SQL) keeps
    // working and now reads the cascaded value. The new "_set" columns hold the
    // admin decision and feed the recompute of the effective columns.
    $sql = <<<'SQL'
        ALTER TABLE `access_status`
            ADD COLUMN `level_set` VARCHAR(15) NOT NULL DEFAULT 'free' AFTER `level`,
            ADD COLUMN `embargo_start_set` DATETIME DEFAULT NULL AFTER `embargo_start`,
            ADD COLUMN `embargo_end_set` DATETIME DEFAULT NULL AFTER `embargo_end`
        SQL;
    // Don't catch every exception here: only a column already added (re-run of
    // a partial upgrade) is expected. Any other failure must stop the upgrade,
    // else the module is recorded as upgraded with an unusable table.
    $existingColumns = array_map('strtolower', array_keys($connection->getSchemaManager()->listTableColumns('access_status')));
    if (!in_array('level_set', $existingColumns)) {
        $connection->executeStatement($sql);
    }

    // The current level and embargo columns hold the admin decision, because no
    // runtime cascade existed before: copy them into the "own" columns.
    $connection->executeStatement(<<<'SQL'
        UPDATE `access_status`
        SET `level_set` = `level`,
            `embargo_start_set` = `embargo_start`,
            `embargo_end_set` = `embargo_end`
        SQL);

    // Embargo cascade is opt-in and independent of the level. Off by default:
    // an embargo stays per-resource unless the admin turns the cascade on.
    $settings->set('access_embargo_cascade', false);

    // Recompute the effective columns from the own columns and the item set /
    // item / media hierarchy. Dispatched as a background job because the
    // recompute walks the whole hierarchy and may be heavy on large bases.
    $message = new PsrMessage(
        'The process to check rights was simplified. Now, an access level set on an item set or an item now applies automatically to its items and medias, without any propagation step.' // @translate
    );
    $messenger->addSuccess($message);

    $rebuildReasons[] = new PsrMessage(
        'The access levels are applied to all resources, according to their item sets and items.' // @translate
    );

    $message = new PsrMessage(
        'The old "propagation mode" options have been removed: they are no longer needed. A new option "Cascade embargo dates" (off by default) makes an embargo set on an item set or an item apply to its items and medias too, like the access level. The embargo is still checked separately.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare((string) $oldVersion, '3.4.46', '<')) {
    // The ip and sso idp scope settings, previously stored as a "ip = ids" text
    // map, are now structured collections of rules with complete normalized
    // entry.

    // Text "ip = ids" map to rules keyed by source (no cidr range: a config
    // re-save recomputes it; exact ips still match meanwhile).
    $convertRules = function ($oldMap): array {
        $rules = [];
        foreach ((array) $oldMap as $source => $idsString) {
            $source = trim((string) $source);
            $ids = array_unique(array_filter(array_map(
                'intval',
                explode(' ', preg_replace('/[^\d-]/', ' ', (string) $idsString))
            )));
            $allow = array_values(array_filter($ids, fn ($v) => $v > 0));
            $forbid = array_values(array_map('abs', array_filter($ids, fn ($v) => $v < 0)));
            if ($source === '' && !$allow && !$forbid) {
                continue;
            }
            $rules[$source] = ['source' => $source, 'allow' => $allow, 'forbid' => $forbid];
        }
        return $rules;
    };

    // Prefer the resolved ip map (it carries the cidr range); fall back to the
    // text map for a base that never saved its config under a 3.4.x version.
    $ipRules = [];
    foreach ((array) $settings->get('access_ip_item_sets_by_ip', []) as $ip => $entry) {
        if (is_array($entry)) {
            $ipRules[(string) $ip] = ['source' => (string) $ip] + $entry;
        }
    }
    if (!$ipRules) {
        $ipRules = $convertRules($settings->get('access_ip_item_sets'));
    }
    $settings->set('access_ip_rules', $ipRules);

    // The idp map has no derived field, so either source is equivalent.
    $idpRules = [];
    foreach ((array) $settings->get('access_auth_sso_idp_item_sets_by_idp', []) as $idp => $entry) {
        if (is_array($entry)) {
            $idpRules[(string) $idp] = [
                'source' => (string) $idp,
                'allow' => array_values(array_map('intval', $entry['allow'] ?? [])),
                'forbid' => array_values(array_map('intval', $entry['forbid'] ?? [])),
            ];
        }
    }
    if (!$idpRules) {
        $idpRules = $convertRules($settings->get('access_auth_sso_idp_item_sets'));
    }
    $settings->set('access_auth_sso_idp_rules', $idpRules);

    $settings->delete('access_ip_item_sets');
    $settings->delete('access_auth_sso_idp_item_sets');
    $settings->delete('access_ip_item_sets_by_ip');
    $settings->delete('access_auth_sso_idp_item_sets_by_idp');

    $message = new PsrMessage(
        'The config form was improved.' // @translate
    );
    $messenger->addSuccess($message);

    // Some bases are recorded as upgraded to 3.4.45 but their access_status
    // table has no "_set" columns, so every read of an access status fails with
    // "Unknown column 'level_set'". Repair the schema here instead of relying
    // on the 3.4.45 block, that is skipped for them. Each column is added
    // separately: a base may miss only some of them.
    $columnsSet = [
        'level_set' => "ADD COLUMN `level_set` VARCHAR(15) NOT NULL DEFAULT 'free' AFTER `level`",
        'embargo_start_set' => 'ADD COLUMN `embargo_start_set` DATETIME DEFAULT NULL AFTER `embargo_start`',
        'embargo_end_set' => 'ADD COLUMN `embargo_end_set` DATETIME DEFAULT NULL AFTER `embargo_end`',
    ];
    $existingColumns = array_map('strtolower', array_keys($connection->getSchemaManager()->listTableColumns('access_status')));
    $missingColumns = array_diff(array_keys($columnsSet), $existingColumns);
    foreach ($missingColumns as $missingColumn) {
        $connection->executeStatement('ALTER TABLE `access_status` ' . $columnsSet[$missingColumn]);
    }

    if ($missingColumns) {
        // The level and embargo columns hold the admin decision on these bases,
        // since the cascade never ran: copy them into the "_set" columns.
        $connection->executeStatement(<<<'SQL'
            UPDATE `access_status`
            SET `level_set` = `level`,
                `embargo_start_set` = `embargo_start`,
                `embargo_end_set` = `embargo_end`
            SQL);

        $messenger->addWarning(new PsrMessage(
            'The table of access statuses was missing the columns holding the admin decision ({columns}), so access statuses were unreadable. They were added and filled from the current levels.', // @translate
            ['columns' => implode(', ', $missingColumns)]
        ));
    }

    // Users who passed through 3.4.45 on MySQL hit issue #3: the effective
    // access levels recompute (job AccessStatusRebuild) failed with error 1093
    // and the level/embargo columns kept their pre-3.4.45 values. The sql is
    // fixed since 3.4.46, so re-run the recompute once for them. Skip when
    // arriving from an older version, whose own 3.4.45 block already requires
    // the rebuild. Skip MariaDB too: its 3.4.45 recompute already succeeded
    // (1093 is a MySQL-only restriction). A repaired schema always needs the
    // recompute, whatever the database.
    $isMysql = stripos((string) $connection->executeQuery('SELECT VERSION()')->fetchOne(), 'mariadb') === false;
    if ($missingColumns
        || ($isMysql && version_compare((string) $oldVersion, '3.4.45', '>='))
    ) {
        $rebuildReasons[] = new PsrMessage(
            'The access levels of all resources are fixed, since they could not be computed on mysql.' // @translate
        );
    }
}

if (version_compare((string) $oldVersion, '3.4.48', '<')) {
    // Mode "guest" was split into "auth_any" (any authenticated user) and
    // "auth_guest" (guest roles only). Keep the previous behavior.
    $accessModes = $settings->get('access_modes') ?: [];
    if (in_array('guest', $accessModes, true)) {
        $accessModes = array_values(array_unique(array_merge(
            array_diff($accessModes, ['guest']),
            ['auth_guest']
        )));
        $settings->set('access_modes', $accessModes);
        $messenger->addWarning(new PsrMessage(
            'The access mode "guest" was renamed "auth_guest" (users with a guest role). A new mode "auth_any" gives access to any authenticated user.' // @translate
        ));
    }
}

if (version_compare((string) $oldVersion, '3.4.49', '<')) {
    // The ipv6 ranges were stored as binary strings, that cannot be stored in
    // json, so they are now hexadecimal; the sources are normalized too.
    require_once dirname(__DIR__, 2) . '/src/Stdlib/IpRange.php';
    $ipRules = [];
    $invalidSources = [];
    foreach ($settings->get('access_ip_rules') ?: [] as $source => $rule) {
        $source = trim((string) ($rule['source'] ?? $source));
        $range = \Access\Stdlib\IpRange::fromCidr($source);
        if (!$range) {
            $invalidSources[] = $source;
            continue;
        }
        $prefix = strpos($source, '/') === false ? '' : '/' . substr($source, strpos($source, '/') + 1);
        $source = \Access\Stdlib\IpRange::normalizeIp(strtok($source, '/')) . $prefix;
        $ipRules[$source] = ['source' => $source] + $range + [
            'allow' => array_values($rule['allow'] ?? []),
            'forbid' => array_values($rule['forbid'] ?? []),
        ];
    }
    $settings->set('access_ip_rules', $ipRules);
    if ($invalidSources) {
        $messenger->addWarning(new PsrMessage(
            'These ip rules were removed, because their source is not a valid ip or cidr range: {list}. Check the rules in the config of the module.', // @translate
            ['list' => implode(', ', $invalidSources)]
        ));
    }

    // The rebuild triggers the new event "access.status.updated" for all the
    // resources, so the other modules can update their data, for example the
    // visibility of the extracted text in module IIIF Search.
    $rebuildReasons[] = new PsrMessage(
        'The modules that follow the access statuses can update their data.' // @translate
    );
}

if (version_compare((string) $oldVersion, '3.4.50', '<')) {
    // The propagation was replaced by the cascade in version 3.4.45.
    $settings->delete('access_propagation_mode');
    $settings->delete('access_propagation_embargo');

    // The rebuild creates the missing statuses as free, so their resources
    // follow the level of their parents.
    $rebuildReasons[] = new PsrMessage(
        'The missing access statuses are created, so all resources follow the level of their item sets and items.' // @translate
    );
}

if (version_compare((string) $oldVersion, '3.4.52', '<')) {
    // Add the rule of the signed thumbnails and update the rule of the quick
    // script, that relays the remote files too. The current types are read
    // first, so the protection is never removed.
    $this->manageHtaccess();
    $htaccessTypes = $settings->get('access_htaccess_types') ?: [];
    if ($htaccessTypes) {
        $this->manageHtaccess($htaccessTypes);
    }

    // The vocabulary Curation has new properties and new comments.
    $updated = $this->getManageModuleAndResources()->updateVocabularies(__NAMESPACE__);
    if ($updated) {
        $messenger->addSuccess(new PsrMessage(
            'The vocabularies "{prefixes}" were updated.', // @translate
            ['prefixes' => implode('", "', $updated)]
        ));
    }

    // The module is not active during upgrade, so its wrapper is not set.
    if (!$services->get('Omeka\File\Store') instanceof \Omeka\File\Store\Local) {
        $messenger->addWarning(new PsrMessage(
            'The protected files of the remote stores (Amazon S3, Any Cloud, etc.) are now sent by the module. They are protected only if the store does not list its files publicly and if their url was not disclosed before. With the module Archive Repertory, the files should not keep their original names.' // @translate
        ));
        if (!ini_get('allow_url_fopen') && !function_exists('curl_init')) {
            $messenger->addError(new PsrMessage(
                'The php option "allow_url_fopen" or the php extension "curl" is required to send the protected files of a remote store, unless the store returns signed urls.' // @translate
            ));
        }
        // The classes of the module are not loaded during upgrade.
        require_once dirname(__DIR__, 2) . '/src/File/Store/RemoteStore.php';
        if (Module::hasGuessableRemoteFiles($services->get('Omeka\File\Store'), $services)) {
            $messenger->addError(new PsrMessage(
                'The files of the remote store are readable directly in the store by anybody who guesses their url, because they are not private and the module Archive Repertory keeps their original names: the reserved files are not protected. Set an expiration in the module Amazon S3 or Any Cloud to use private files and signed urls, or set Archive Repertory to hash the filenames.' // @translate
            ));
        }
    }

    // Repair the effects of the rebuilds of versions 3.4.45 to 3.4.51 in
    // property mode.
    $levelTerm = (string) $settings->get('access_property_level');
    $levelPropertyId = $settings->get('access_property') && strpos($levelTerm, ':')
        ? (int) $connection->executeQuery(
            'SELECT `property`.`id` FROM `property` JOIN `vocabulary` ON `vocabulary`.`id` = `property`.`vocabulary_id` WHERE `vocabulary`.`prefix` = ? AND `property`.`local_name` = ?',
            explode(':', $levelTerm, 2)
        )->fetchOne()
        : 0;

    // A label shared by "reserved" and "protected" was mapped to "protected"
    // by the rebuild, while the resource save maps it to "reserved".
    $labels = $settings->get('access_property_levels') ?: [];
    $sharedLabel = (string) ($labels['reserved'] ?? '');
    if ($sharedLabel !== '' && (string) ($labels['protected'] ?? '') === $sharedLabel) {
        $count = $levelPropertyId
            ? $connection->executeStatement(
                'UPDATE `access_status` SET `level_set` = ? WHERE `level_set` = ? AND `id` IN (SELECT `resource_id` FROM `value` WHERE `property_id` = ? AND `value` = ?)',
                ['reserved', 'protected', $levelPropertyId, $sharedLabel]
            )
            : 0;
        $labels['protected'] = 'protected';
        $settings->set('access_property_levels', $labels);
        $messenger->addWarning(new PsrMessage(
            'The levels "reserved" and "protected" had the same label "{label}", so {count} resources were set "protected" by a previous upgrade and were no longer granted to the global modes (ip, sso, guest). They are "reserved" again and the label of the level "protected" is now "protected": check it in the config.', // @translate
            ['label' => $sharedLabel, 'count' => $count]
        ));
        if ($count) {
            $rebuildReasons[] = new PsrMessage(
                'The resources set "protected" by mistake are "reserved" again.' // @translate
            );
        }
    }

    // Before version 3.4.45, the embargo of an item was copied to its new
    // medias, but not into their property values, so the rebuild removed it.
    // When the embargo is bypassed, it only reserves the free medias.
    if (!$settings->get('access_embargo_cascade')) {
        $andFree = $settings->get('access_embargo_bypass') ? "AND `status_media`.`level` = 'free'" : '';
        $mediaIds = $connection->executeQuery(
            <<<SQL
            SELECT `media`.`id`
            FROM `media`
            JOIN `access_status` `status_media` ON `status_media`.`id` = `media`.`id`
            JOIN `access_status` `status_item` ON `status_item`.`id` = `media`.`item_id`
            WHERE `status_item`.`embargo_end` > NOW()
                AND (`status_media`.`embargo_end` IS NULL OR `status_media`.`embargo_end` < `status_item`.`embargo_end`)
                $andFree
            ORDER BY `media`.`id`
            SQL
        )->fetchFirstColumn();
        if ($mediaIds) {
            $messenger->addWarning(new PsrMessage(
                '{count} medias are not under the embargo of their item, so their files may be available before its end (#{media_ids}). Before version 3.4.45, the embargo of an item was copied to its new medias. Enable the option "Cascade embargo dates" to apply the embargo of the items to their medias.', // @translate
                ['count' => count($mediaIds), 'media_ids' => implode(', #', array_slice($mediaIds, 0, 100))]
            ));
        }
    }

    // The next rebuild with the properties will replace the levels that do
    // not match the property values, for example the levels copied from an
    // item to its new medias before version 3.4.45.
    if ($levelPropertyId) {
        $valueToLevel = [];
        foreach ($labels as $level => $label) {
            $valueToLevel[(string) $label] ??= $level;
        }
        $rows = $connection->executeQuery(
            'SELECT `access_status`.`id`, `access_status`.`level_set`, `value`.`value` FROM `access_status` LEFT JOIN `value` ON `value`.`resource_id` = `access_status`.`id` AND `value`.`property_id` = ?',
            [$levelPropertyId]
        )->fetchAllAssociative();
        // A resource may have multiple values: one matching value is enough.
        $levelSets = [];
        $propertyLevels = [];
        foreach ($rows as $row) {
            $levelSets[$row['id']] = $row['level_set'];
            $propertyLevels[$row['id']][] = $valueToLevel[(string) $row['value']] ?? 'free';
        }
        $resourceIds = array_keys(array_filter(
            $levelSets,
            fn ($levelSet, $id) => !in_array($levelSet, $propertyLevels[$id], true),
            ARRAY_FILTER_USE_BOTH
        ));
        if ($resourceIds) {
            $messenger->addWarning(new PsrMessage(
                '{count} resources have an access level that does not match their access property (#{resource_ids}). The next rebuild of the access statuses from the properties will set the level of the property: check them first.', // @translate
                ['count' => count($resourceIds), 'resource_ids' => implode(', #', array_slice($resourceIds, 0, 100))]
            ));
        }
    }

    // The properties are unused without the property mode, so set the new
    // default; when the mode is enabled, the statuses are copied into it.
    if (!$settings->get('access_property')) {
        $settings->set('access_property_embargo_start', 'curation:embargo');
        $settings->set('access_property_embargo_end', 'curation:embargo');
    } elseif ($settings->get('access_property_embargo_start') !== 'curation:embargo'
        || $settings->get('access_property_embargo_end') !== 'curation:embargo'
    ) {
        $messenger->addWarning(new PsrMessage(
            'It is now recommended to use the dedicated property "curation:embargo" for the embargo.' // @translate
        ));
    }
}

if ($rebuildReasons) {
    $job = $dispatchJobDuringUpgrade(\Access\Job\AccessStatusRebuild::class, $rebuildArgs);
    $message = new PsrMessage(
        'A background job was started to rebuild the access statuses ({link}job #{job_id}{link_end}, {link_log}logs{link_end}).', // @translate
        [
            'link' => sprintf('<a href="%s">', htmlspecialchars($url('admin/id', ['controller' => 'job', 'id' => $job->getId()]))),
            'job_id' => $job->getId(),
            'link_end' => '</a>',
            'link_log' => class_exists('Log\Module', false)
                ? sprintf('<a href="%1$s">', htmlspecialchars($url('admin/default', ['controller' => 'log'], ['query' => ['job_id' => $job->getId()]])))
                : sprintf('<a href="%1$s" target="_blank" rel="noopener noreferrer">', htmlspecialchars($url('admin/id', ['controller' => 'job', 'action' => 'log', 'id' => $job->getId()]))),
        ]
    );
    $message->setEscapeHtml(false);
    $messenger->addSuccess($message);
    foreach ($rebuildReasons as $message) {
        $messenger->addSuccess($message);
    }
}

// Recommend SpamGuard on each upgrade: Access has no built-in spam engine, so
// anonymous access requests are unprotected without it.
$this->recommendSpamGuard();

// The trusted proxies are managed in the main settings (module Common): merge
// the list of the module into it.
$moduleTrustedProxies = $settings->get('access_ip_proxy_trusted');
if ($moduleTrustedProxies !== null) {
    $trustedProxies = array_values(array_unique(array_filter(array_merge(
        (array) ($settings->get('trusted_proxies') ?: []),
        is_array($moduleTrustedProxies) ? $moduleTrustedProxies : preg_split('/[\s,;]+/', (string) $moduleTrustedProxies)
    ))));
    $settings->set('trusted_proxies', $trustedProxies);
    $settings->delete('access_ip_proxy_trusted');
    if ($trustedProxies) {
        $messenger->addWarning(new \Omeka\Stdlib\Message(
            'The trusted reverse proxies are now managed in the security section of the main settings and apply to all modules, including the ones that grant rights or lock out by ip. Check that each one is a reverse proxy of the server: %s.', // @translate
            implode(', ', $trustedProxies)
        ));
    }
}
