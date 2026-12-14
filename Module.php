<?php declare(strict_types=1);

namespace Access;

// Common may be installed but not registered in autoloader, in particular
// during upgrade. So dynamically register all classes of the module.
if (!defined('COMMON_PSR4_FALLBACK')) {
    foreach ([
        OMEKA_PATH . '/modules/Common/src',
        OMEKA_PATH . '/composer-addons/modules/Common/src',
        dirname(__DIR__) . '/Common/src',
    ] as $commonSrc) {
        if (file_exists($commonSrc . '/TraitModule.php')) {
            define('COMMON_PSR4_FALLBACK', $commonSrc);
            spl_autoload_register(static function ($class): void {
                if (str_starts_with($class, 'Common\\')) {
                    $file = COMMON_PSR4_FALLBACK . '/' . strtr(substr($class, 7), '\\', '/') . '.php';
                    if (file_exists($file)) {
                        require_once $file;
                    }
                }
            });
            break;
        }
    }
}

use Access\Api\Representation\AccessStatusRepresentation;
use Access\Entity\AccessRequest;
use Access\Entity\AccessStatus;
use Access\Form\Admin\BatchEditFieldset;
use Access\Stdlib\EmbargoValue;
use Access\Stdlib\IpRange;
use Common\Stdlib\PsrMessage;
use Common\TraitModule;
use DateTime;
use Doctrine\DBAL\Connection;
use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Mvc\Controller\AbstractController;
use Laminas\Mvc\MvcEvent;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Entity\Resource;
use Omeka\Module\AbstractModule;

/**
 * Access.
 *
 * @copyright Daniel Berthereau, 2019-2026
 * @license http://www.cecill.info/licences/Licence_CeCILL_V2.1-en.txt
 */
class Module extends AbstractModule
{
    use TraitModule;

    const NAMESPACE = __NAMESPACE__;

    /**
     * Maximum number of resources to compute the audit when the config form is
     * displayed (0.2 s for 14,000 resources, 23 s for 1.3 million).
     */
    protected const AUDIT_LIVE_MAX_RESOURCES = 100000;

    /**
     * @var \Access\Stdlib\FileSignature|false|null
     */
    protected $fileSignature;

    /**
     * @var string[]|null
     */
    protected $protectedFileTypes;

    /**
     * Age in seconds of the last audit to launch a new one automatically.
     */
    protected const AUDIT_MAX_AGE = 86400;

    protected function preInstall(): void
    {
        $services = $this->getServiceLocator();
        $translator = $services->get('MvcTranslator');

        $errors = [];

        if (!method_exists($this, 'checkModuleActiveVersion') || !$this->checkModuleActiveVersion('Common', '3.4.96')) {
            $message = new \Omeka\Stdlib\Message(
                $translator->translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
                'Common', '3.4.96'
            );
            $errors[] = (string) $message;
        }

        // The old Statistics module (before the split into Statistics + Analytics)
        // managed .htaccess rules. Since version 3.4.12, this part has moved to
        // module Analytics. Block if old Statistics is active.
        $moduleManager = $services->get('Omeka\ModuleManager');
        $statisticsModule = $moduleManager->getModule('Statistics');
        if ($statisticsModule
            && $statisticsModule->getState() === \Omeka\Module\Manager::STATE_ACTIVE
            && version_compare($statisticsModule->getIni('version') ?? '', '3.4.12', '<')
        ) {
            $message = new \Omeka\Stdlib\Message(
                $translator->translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
                'Statistics', '3.4.12'
            );
            $errors[] = (string) $message;
        }

        if ($errors) {
            throw new \Omeka\Module\Exception\ModuleCannotInstallException(implode("\n", $errors));
        }

        /** @var bool $skipMessage */
        $skipMessage = true;
        require __DIR__ . '/data/scripts/upgrade_vocabulary.php';
    }

    protected function preUninstall(): void
    {
        $this->getServiceLocator()->get('Omeka\Settings')->delete('access_audit');

        $htaccessPath = OMEKA_PATH . '/.htaccess';
        $htaccess = @file_get_contents($htaccessPath);
        if ($htaccess === false) {
            return;
        }

        $accessMarker = '# Module Access: protect files.';
        $accessMarkerEnd = '# /Module Access: protect files.';
        if (strpos($htaccess, $accessMarker) === false) {
            return;
        }

        if (!is_writable($htaccessPath)) {
            $services = $this->getServiceLocator();
            $logger = $services->get('Omeka\Logger');
            $logger->warn('Access module: the .htaccess is not writable; the rewrite rule was not removed during uninstall.'); // @translate
            return;
        }

        // Extract current types from the Access rule before removing it. The
        // condition and the rule of the signed urls are skipped.
        $currentTypes = [];
        if (preg_match('/' . preg_quote($accessMarker, '/') . '\s*\n(?:\s*#[^\n]*\n)*(?:\s*RewriteCond[^\n]*\n)*(?:\s*RewriteRule[^\n]*data\/scripts\/file\.php[^\n]*\n)?\s*RewriteRule\s+"\^files\/\(([^)]+)\)\//', $htaccess, $matches)) {
            $currentTypes = explode('|', $matches[1]);
        }

        // Remove the Access rule. Bounded removal between markers when both
        // are present, fallback otherwise.
        $hasEndMarker = strpos($htaccess, $accessMarkerEnd) !== false;
        if ($hasEndMarker) {
            $htaccess = preg_replace(
                '/' . preg_quote($accessMarker, '/')
                . '.*?'
                . preg_quote($accessMarkerEnd, '/')
                . '\s*\n?/s',
                '',
                $htaccess
            );
        } else {
            $htaccess = $this->removeHtaccessBlockWithoutEndMarker($htaccess, $accessMarker);
        }

        // If Analytics is active and has no download rule, convert the Access
        // rule to an Analytics download rule for download tracking.
        // The old Statistics module (< 3.4.12) is no longer supported: the
        // version check in preInstall() and upgrade script ensures it.
        $services = $this->getServiceLocator();
        $moduleManager = $services->get('Omeka\ModuleManager');
        $analyticsModule = $moduleManager->getModule('Analytics');
        $isAnalyticsActive = $analyticsModule && $analyticsModule->getState() === \Omeka\Module\Manager::STATE_ACTIVE;

        $analyticsMarker = '# Module Analytics: count downloads.';
        $analyticsMarkerEnd = '# /Module Analytics: count downloads.';
        if ($isAnalyticsActive && !empty($currentTypes) && strpos($htaccess, $analyticsMarker) === false) {
            $typesPattern = implode('|', $currentTypes);
            $downloadBlock = $analyticsMarker . "\n"
                . '# This rule is automatically managed by the module.' . "\n"
                . 'RewriteRule "^files/(' . $typesPattern . ')/(.*)$" "download/files/$1/$2" [NC,L]' . "\n"
                . $analyticsMarkerEnd;
            // Insert after RewriteEngine On.
            if (preg_match('/RewriteEngine\s+On\s*\n/', $htaccess, $m, PREG_OFFSET_CAPTURE)) {
                $insertPos = $m[0][1] + strlen($m[0][0]);
                $htaccess = substr_replace($htaccess, "\n" . $downloadBlock . "\n\n", $insertPos, 0);
            }
            // Update Analytics settings.
            $settings = $services->get('Omeka\Settings');
            $knownStandardTypes = $this->knownFileTypes();
            $standardTypes = array_values(array_intersect($currentTypes, $knownStandardTypes));
            $customTypes = array_values(array_diff($currentTypes, $knownStandardTypes));
            $settings->set('analytics_htaccess_types', $standardTypes);
            $settings->set('analytics_htaccess_custom_types', implode(' ', $customTypes));

            $messenger = $services->get('ControllerPluginManager')->get('messenger');
            $message = new PsrMessage(
                'The Access rule has been converted to an Analytics download rule for file types: {types}.', // @translate
                ['types' => implode(', ', $currentTypes)]
            );
            $messenger->addSuccess($message);
        }

        file_put_contents($htaccessPath, $htaccess);
    }

    /**
     * Upgrade the tables and the settings of the module AccessResource, if any.
     *
     * The module AccessResource is no more required and only tables are needed.
     * Its version is read from the module when present, else from the table
     * "module", else from the tables themselves.
     */
    protected function upgradeFromAccessResource(): bool
    {
        $services = $this->getServiceLocator();
        $plugins = $services->get('ControllerPluginManager');
        $translate = $plugins->get('translate');
        $messenger = $plugins->get('messenger');

        /** @var \Doctrine\DBAL\Connection $connection */
        $connection = $services->get('Omeka\Connection');
        $tables = array_map('strtolower', $connection->fetchFirstColumn(
            'SELECT `table_name` FROM `information_schema`.`tables` WHERE `table_schema` = DATABASE()'
        ));
        // The tables may be upgraded already, for example after an install that
        // failed later, even if the files of AccessResource are still present.
        if (!in_array('access_log', $tables, true) || $this->hasTablesOfAccess()) {
            // Continue standard install.
            return false;
        }

        $version = $this->accessResourceVersion($tables);
        if (!$version) {
            // Continue standard install, that will fail with existing tables.
            return false;
        }

        if (version_compare($version, '3.4.17.1', '>')) {
            throw new \Omeka\Module\Exception\ModuleCannotInstallException(
                $translate('To be automatically upgraded and replaced by this module, the module "Access Resource" should be downgraded first to version 3.4.17.1. Else uninstall it first, but you will lose access statuses and requests.') // @translate
            );
        }

        // Upgrade the tables and the settings of AccessResource to 3.4.17.1,
        // then convert them for Access.
        try {
            $oldVersion = $version;
            require $this->modulePath() . '/data/scripts/upgrade_from_accessresource.php';
        } catch (\Omeka\Module\Exception\ModuleCannotInstallException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $services->get('Omeka\Logger')->err(
                'Migration of module AccessResource: {exception}', // @translate
                ['exception' => (string) $e]
            );
            $message = new PsrMessage(
                'An error occurred during migration of module "{module}". Check the config and uninstall it manually.', // @translate
                ['module' => 'AccessResource']
            );
            $messenger->addError($message);
            throw new \Omeka\Module\Exception\ModuleCannotInstallException();
        }

        // Upgrade the database with new features since 3.4.17.1.

        /**
         * @var string $oldVersion
         * @var string $newVersion
         */
        $oldVersion = '3.4.17.1';
        $newVersion = '999';
        $filepath = __DIR__ . '/data/scripts/upgrade.php';
        require $filepath;

        return true;
    }

    /**
     * Check if the tables of Access exist with the current schema.
     */
    protected function hasTablesOfAccess(): bool
    {
        $connection = $this->getServiceLocator()->get('Omeka\Connection');
        $tables = array_map('strtolower', $connection->fetchFirstColumn(
            'SELECT `table_name` FROM `information_schema`.`tables` WHERE `table_schema` = DATABASE()'
        ));
        if (array_diff(['access_log', 'access_request', 'access_resource', 'access_status'], $tables)) {
            return false;
        }
        return in_array('level_set', $connection->fetchFirstColumn('SHOW COLUMNS FROM `access_status`'), true)
            && in_array('access_id', $connection->fetchFirstColumn('SHOW COLUMNS FROM `access_log`'), true);
    }

    /**
     * Get the version of the data of the module AccessResource, if any.
     *
     * @param string[] $tables Lower case names of the tables of the database.
     */
    /**
     * Remove the data of AccessResource remaining after a failed upgrade.
     *
     * The table "access_reserved" and the settings are useless once the tables
     * of Access are upgraded.
     */
    protected function removeLeftoversOfAccessResource(): void
    {
        $this->getServiceLocator()->get('Omeka\Connection')
            ->executeStatement('DROP TABLE IF EXISTS `access_reserved`');
        $this->uninstallAccessResource();
    }

    /**
     * Remove the module AccessResource: settings, row in table module, files.
     *
     * The tables are not removed, since they are reused by this module.
     */
    public function uninstallAccessResource(): void
    {
        $services = $this->getServiceLocator();
        $connection = $services->get('Omeka\Connection');
        foreach (['setting', 'site_setting', 'user_setting'] as $table) {
            $connection->executeStatement("DELETE FROM `$table` WHERE `id` LIKE 'accessresource#_%' ESCAPE '#'");
        }
        $connection->executeStatement('DELETE FROM `module` WHERE `id` = "AccessResource"');

        // The files are removed when possible. A module installed via composer
        // is kept, else composer would be out of sync. A module loaded in the
        // current request is kept too, since its classes may still be needed.
        $path = OMEKA_PATH . '/modules/AccessResource';
        if (class_exists('AccessResource\Module', false)) {
            // Keep the files.
        } elseif (is_link($path)) {
            @unlink($path);
        } elseif (is_dir($path) && is_writable(dirname($path))) {
            $this->removeDirectory($path);
        }
        $remainingPaths = array_values(array_filter(
            [$path, OMEKA_PATH . '/composer-addons/modules/AccessResource'],
            fn ($path) => file_exists($path) || is_link($path)
        ));
        if ($remainingPaths) {
            $services->get('ControllerPluginManager')->get('messenger')->addWarning(new PsrMessage(
                'The module AccessResource is uninstalled, but its files cannot be removed. Remove them manually: {paths}.', // @translate
                ['paths' => implode(', ', $remainingPaths)]
            ));
        }
    }

    /**
     * Remove a directory recursively, without following the symbolic links.
     */
    protected function removeDirectory(string $path): bool
    {
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $file) {
            $filepath = $path . '/' . $file;
            if (is_dir($filepath) && !is_link($filepath)) {
                $this->removeDirectory($filepath);
            } else {
                @unlink($filepath);
            }
        }
        return @rmdir($path);
    }

    protected function accessResourceVersion(array $tables): ?string
    {
        $services = $this->getServiceLocator();
        $connection = $services->get('Omeka\Connection');

        // The column "record_id" was renamed during the upgrade to 3.4.17, so a
        // failed upgrade, that is marked as done, is detected by the tables.
        $isBefore3417 = in_array('record_id', $connection->fetchFirstColumn('SHOW COLUMNS FROM `access_log`'), true);

        $module = $services->get('Omeka\ModuleManager')->getModule('AccessResource');
        $version = $module ? ($module->getIni('version') ?: $module->getDb('version')) : null;
        if ($version && (!$isBefore3417 || version_compare((string) $version, '3.4.17', '<'))) {
            return (string) $version;
        }
        if ($version) {
            $services->get('ControllerPluginManager')->get('messenger')->addWarning(new PsrMessage(
                'The module AccessResource is marked as version {version}, but its upgrade to version 3.4.17 was not completed, so it is resumed.', // @translate
                ['version' => $version]
            ));
        }

        // Without the module, the settings or the tables of AccessResource are
        // required, so the tables of an existing module Access are skipped.
        $hasSettings = (bool) $connection->fetchOne(
            'SELECT 1 FROM `setting` WHERE `id` LIKE "accessresource#_%" ESCAPE "#" LIMIT 1'
        );
        if (!$isBefore3417 && in_array('access_status', $tables, true)) {
            return $hasSettings || $version ? '3.4.17.1' : null;
        }
        if (in_array('access_reserved', $tables, true)) {
            return '3.4.0.13';
        }
        // The versions before 3.3.0.12 managed the ip by site, upgraded to the
        // ip by item set, so their ip settings should be checked.
        return in_array('access_resource', $tables, true) ? '3.3.0.12' : null;
    }

    public function install(ServiceLocatorInterface $services): void
    {
        $this->setServiceLocator($services);

        $this->initTranslations();

        /**@var \Laminas\Mvc\I18n\Translator $translator */
        $translator = $services->get('MvcTranslator');

        $this->preInstall();

        // Check and upgrade from module AccessResource if any.
        $wasUpgradedFromAccessResource = $this->upgradeFromAccessResource();

        // The tables of Access may exist already with their data, for example
        // after an install that failed once the tables were upgraded, so they
        // are kept.
        $hasTablesOfAccess = !$wasUpgradedFromAccessResource && $this->hasTablesOfAccess();
        if ($hasTablesOfAccess) {
            $this->removeLeftoversOfAccessResource();
            $services->get('ControllerPluginManager')->get('messenger')->addWarning(new PsrMessage(
                'The tables of the module Access exist already, so they are kept with their data.' // @translate
            ));
        }

        // Else process standard install.
        if (!$wasUpgradedFromAccessResource && !$hasTablesOfAccess) {
            $sqlFile = __DIR__ . '/data/install/schema.sql';
            if (!$this->checkNewTablesFromFile($sqlFile)) {
                $message = new PsrMessage(
                    'This module cannot install its tables, because they exist already. Try to remove them first.' // @translate
                );
                throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $message->setTranslator($translator));
            }
            $this->execSqlFromFile($sqlFile);
        }

        $this->installAllResources();

        // The settings upgraded from AccessResource or kept with the tables are
        // not overwritten. The site and the user settings are never overwritten
        // on install.
        if ($wasUpgradedFromAccessResource || $hasTablesOfAccess) {
            $this
                ->installMissingMainSettings('config')
                ->installMissingMainSettings('settings');
        } else {
            $this
                ->manageConfig('install')
                ->manageMainSettings('install');
        }

        $this
            ->manageSiteSettings('install')
            ->manageUserSettings('install')
            ->postInstall();

        // The upgrade from AccessResource dispatches the rebuild itself.
        if (!$wasUpgradedFromAccessResource) {
            $this->dispatchAccessStatusRebuild();
        }
    }

    /**
     * Rebuild the access statuses in a background job during install.
     */
    protected function dispatchAccessStatusRebuild(): void
    {
        $services = $this->getServiceLocator();
        $jobDir = __DIR__ . '/src/Job/';
        $job = $services->get('Common\UpgradeJobDispatch')(
            \Access\Job\AccessStatusRebuild::class,
            [],
            [$jobDir . 'AccessPropertiesTrait.php', $jobDir . 'AccessStatusRebuild.php']
        );
        $url = $services->get('ViewHelperManager')->get('url');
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
        $services->get('ControllerPluginManager')->get('messenger')->addSuccess($message);
    }

    /**
     * Set the default value of the main settings that are not set yet.
     *
     * @param string $settingsType "config" (config form) or "settings".
     */
    protected function installMissingMainSettings(string $settingsType): self
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $translator = $services->get('MvcTranslator');
        foreach ($this->getModuleConfig($settingsType) ?: [] as $name => $value) {
            if ($settings->get($name) === null) {
                $settings->set($name, $this->isSettingTranslatable($settingsType, $name) ? $translator->translate($value) : $value);
            }
        }
        return $this;
    }

    protected function postInstall(): void
    {
        $services = $this->getServiceLocator();
        $messenger = $services->get('ControllerPluginManager')->get('messenger');
        $settings = $services->get('Omeka\Settings');

        $searchFields = $settings->get('advancedsearch_search_fields');
        if ($searchFields !== null) {
            $searchFields[] = 'common/advanced-search/access';
            $settings->set('advancedsearch_search_fields', $searchFields);
        }

        $messenger->addWarning(new PsrMessage(
            'Choose the storage mode for access level and embargo in the module configuration: either as resource metadata (default) or as property values on the resource.' // @translate
        ));

        $messenger->addWarning(new PsrMessage(
            'Files are not protected until the Apache .htaccess is configured. The module will try to write the rewrite rule automatically; otherwise edit the .htaccess at the root of Omeka manually. See the configuration form and the README for details.' // @translate
        ));

        // Set default htaccess types and try to write the rule.
        $settings->set('access_htaccess_types', ['original', 'large']);
        $this->manageHtaccess(['original', 'large']);

        $this->autoDetectTrustedProxy();

        $this->recommendSpamGuard();
    }

    /**
     * Recommend the module SpamGuard, that protects anonymous access requests.
     *
     * Access has no built-in spam engine: with the individual modes "email" or
     * "token", any visitor can post a request, that is stored and emailed to
     * the admin and to the submitted address, so SpamGuard is the only
     * protection.
     */
    public function recommendSpamGuard(): void
    {
        $services = $this->getServiceLocator();

        $spamGuard = $services->get('Omeka\ModuleManager')->getModule('SpamGuard');
        if ($spamGuard && $spamGuard->getState() === \Omeka\Module\Manager::STATE_ACTIVE) {
            return;
        }

        $modes = $services->get('Omeka\Settings')->get('access_modes') ?: [];
        $isAnonymousRequest = (bool) array_intersect(['email', 'token'], $modes);

        $messenger = $services->get('ControllerPluginManager')->get('messenger');
        $isAnonymousRequest
            ? $messenger->addWarning(new PsrMessage(
                'Access requests are open to any visitor, but no anti-spam protection is available. Install and enable the module SpamGuard to protect anonymous requests.' // @translate
            ))
            : $messenger->addNotice(new PsrMessage(
                'To open access requests to any visitor with modes "email" or "token", install the module SpamGuard first: it is the only anti-spam protection for anonymous requests.' // @translate
            ));
    }

    /**
     * Auto-fill the trusted proxies of the main settings from the current admin
     * request when the list is empty and proxy headers are present. Shared by
     * install, upgrade and config form handling.
     */
    public function autoDetectTrustedProxy(): bool
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');

        if ($services->get('Omeka\ClientIp')->getTrustedProxies()) {
            return false;
        }

        $hasProxyHeader = !empty($_SERVER['HTTP_X_FORWARDED_FOR'])
            || !empty($_SERVER['HTTP_X_REAL_IP']);
        $remote = $_SERVER['REMOTE_ADDR'] ?? null;
        if (!$hasProxyHeader
            || !$remote
            || !filter_var($remote, FILTER_VALIDATE_IP)
        ) {
            return false;
        }

        $settings->set('trusted_proxies', [$remote]);
        $services->get('ControllerPluginManager')->get('messenger')->addSuccess(
            new PsrMessage(
                'Trusted proxy automatically detected and added to the security section of the main settings: {ip}. Review and adjust the list if more than one proxy is involved.', // @translate
                ['ip' => $remote]
            )
        );
        return true;
    }

    public function onBootstrap(MvcEvent $event): void
    {
        parent::onBootstrap($event);

        // The modules after this one may set their store, so check it again on
        // route.
        $this->wrapRemoteStore();
        $event->getApplication()->getEventManager()
            ->attach(MvcEvent::EVENT_ROUTE, fn () => $this->wrapRemoteStore(), 10000);

        /** @var \Omeka\Permissions\Acl $acl */
        $services = $this->getServiceLocator();
        $acl = $services->get('Omeka\Acl');

        // Since Omeka 1.4, modules are ordered, so Guest comes after Access.
        // See \Guest\Module::onBootstrap(). Manage other roles too: contributor, etc.
        /** @see https://github.com/omeka/omeka-s/pull/2241 */
        if (class_exists('Guest\Module', false) || class_exists('GuestRole\Module', false)) {
            if (!$acl->hasRole('guest')) {
                $acl->addRole('guest');
            }
        }
        if (class_exists('GuestPrivate\Module', false)) {
            if (!$acl->hasRole('guest_private')) {
                $acl->addRole('guest_private');
            }
            if (!$acl->hasRole('guest_private_site')) {
                $acl->addRole('guest_private_site');
            }
        }

        $roles = $acl->getRoles();
        $rolesExceptGuest = array_diff($roles, ['guest', 'guest_private', 'guest_private_site']);

        // Only admins can manage requests.
        $rolesAdmins = [
            \Omeka\Permissions\Acl::ROLE_GLOBAL_ADMIN,
            \Omeka\Permissions\Acl::ROLE_SITE_ADMIN,
            \Omeka\Permissions\Acl::ROLE_EDITOR,
            \Omeka\Permissions\Acl::ROLE_REVIEWER,
        ];

        $acl
            ->allow(
                null,
                [\Access\Controller\AccessFileController::class]
            )
            ->allow(
                null,
                [\Access\Controller\AuthorizeController::class]
            )
            ->allow(
                null,
                [\Access\Controller\Site\RequestController::class],
                ['browse', 'submit']
            )
            ->allow(
                $rolesAdmins,
                [\Access\Controller\Site\RequestController::class]
            )
            ->allow(
                $roles,
                [\Access\Controller\Site\GuestBoardController::class]
            )
            ->allow(
                null,
                [\Access\Api\Adapter\AccessRequestAdapter::class],
                ['search', 'create', 'update', 'read']
            )
            ->allow(
                null,
                [\Access\Entity\AccessRequest::class],
                ['create', 'update', 'read']
            )
            // Rights on access status are useless for now because they are
            // managed only via sql/orm.
            ->allow(
                null,
                [\Access\Entity\AccessStatus::class],
                ['search', 'read']
            )
            ->allow(
                $rolesExceptGuest,
                [\Access\Entity\AccessStatus::class],
                ['search', 'read', 'create', 'update']
            )
        ;
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager): void
    {
        // Sign the urls of the allowed thumbnails, so they are sent quickly.
        $sharedEventManager->attach(
            '*',
            'view_helper.thumbnail.attribs',
            [$this, 'signThumbnailUrl']
        );

        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $accessViaProperty = (bool) $settings->get('access_property');
        if (!$accessViaProperty) {
            // Add the status to the representation.
            $sharedEventManager->attach(
                \Omeka\Api\Representation\ItemRepresentation::class,
                'rep.resource.json',
                [$this, 'filterEntityJsonLd']
            );
            $sharedEventManager->attach(
                \Omeka\Api\Representation\MediaRepresentation::class,
                'rep.resource.json',
                [$this, 'filterEntityJsonLd']
            );
            $sharedEventManager->attach(
                \Omeka\Api\Representation\ItemSetRepresentation::class,
                'rep.resource.json',
                [$this, 'filterEntityJsonLd']
            );
            // Load the statuses of the found resources at once.
            foreach ([
                \Omeka\Api\Adapter\ItemAdapter::class,
                \Omeka\Api\Adapter\MediaAdapter::class,
                \Omeka\Api\Adapter\ItemSetAdapter::class,
            ] as $adapter) {
                $sharedEventManager->attach(
                    $adapter,
                    'api.search.post',
                    [$this, 'preloadAccessStatuses']
                );
            }
        }

        // No events are simple to use:
        // - api.hydrate.post: no id for create; errors are not thrown yet.
        // - entity.persist.post: no id for create and not called during batch
        //   and data are not available.
        // - api.create/update.post: skipped without finalize; no call for media
        //   and require a second flush.
        // - api.batch_create.post: redirect to api.create.post and no
        //   optimisations are possible, since each resource may be different.
        // - api.batch_update.post: require another event, double checks and
        //   hard to fix issues with doctrine "new entity is found", because
        //   another module may have flushed during process.
        // So use api.create/update.post because the checks are done. So the
        // action "finalize" should not be skipped.
        // Furthermore, the batch update process is used and allow to skip the
        // individual process to avoid complexity with doctrine issues and
        // flush/not flush.
        // In all cases, new medias are managed, the option "recursive" too and
        // the direct or background batch.
        // The api post events were used in a previous version, but removed to
        // simplify process.

        $adaptersAndControllers = [
            \Omeka\Api\Adapter\ItemAdapter::class => 'Omeka\Controller\Admin\Item',
            \Omeka\Api\Adapter\MediaAdapter::class => 'Omeka\Controller\Admin\Media',
            \Omeka\Api\Adapter\ItemSetAdapter::class => 'Omeka\Controller\Admin\ItemSet',
            // \Annotate\Api\Adapter\AnnotationAdapter::class =>
            // \Annotate\Controller\Admin\AnnotationController::class,
        ];
        if (class_exists('DigitalObject\Module', false)) {
            $adaptersAndControllers[\DigitalObject\Api\Adapter\DigitalObjectAdapter::class] = 'DigitalObject\Controller\Admin\DigitalObject';
        }
        foreach ($adaptersAndControllers as $adapter => $controller) {
            // Store status.
            $sharedEventManager->attach(
                $adapter,
                'api.create.post',
                [$this, 'handleCreateUpdateResource']
            );
            $sharedEventManager->attach(
                $adapter,
                'api.update.post',
                [$this, 'handleCreateUpdateResource']
            );
            $sharedEventManager->attach(
                $adapter,
                // "api.preprocess_batch_update" is used only for individuals.
                'api.batch_update.pre',
                [$this, 'handleBatchUpdatePre']
            );
            $sharedEventManager->attach(
                $adapter,
                'api.batch_update.post',
                [$this, 'handleBatchUpdatePost']
            );

            // Attach tab to resources.
            $sharedEventManager->attach(
                $controller,
                'view.add.form.advanced',
                [$this, 'addResourceFormElements']
            );
            $sharedEventManager->attach(
                $controller,
                'view.edit.form.advanced',
                [$this, 'addResourceFormElements']
            );
            $sharedEventManager->attach(
                $controller,
                'view.show.sidebar',
                [$this, 'handleViewShowAfter']
            );
            $sharedEventManager->attach(
                $controller,
                'view.details',
                [$this, 'handleViewShowAfter']
            );
            $sharedEventManager->attach(
                $controller,
                'view.show.section_nav',
                [$this, 'addAccessTab']
            );
            $sharedEventManager->attach(
                $controller,
                'view.show.after',
                [$this, 'addAccessListAndForm']
            );

            // Manage search.
            $sharedEventManager->attach(
                $adapter,
                'api.search.query',
                [$this, 'handleApiSearchQuery']
            );
        }

        $controllers = [
            'Omeka\Controller\Admin\Item',
            'Omeka\Controller\Admin\ItemSet',
            'Omeka\Controller\Admin\Media',
            'Omeka\Controller\Admin\Query',
            'Omeka\Controller\Site\Item',
            'Omeka\Controller\Site\ItemSet',
            'Omeka\Controller\Site\Media',
        ];
        foreach ($controllers as $controller) {
            // Add the search field to the advanced search pages.
            $sharedEventManager->attach(
                $controller,
                'view.advanced_search',
                [$this, 'handleViewAdvancedSearch']
            );
            // Display the search filters for the search result.
            $sharedEventManager->attach(
                $controller,
                'view.search.filters',
                [$this, 'filterSearchFilters']
            );
        }

        // Extend the batch edit form via js.
        $sharedEventManager->attach(
            '*',
            'view.batch_edit.before',
            [$this, 'addAdminResourceHeaders']
        );
        $sharedEventManager->attach(
            \Omeka\Form\ResourceBatchUpdateForm::class,
            'form.add_elements',
            [$this, 'formAddElementsResourceBatchUpdateForm']
        );
        $sharedEventManager->attach(
            \Omeka\Form\ResourceBatchUpdateForm::class,
            'form.add_input_filters',
            [$this, 'formAddInputFiltersResourceBatchUpdateForm']
        );

        // Management of individual accesses.

        // Attach to view render, to inject guest user request form.
        // TODO Replace by resource blocks.
        $sharedEventManager->attach(
            'Omeka\Controller\Site\Item',
            'view.browse.after',
            [$this, 'handleViewBrowseAfterItem']
        );
        $sharedEventManager->attach(
            'Omeka\Controller\Site\ItemSet',
            'view.browse.after',
            [$this, 'handleViewBrowseAfterItemSet']
        );

        $sharedEventManager->attach(
            'Omeka\Controller\Site\Item',
            'view.show.after',
            [$this, 'handleViewShowAfterItem']
        );
        $sharedEventManager->attach(
            'Omeka\Controller\Site\Media',
            'view.show.after',
            [$this, 'handleViewShowAfterMedia']
        );
        $sharedEventManager->attach(
            'Omeka\Controller\Site\ItemSet',
            'view.show.after',
            [$this, 'handleViewShowAfterItemSet']
        );

        // Guest user integration.
        $sharedEventManager->attach(
            \Guest\Controller\Site\GuestController::class,
            'guest.widgets',
            [$this, 'handleGuestWidgets']
        );

        // Handle main settings.
        $sharedEventManager->attach(
            \Omeka\Form\SettingForm::class,
            'form.add_elements',
            [$this, 'handleMainSettings']
        );

        // TODO What is the better event to handle a cron?

        $sharedEventManager->attach(
            '*',
            'view.layout',
            [$this, 'handleCron']
        );

        // Add a job to update access.
        $sharedEventManager->attach(
            \EasyAdmin\Form\CheckAndFixForm::class, 'form.add_elements',
            [$this, 'handleEasyAdminJobsForm']
        );
        $sharedEventManager->attach(
            \EasyAdmin\Controller\Admin\CheckAndFixController::class,
            'easyadmin.job',
            [$this, 'handleEasyAdminJobs']
        );
    }

    /**
     * Render the audit of the access statuses for the config form.
     *
     * The audit is computed live on small bases, else the last result of the
     * job is displayed.
     */
    protected function renderAudit(PhpRenderer $renderer): string
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $connection = $services->get('Omeka\Connection');
        $isLive = (int) $connection->fetchOne('SELECT COUNT(*) FROM `resource`') <= self::AUDIT_LIVE_MAX_RESOURCES;
        $audit = $isLive
            ? (new \Access\Stdlib\AccessAudit($connection, (bool) $settings->get('access_embargo_cascade')))->audit()
            : $settings->get('access_audit');
        $runningJobId = $isLive ? null : (int) $connection->fetchOne(
            'SELECT `id` FROM `job` WHERE `class` = ? AND `status` IN (?, ?) ORDER BY `id` DESC LIMIT 1',
            [\Access\Job\AccessStatusAudit::class, \Omeka\Entity\Job::STATUS_STARTING, \Omeka\Entity\Job::STATUS_IN_PROGRESS]
        );
        // On big bases, a new audit is launched when the last one is old.
        if (!$isLive && !$runningJobId
            && (empty($audit['date']) || strtotime($audit['date']) < time() - self::AUDIT_MAX_AGE)
        ) {
            $runningJobId = $services->get(\Omeka\Job\Dispatcher::class)
                ->dispatch(\Access\Job\AccessStatusAudit::class)
                ->getId();
        }
        return $renderer->partial('common/access-audit', [
            'audit' => $audit,
            'isLive' => $isLive,
            'runningJobId' => $runningJobId ?: null,
        ]);
    }

    /**
     * Original and thumbnail types, standard or set in the config.
     */
    protected function knownFileTypes(): array
    {
        $types = array_keys($this->getServiceLocator()->get('Config')['thumbnails']['types'] ?? []);
        return array_values(array_unique(array_merge(['original', 'large', 'medium', 'square'], $types)));
    }

    public function getConfigForm(PhpRenderer $renderer)
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        if ($settings->get('access_htaccess_skip')) {
            $messenger = $services->get('ControllerPluginManager')->get('messenger');
            $messenger->addWarning(new PsrMessage(
                'The automatic management of .htaccess is disabled in config. Apache redirections must be configured manually.' // @translate
            ));
        } else {
            $this->manageHtaccess();
        }

        $this->infoEmbargo();
        $this->checkIpProxySetting();
        $this->checkIpv6Rules();
        $this->checkDerivativeMediaFolders();
        $this->checkRemoteStore();

        $assetUrl = $renderer->plugin('assetUrl');
        $renderer->headLink()
            ->appendStylesheet($assetUrl('css/common-dialog-admin.css', 'Common'))
            ->appendStylesheet($assetUrl('css/access-admin.css', 'Access'));
        $renderer->headScript()
            ->appendFile($assetUrl('js/common-dialog.js', 'Common'), 'text/javascript', ['defer' => 'defer'])
            ->appendFile($assetUrl('js/access-admin.js', 'Access'), 'text/javascript', ['defer' => 'defer']);

        $services = $this->getServiceLocator();
        $formManager = $services->get('FormElementManager');
        $formClass = static::NAMESPACE . '\Form\ConfigForm';
        if (!$formManager->has($formClass)) {
            return null;
        }

        $renderer->ckEditor();

        $settings = $services->get('Omeka\Settings');
        $this->initDataToPopulate($settings, 'config');
        $data = $this->prepareDataToPopulate($settings, 'config');
        if ($data === null) {
            return null;
        }

        // The rule settings are stored keyed by source; the collection element
        // expects a plain list.
        // The rules with the same item sets are grouped in one rule.
        foreach (['access_ip_rules' => false, 'access_auth_sso_idp_rules' => true] as $name => $isSso) {
            if (!empty($data[$name]) && is_array($data[$name])) {
                $data[$name] = $this->groupRulesBySources($data[$name], $isSso);
            }
        }

        $form = $formManager->get($formClass);
        $form->init();
        $form->setData($data);
        $form->get('access_audit_report')->setOption('text', $this->renderAudit($renderer));
        $form->prepare();

        // The tabs are declared by the form, each element carrying its own tab.
        // @see \Access\Form\ConfigForm
        $html = $renderer->formTabs($form, [], 'access.config.section_nav');

        return '<style>fieldset[name=access_reindex] .inputs label {display: block;}</style>'
            . $html;
    }



    /**
     * List the new access properties that already have values.
     *
     * The transfer removes all the values of the access properties, so a new
     * property, not used for the access before, should be empty.
     *
     * @return string[] Terms with their count of values.
     */
    protected function filledNewAccessProperties(array $oldValues): array
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $easyMeta = $services->get('Common\EasyMeta');
        $keys = ['access_property_level', 'access_property_embargo_start', 'access_property_embargo_end'];
        $oldTerms = empty($oldValues['access_property'])
            ? []
            : array_map(fn ($key) => $oldValues[$key] ?? null, $keys);
        $result = [];
        foreach (array_unique(array_map(fn ($key) => $settings->get($key), $keys)) as $term) {
            $propertyId = $term && !in_array($term, $oldTerms, true) ? $easyMeta->propertyId($term) : null;
            if (!$propertyId) {
                continue;
            }
            $count = (int) $services->get('Omeka\Connection')->fetchOne(
                'SELECT COUNT(*) FROM `value` WHERE `property_id` = ?',
                [$propertyId]
            );
            if ($count) {
                $result[] = sprintf('%s (%d)', $term, $count);
            }
        }
        return $result;
    }

    public function handleConfigForm(AbstractController $controller)
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');

        // Snapshot values that require a reindex when changed.
        $reindexTracked = [
            'access_property',
            'access_property_level',
            'access_property_levels',
            'access_property_level_datatype',
            'access_property_embargo_start',
            'access_property_embargo_end',
        ];
        $oldValues = [];
        foreach ($reindexTracked as $key) {
            $oldValues[$key] = $settings->get($key);
        }

        $result = $this->handleConfigFormAuto($controller);
        if (!$result) {
            return false;
        }

        // When the properties change in property mode, move the statuses into
        // the new properties, else a rebuild would read empty properties.
        $changed = false;
        foreach ($reindexTracked as $key) {
            if ($oldValues[$key] !== $settings->get($key)) {
                $changed = true;
                break;
            }
        }
        if ($changed && $settings->get('access_property')) {
            $post = $controller->getRequest()->getPost();
            $messenger = $services->get('ControllerPluginManager')->get('messenger');
            $filledTerms = empty($post['access_property_transfer']) ? [] : $this->filledNewAccessProperties($oldValues);
            if ($filledTerms) {
                $messenger->addError(new PsrMessage(
                    'The access statuses were not moved, because the new properties already have values that would be removed: {properties}. Choose a property dedicated to the access or empty it, then use the task "Rebuild access index" with the option to copy the access statuses into the properties.', // @translate
                    ['properties' => implode(', ', $filledTerms)]
                ));
            } elseif (empty($post['access_property_transfer'])) {
                $messenger->addWarning(new PsrMessage(
                    'The access properties changed, but the access statuses were not moved. Use the task "Rebuild access index" with the option to copy the access statuses into the properties.' // @translate
                ));
            } else {
                $job = $services->get(\Omeka\Job\Dispatcher::class)
                    ->dispatch(\Access\Job\AccessStatusRebuild::class, [
                        'from_properties' => $oldValues,
                        'remove_previous' => !empty($post['access_property_remove_previous']),
                    ]);
                $urlHelper = $services->get('ViewHelperManager')->get('url');
                $message = new PsrMessage(
                    'Moving the access statuses into the properties in a background job ({link_job}job #{job_id}{link_end}).', // @translate
                    [
                        'link_job' => sprintf('<a href="%s">', htmlspecialchars($urlHelper('admin/id', ['controller' => 'job', 'id' => $job->getId()]))),
                        'job_id' => $job->getId(),
                        'link_end' => '</a>',
                    ]
                );
                $message->setEscapeHtml(false);
                $messenger->addSuccess($message);
            }
        }

        $this->autoDetectTrustedProxy();

        // Write the .htaccess rule according to the saved setting.
        if (!$settings->get('access_htaccess_skip')) {
            $htaccessTypes = $settings->get('access_htaccess_types', []);
            $this->manageHtaccess($htaccessTypes);
        }

        // Message are already prepared  when issues.
        $result = $this->prepareIpItemSets();
        if (!$result) {
            return false;
        }

        $result = $this->prepareAuthSsoIdpItemSets();
        if (!$result) {
            return false;
        }

        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');

        // Complete the access levels in all cases, so they can be used anywhere
        // in particular in form, even if the default values are commonly used.
        $accessLevels = $settings->get('access_property_levels', AccessStatusRepresentation::LEVELS);
        $accessLevels = array_intersect_key(array_replace(AccessStatusRepresentation::LEVELS, $accessLevels), AccessStatusRepresentation::LEVELS);
        $settings->set('access_property_levels', $accessLevels);

        /** @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger */
        $translator = $services->get('MvcTranslator');
        $messenger = $services->get('ControllerPluginManager')->get('messenger');

        $accessViaProperty = (bool) $settings->get('access_property');

        // The Tasks tab offers two actions, both dispatched as the same
        // background job: rebuild the access index (repair the materialization)
        // and reset the access status of whole resource types (to align an
        // existing base with a "by collection" or "by document" logic). The
        // effective columns are otherwise materialized automatically on save.
        $post = $controller->getRequest()->getPost();
        $isRebuild = !empty($post['access_reindex']['process_rebuild']);
        $isReset = !empty($post['access_reindex']['process_reset']);
        $isAudit = !empty($post['access_reindex']['process_audit']);
        if ($isAudit) {
            $job = $services->get(\Omeka\Job\Dispatcher::class)
                ->dispatch(\Access\Job\AccessStatusAudit::class);
            $urlHelper = $services->get('ViewHelperManager')->get('url');
            $message = new PsrMessage(
                'Auditing the access statuses in a background job ({link_job}job #{job_id}{link_end}, {link_log}logs{link_end}).', // @translate
                [
                    'link_job' => sprintf('<a href="%s">', htmlspecialchars($urlHelper('admin/id', ['controller' => 'job', 'id' => $job->getId()]))),
                    'job_id' => $job->getId(),
                    'link_end' => '</a>',
                    'link_log' => class_exists('Log\Module', false)
                        ? sprintf('<a href="%1$s">', htmlspecialchars($urlHelper('admin/default', ['controller' => 'log'], ['query' => ['job_id' => $job->getId()]])))
                        : sprintf('<a href="%1$s" target="_blank" rel="noopener noreferrer">', htmlspecialchars($urlHelper('admin/id', ['controller' => 'job', 'action' => 'log', 'id' => $job->getId()]))),
                ]
            );
            $message->setEscapeHtml(false);
            $messenger->addSuccess($message);
        } elseif ($isRebuild || $isReset) {
            $args = [
                'copy_to_properties' => !empty($post['access_reindex']['copy_to_properties']),
            ];
            if ($isReset) {
                $args['reset'] = array_values(array_intersect(
                    ['item_sets', 'items', 'media'],
                    (array) ($post['access_reindex']['reset'] ?? [])
                ));
                if (!$args['reset']) {
                    $messenger->addWarning(new PsrMessage(
                        'No resource type was selected to reset.' // @translate
                    ));
                    return true;
                }
            }
            $job = $services->get(\Omeka\Job\Dispatcher::class)
                ->dispatch(\Access\Job\AccessStatusRebuild::class, $args);
            $urlHelper = $services->get('ViewHelperManager')->get('url');
            $message = new PsrMessage(
                $isReset
                    ? 'Resetting and updating the access levels in a background job ({link_job}job #{job_id}{link_end}, {link_log}logs{link_end}).' // @translate
                    : 'Updating the access levels in a background job ({link_job}job #{job_id}{link_end}, {link_log}logs{link_end}).', // @translate
                [
                    'link_job' => sprintf('<a href="%s">', htmlspecialchars($urlHelper('admin/id', ['controller' => 'job', 'id' => $job->getId()]))),
                    'job_id' => $job->getId(),
                    'link_end' => '</a>',
                    'link_log' => class_exists('Log\Module', false)
                        ? sprintf('<a href="%1$s">', htmlspecialchars($urlHelper('admin/default', ['controller' => 'log'], ['query' => ['job_id' => $job->getId()]])))
                        : sprintf('<a href="%1$s" target="_blank" rel="noopener noreferrer">', htmlspecialchars($urlHelper('admin/id', ['controller' => 'job', 'action' => 'log', 'id' => $job->getId()]))),
                ]
            );
            $message->setEscapeHtml(false);
            $messenger->addSuccess($message);
        }

        if (!$accessViaProperty) {
            return true;
        }

        $levelProperty = (bool) $settings->get('access_property_level');
        $embargoStartProperty = (bool) $settings->get('access_property_embargo_start');
        $embargoEndProperty = (bool) $settings->get('access_property_embargo_end');
        if (!$levelProperty || !$embargoStartProperty || !$embargoEndProperty) {
            $message = new \Omeka\Stdlib\Message(
                $translator->translate('When properties are used, three properties should be defined for "level", "embargo start" and "embargo end".'), // @translate
            );
            $messenger->addError($message);
            return false;
        }

        return true;
    }

    /**
     * Add the status to the resource JSON-LD.
     *
     * When the status is set via properties, it is not appended here.
     *
     * Use getJsonLd() instead of jsonSerialize() because access status is not
     * an api for now.
     */
    /**
     * Sign the url of a thumbnail allowed to the current user.
     *
     * The signed url is sent by a light script, without starting Omeka.
     *
     * @see \Access\Stdlib\FileSignature
     */
    public function signThumbnailUrl(Event $event): void
    {
        $attribs = $event->getParam('attribs') ?: [];
        $src = (string) ($attribs['src'] ?? '');
        // The files of a remote store are checked by the module.
        if (strpos($src, '/access/files/') !== false
            || !preg_match('~/files/([a-zA-Z0-9][-a-zA-Z0-9]*)/([^?#]+)~', $src, $matches)
            || !in_array($matches[1], $this->protectedFileTypes(), true)
        ) {
            return;
        }

        $representation = $event->getParam('representation');
        $media = $representation instanceof \Omeka\Api\Representation\MediaRepresentation
            ? $representation
            : ($representation instanceof \Omeka\Api\Representation\ItemRepresentation ? $representation->primaryMedia() : null);
        if (!$media
            || strpos($matches[2], (string) $media->storageId() . '.') !== 0
            || !$this->getServiceLocator()->get('ControllerPluginManager')->get('isAllowedMediaContent')($media)
        ) {
            return;
        }

        $this->fileSignature ??= \Access\Stdlib\FileSignature::fromOmekaPath(OMEKA_PATH) ?: false;
        if (!$this->fileSignature) {
            return;
        }

        $attribs['src'] = $src
            . (strpos($src, '?') === false ? '?' : '&')
            . \Access\Stdlib\FileSignature::QUERY_ARG . '='
            . rawurlencode($this->fileSignature->sign($matches[1] . '/' . $matches[2], null, $this->currentUserId()));
        $event->setParam('attribs', $attribs);
    }

    protected function currentUserId(): int
    {
        $user = $this->getServiceLocator()->get('Omeka\AuthenticationService')->getIdentity();
        return $user ? (int) $user->getId() : 0;
    }

    /**
     * Get the types of files protected by the rule of the htaccess.
     *
     * @return string[]
     */
    protected function protectedFileTypes(): array
    {
        return $this->protectedFileTypes ??= \Access\File\Store\RemoteStore::protectedTypesFromSettings(
            $this->getServiceLocator()->get('Omeka\Settings')
        );
    }

    /**
     * Load the access statuses of the found resources with one query, so the
     * json-ld of each resource does not query its own status.
     */
    public function preloadAccessStatuses(Event $event): void
    {
        $resources = array_filter(
            (array) $event->getParam('response')->getContent(),
            fn ($resource) => $resource instanceof Resource
        );
        if (count($resources) > 1) {
            $this->getServiceLocator()->get('Omeka\EntityManager')
                ->getRepository(AccessStatus::class)
                ->findBy(['id' => array_values($resources)]);
        }
    }

    public function filterEntityJsonLd(Event $event): void
    {
        $resource = $event->getTarget();

        /** @var \Access\Api\Representation\AccessStatusRepresentation $accessStatus */
        $plugins = $this->getServiceLocator()->get('ControllerPluginManager');
        $accessStatusForResource = $plugins->get('accessStatus');
        $accessStatus = $accessStatusForResource($resource, true);
        if (!$accessStatus) {
            return;
        }

        $jsonLd = $event->getParam('jsonLd');
        $jsonLd['o-access:status'] = $accessStatus->getJsonLd();
        $event->setParam('jsonLd', $jsonLd);
    }

    /**
     * Clean params for batch update to avoid to do it for each resource.
     * Anyway, the individual procces is skipped for process without property.
     */
    public function handleBatchUpdatePre(Event $event): void
    {
        /**
         * A batch update process is launched one to three times in the core, at
         * least with option "collectionAction" = "replace" (Omeka < 4.1).
         * Batch updates are always partial.
         *
         * @see \Omeka\Job\BatchUpdate::perform()
         * @var \Omeka\Api\Request $request
         */
        $request = $event->getParam('request');
        // Warning: collectionAction is not set in background job.
        $collectionAction = $request->getOption('collectionAction');
        if (in_array($collectionAction, ['remove', 'append'])) {
            return;
        }

        $data = $request->getContent('data');
        if (empty($data['access'])) {
            unset($data['access']);
            $request->setContent($data);
            return;
        }

        // The flag is set below after first process to avoid to reprocess.
        if (!empty($data['access']['is_batch_process'])) {
            return;
        }

        /**
         * @var \Omeka\Settings\Settings $settings
         * @var \Omeka\Api\Request $request
         */
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');

        $rawData = $data['access'];
        $processData = [];

        // Access level.
        if (!empty($rawData['o-access:level']) && in_array($rawData['o-access:level'], AccessStatusRepresentation::LEVELS)) {
            $processData['o-access:level'] = $rawData['o-access:level'];
        }

        // Embargo start.
        if (empty($rawData['embargo_start_update'])) {
            // Nothing to do.
        } elseif ($rawData['embargo_start_update'] === 'remove') {
            $processData['o-access:embargo_start'] = null;
        } elseif ($rawData['embargo_start_update'] === 'set') {
            $embargoStart = $rawData['embargo_start_date'] ?? null;
            $embargoStart = trim((string) $embargoStart) ?: null;
            if ($embargoStart) {
                $embargoStart .= 'T' . (empty($rawData['embargo_start_time']) ? '00:00:00' : $rawData['embargo_start_time'] . ':00');
            }
            $processData['o-access:embargo_start'] = $embargoStart;
        }

        // Embargo end.
        if (empty($rawData['embargo_end_update'])) {
            // Nothing to do.
        } elseif ($rawData['embargo_end_update'] === 'remove') {
            $processData['o-access:embargo_end'] = null;
        } elseif ($rawData['embargo_end_update'] === 'set') {
            $embargoEnd = $rawData['embargo_end_date'] ?? null;
            $embargoEnd = trim((string) $embargoEnd) ?: null;
            if ($embargoEnd) {
                $embargoEnd .= 'T' . (empty($rawData['embargo_end_time']) ? '23:59:59' : $rawData['embargo_end_time'] . ':59');
            }
            $processData['o-access:embargo_end'] = $embargoEnd;
        }

        $settings = $services->get('Omeka\Settings');
        $accessViaProperty = (bool) $settings->get('access_property');
        if ($accessViaProperty) {
            // In property mode, the batch access fieldset does nothing: the
            // level and embargo are edited as property values, whose save
            // triggers the recompute through the normal resource events.
            $needProcess = false;
        } else {
            $needProcess = !empty($processData['o-access:level'])
                || array_key_exists('o-access:embargo_start', $processData)
                || array_key_exists('o-access:embargo_end', $processData);
        }

        if ($needProcess) {
            $this->getServiceLocator()->get('Omeka\Logger')->info(
                "Cleaned params used for Access:\n{json}", // @translate
                ['json' => $processData]
            );
            $processData = [
                'is_batch_process' => true,
            ] + $processData;
            $data['access'] = $processData;
        } else {
            unset($data['access']);
        }

        $request->setContent($data);
    }

    public function handleBatchUpdatePost(Event $event): void
    {
        /**
         * @var \Doctrine\ORM\EntityManager $entityManager
         * @var \Omeka\Entity\Resource $resource
         * @var \Omeka\Api\Request $request
         * @var \Omeka\Api\Response $response
         * @var \Omeka\Settings\Settings $settings
         */
        // The data are already checked during preprocess.
        $request = $event->getParam('request');
        $data = $request->getValue('access');

        if (!$data) {
            return;
        }

        $level = array_key_exists('o-access:level', $data) ? $data['o-access:level'] : false;
        $embargoStart = array_key_exists('o-access:embargo_start', $data) ? $data['o-access:embargo_start'] : false;
        $embargoEnd = array_key_exists('o-access:embargo_end', $data) ? $data['o-access:embargo_end'] : false;

        // Check if a process is needed (normally already done).
        $processCurrentResource = $level !== false || $embargoStart !== false || $embargoEnd !== false;
        if (!$processCurrentResource) {
            return;
        }

        $response = $event->getParam('response');

        $resources = $response->getContent();
        if (!count($resources)) {
            return;
        }

        $ids = [];
        foreach ($resources as $resource) {
            $ids[] = $resource->getId();
        }

        // Use the ids of the response: rights and errors are checked.
        // Doctrine does not allow to do an "insert on duplicate", so two ways:
        // - Use a direct sql on the ids of the response, since rights and
        //   errors are checked.
        // - Get existing access statuses and update them, then create new ones.

        $services = $this->getServiceLocator();
        $entityManager = $services->get('Omeka\EntityManager');

        $accessStatuses = $entityManager->getRepository(AccessStatus::class)->findBy(['id' => $resources]);
        if ($accessStatuses) {
            $existingIds = [];
            foreach ($accessStatuses as $accessStatus) {
                $existingIds[] = $accessStatus->getIdResource();
            }
            if ($processCurrentResource) {
                // The batch edit writes the admin decision to the "set"
                // columns; the effective columns are recomputed below.
                $qb = $entityManager->createQueryBuilder();
                $expr = $qb->expr();
                $qb
                    ->update(AccessStatus::class, 'access_status')
                    ->where($expr->in('access_status.id', $existingIds));
                if ($level !== false) {
                    $qb
                        ->set('access_status.levelSet', ':level')
                        ->setParameter('level', $level, \Doctrine\DBAL\ParameterType::STRING);
                }
                if ($embargoStart !== false) {
                    $qb
                        ->set('access_status.embargoStartSet', ':embargo_start')
                        ->setParameter('embargo_start', $embargoStart, $embargoStart ? \Doctrine\DBAL\ParameterType::STRING : \Doctrine\DBAL\ParameterType::NULL);
                }
                if ($embargoEnd !== false) {
                    $qb
                        ->set('access_status.embargoEndSet', ':embargo_end')
                        ->setParameter('embargo_end', $embargoEnd, $embargoEnd ? \Doctrine\DBAL\ParameterType::STRING : \Doctrine\DBAL\ParameterType::NULL);
                }
                $qb->getQuery()->execute();
                // Refresh entity manager cache after update via query.
                foreach ($accessStatuses as $accessStatus) {
                    $entityManager->refresh($accessStatus);
                }
            }
        }

        $remainingIds = isset($existingIds) ? array_diff($ids, $existingIds) : $ids;
        if ($remainingIds) {
            foreach ($remainingIds as $id) {
                $resource = $entityManager->find(Resource::class, $id);
                $accessStatus = new AccessStatus();
                $accessStatus
                    ->setId($resource)
                    ->setLevelSet($level ?: AccessStatus::FREE)
                    ->setLevel($level ?: AccessStatus::FREE)
                    ->setEmbargoStartSet($embargoStart ?: null)
                    ->setEmbargoEndSet($embargoEnd ?: null);
                $entityManager->persist($accessStatus);
            }
            // In post, the flush is possible and required anyway.
            $entityManager->flush();
        }

        // Recompute the effective columns of every edited resource and its
        // subtree, so the cascade is applied immediately. Non destructive
        // (the "set" columns are never touched by the recompute).
        /** @var \Access\Stdlib\AccessCascade $cascade */
        $cascade = $services->get(\Access\Stdlib\AccessCascade::class);
        foreach ($resources as $resource) {
            $resourceName = $resource->getResourceName();
            if ($resourceName === 'item_sets') {
                $cascade->recomputeItemSet($resource->getId());
            } elseif ($resourceName === 'items') {
                $cascade->recomputeItem($resource->getId());
            } else {
                $cascade->recomputeMedia($resource->getId());
            }
        }
        $cascade->triggerUpdated();
    }

    /**
     * Create access status according to resource add request.
     *
     * The access status is decorrelated from the visibility since version 3.4.17.
     */
    public function handleCreateUpdateResource(Event $event): void
    {
        /**
         * @var \Doctrine\ORM\EntityManager $entityManager
         * @var \Omeka\Entity\Resource $resource
         * @var \Omeka\Api\Request $request
         */
        $request = $event->getParam('request');
        $resourceData = $request->getContent();

        if (!empty($resourceData['access']['is_batch_process'])) {
            return;
        }

        // This is an api-post event, so id is ready and checks are done.
        $resource = $event->getParam('response')->getContent();
        $resourceName = $resource->getResourceName();

        // Just to clarify.
        $accessData = array_intersect_key($resourceData['access'] ?? [], [
            'o-access:level' => null,
            'o-access:embargo_start' => null,
            'o-access:embargo_end' => null,
            // Related to the form.
            'embargo_start_date' => null,
            'embargo_start_time' => null,
            'embargo_end_date' => null,
            'embargo_end_time' => null,
            // Related to previous process.
            'is_batch_process' => null,
        ]);

        // Manage the resource own status, then recompute its subtree (done
        // inside manageAccessStatusForResource).
        $this->manageAccessStatusForResource($resource, $accessData);

        // Create the access statuses for new medias: there is no api event
        // during media creation via item. Each new media gets a free own status
        // and its effective level is recomputed from the item, so it inherits a
        // stricter item/item set level automatically.
        if ($resourceName === 'items') {
            $services = $this->getServiceLocator();
            $entityManager = $services->get('Omeka\EntityManager');
            $isUpdate = $event->getName() === 'api.update.post';
            foreach ($resource->getMedia() as $media) {
                // Don't touch a media that already has a status during update.
                // Use find, not getReference(), because getReference() may
                // return a proxy, so the check is always true with it.
                if ($isUpdate && $entityManager->find(AccessStatus::class, $media->getId())) {
                    continue;
                }
                $this->manageAccessStatusForResource($media, $accessData);
            }
        }

        $this->getServiceLocator()->get(\Access\Stdlib\AccessCascade::class)->triggerUpdated();
    }

    protected function manageAccessStatusForResource(Resource $resource, array $accessData): void
    {
        /**
         * @var \Doctrine\ORM\EntityManager $entityManager
         * @var \Omeka\Entity\Resource $resource
         * @var \Omeka\Settings\Settings $settings
         */
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $entityManager = $services->get('Omeka\EntityManager');

        $resourceId = $resource->getId();
        $resourceName = $resource->getResourceName();

        // Get current access if any.
        $accessStatus = $resourceId ? $entityManager->find(AccessStatus::class, $resourceId) : null;
        if (!$accessStatus) {
            $accessStatus = new AccessStatus();
            // Both the set (admin decision) and the effective (materialized
            // cascade) levels are required. They start free; the effective one
            // is recomputed below from the hierarchy.
            $accessStatus
                ->setId($resource)
                ->setLevelSet(AccessStatus::FREE)
                ->setLevel(AccessStatus::FREE);
            // The persist may be needed early when adding a media to an item
            // via a backgrund process (see BulkImport).
            $entityManager->persist($resource);
            $entityManager->persist($accessStatus);
        }

        // TODO Make the access status editable via api (already possible via the key "o-access:level" anyway).
        // Request "isPartial" does not check "should hydrate" for properties,
        // so properties are always managed, but not access keys.

        $accessViaProperty = (bool) $settings->get('access_property');
        if ($accessViaProperty) {
            // Always update access resource, whatever property is new or not,
            // so don't use submitted resourceData, but the json because here,
            // the resource is already stored.
            /**
             * @var \Omeka\Api\Adapter\AbstractResourceEntityAdapter $adapter
             * @var \Omeka\Api\Representation\AbstractResourceEntityRepresentation $representation
             */
            $adapter = $services->get('Omeka\ApiAdapterManager')->get($resource->getResourceName());
            $representation = $adapter->getRepresentation($resource);
            // In property mode, the property value is the admin decision on
            // THIS resource: it maps to the "set" columns. Inheritance is no
            // longer read manually from the parent item here; the cascade
            // materializes the effective level dynamically, so a media without
            // its own property follows its item automatically and keeps
            // following it when the item level changes.
            $levelProperty = $accessViaProperty ? $settings->get('access_property_level') : null;
            if ($levelProperty) {
                $levelIsSet = true;
                $accessLevels = array_intersect_key(array_replace(AccessStatusRepresentation::LEVELS, $settings->get('access_property_levels', [])), AccessStatusRepresentation::LEVELS);
                $levelValue = $representation->value($levelProperty);
                $levelVal = $levelValue ? array_search((string) $levelValue->value(), $accessLevels) : null;
                $level = $levelVal ?: AccessStatus::FREE;
                $levelType = $levelValue ? $levelValue->type() : null;
            }
            $embargoStartProperty = $accessViaProperty ? $settings->get('access_property_embargo_start') : null;
            $embargoEndProperty = $accessViaProperty ? $settings->get('access_property_embargo_end') : null;
            $isSingleEmbargoProperty = $embargoStartProperty === $embargoEndProperty;
            $dataTypeManager = $services->get('Omeka\DataTypeManager');
            $edtf = $dataTypeManager->has('edtf') ? $dataTypeManager->get('edtf') : null;
            if ($embargoStartProperty) {
                $embargoStartIsSet = true;
                $embargoStartValue = $representation->value($embargoStartProperty);
                $embargoStartVal = $embargoStartValue ? (string) $embargoStartValue->value() : null;
                $embargoStartType = $embargoStartValue ? $embargoStartValue->type() : null;
                $embargoStart = $embargoStartVal
                    ? EmbargoValue::date($embargoStartVal, false, $isSingleEmbargoProperty, $embargoStartType === 'edtf' ? $edtf : null)
                    : null;
            }
            if ($embargoEndProperty) {
                $embargoEndIsSet = true;
                $embargoEndValue = $representation->value($embargoEndProperty);
                $embargoEndVal = $embargoEndValue ? (string) $embargoEndValue->value() : null;
                $embargoEndType = $embargoEndValue ? $embargoEndValue->type() : null;
                $embargoEnd = $embargoEndVal
                    ? EmbargoValue::date($embargoEndVal, true, $isSingleEmbargoProperty, $embargoEndType === 'edtf' ? $edtf : null)
                    : null;
            }
            $accessStatusValues = [
                'o-access:level' => ['value' => $level, 'type' => $levelType],
                'o-access:embargo_start' => ['value' => $embargoStartVal, 'type' => $embargoStartType],
                'o-access:embargo_end' => ['value' => $embargoEndVal, 'type' => $embargoEndType],
            ];
        } else {
            $levelIsSet = array_key_exists('o-access:level', $accessData);
            $level = $accessData['o-access:level'] ?? null;
            // The process via resource form returns two keys (date and time),
            // but the background process use the right key.
            $embargoStartIsSet = array_key_exists('o-access:embargo_start', $accessData);
            $embargoStart = $accessData['o-access:embargo_start'] ?? null;
            // No standard keys means a form process.
            // Merge date and time used in advanced tab of resource form.
            if (!$embargoStartIsSet) {
                $embargoStartIsSet = array_key_exists('embargo_start_date', $accessData);
                $embargoStart = $accessData['embargo_start_date'] ?? null;
                $embargoStart = trim((string) $embargoStart) ?: null;
                if ($embargoStart) {
                    $embargoStart .= 'T' . (empty($accessData['embargo_start_time']) ? '00:00:00' : $accessData['embargo_start_time'] . ':00');
                }
            }
            $embargoEndIsSet = array_key_exists('o-access:embargo_end', $accessData);
            $embargoEnd = $accessData['o-access:embargo_end'] ?? null;
            if (!$embargoEndIsSet) {
                $embargoEndIsSet = array_key_exists('embargo_end_date', $accessData);
                $embargoEnd = $accessData['embargo_end_date'] ?? null;
                $embargoEnd = trim((string) $embargoEnd) ?: null;
                if ($embargoEnd) {
                    $embargoEnd .= 'T' . (empty($accessData['embargo_end_time']) ? '23:59:59' : $accessData['embargo_end_time'] . ':59');
                }
            }
            $accessStatusValues = [];
        }

        // Keep the database consistent instead of filling a bad value.
        // Update access level and embargo only when the keys are set.

        // The admin decision is written to the "set" columns. The effective
        // columns (level, embargo) are recomputed from the hierarchy below.

        if (!empty($levelIsSet)) {
            // Default level is free.
            if (!in_array($level, AccessStatusRepresentation::LEVELS)) {
                $level = AccessStatus::FREE;
            }
            // FIXME An issue occurred when storing text content in a property of pdf media in module ExtractOcr not in front-end job: the media does not exist yet, so cannot be updated.
            $accessStatus->setLevelSet($level);
        }

        if (!empty($embargoStartIsSet)) {
            try {
                $embargoStart = empty($embargoStart) ? null : new DateTime($embargoStart);
            } catch (\Throwable $e) {
                $embargoStart = null;
            }
            $accessStatus->setEmbargoStartSet($embargoStart);
        }

        if (!empty($embargoEndIsSet)) {
            try {
                $embargoEnd = empty($embargoEnd) ? null : new DateTime($embargoEnd);
            } catch (\Throwable $e) {
                $embargoEnd = null;
            }
            $accessStatus->setEmbargoEndSet($embargoEnd);
        }

        $entityManager->persist($accessStatus);

        // Flush a single entity is required in batch update, but a deprecation
        // warning occurs, so use the unit of work.
        // In hydrate post, most of the checks are done, except files anyway.
        // $entityManager->flush($accessStatus);
        if (!$entityManager->isOpen()) {
            return;
        }
        $entityManager->getUnitOfWork()->commit($accessStatus);

        // Recompute the effective columns of this resource and everything it
        // contains, so the inheritance item set > item > media is applied
        // immediately. This replaces the former "apply recursive" propagation:
        // the cascade is now automatic and non destructive (it never touches
        // the "set" columns). The recompute is a quick set-based SQL.
        /** @var \Access\Stdlib\AccessCascade $cascade */
        $cascade = $services->get(\Access\Stdlib\AccessCascade::class);
        if ($resourceName === 'item_sets') {
            $cascade->recomputeItemSet($resourceId);
        } elseif ($resourceName === 'items') {
            $cascade->recomputeItem($resourceId);
        } else {
            $cascade->recomputeMedia($resourceId);
        }
    }

    /**
     * Add a tab to section navigation (show has no "advanced tab").
     */
    public function addAccessTab(Event $event): void
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $accessModes = $settings->get('access_modes') ?: [];
        if (!array_intersect($accessModes, ['user', 'email', 'token'])) {
            return;
        }
        $sectionNav = $event->getParam('section_nav');
        $sectionNav['access'] = 'Access'; // @translate
        $event->setParam('section_nav', $sectionNav);
    }

    /**
     * Display a partial for a resource.
     */
    public function addAccessListAndForm(Event $event): void
    {
        /**
         * @var \Omeka\Api\Request $request
         * @var \Access\Mvc\Controller\Plugin\AccessStatus $accessStatusForResource
         * @var \Omeka\Api\Representation\AbstractResourceEntityRepresentation $resource
         */
        $view = $event->getTarget();
        $services = $this->getServiceLocator();
        $plugins = $services->get('ControllerPluginManager');
        $api = $plugins->get('api');
        $settings = $services->get('Omeka\Settings');
        $messenger = $plugins->get('messenger');
        $accessStatusForResource = $plugins->get('accessStatus');

        $accessModes = $settings->get('access_modes') ?: [];
        if (!array_intersect($accessModes, ['user', 'email', 'token'])) {
            return;
        }

        $resource = $view->resource;
        $accessStatus = $accessStatusForResource($resource, true);

        $formOptions = [
            'full_access' => (bool) $settings->get('access_full'),
            'resource_id' => $resource->id(),
            'resource_type' => $resource->resourceName(),
            'request_status' => AccessRequest::STATUS_ACCEPTED,
        ];
        /** @var \Access\Form\Admin\AccessRequestForm $form */
        $form = $services->get('FormElementManager')
            ->get(\Access\Form\Admin\AccessRequestForm::class, $formOptions)
            ->setOptions($formOptions);

        /**
         * @see \Access\Controller\Admin\RequestController::editAction()
         * @var \Laminas\Mvc\MvcEvent $mvcEvent
         * @var \Laminas\Http\PhpEnvironment\Request $httpRequest
         */
        $request = $services->get('Request');
        if ($request->isPost()) {
            $params = $plugins->get('params');
            $post = $params->fromPost();
            $form->setData($post);
            // TODO Fix issue with date time.
            if (@$form->isValid()) {
                $data = $form->getData();
                $data['o:resource'] = is_array($data['o:resource'])
                    ? array_filter($data['o:resource'])
                    : array_filter(explode(' ', preg_replace('~[^\d]~', ' ', $data['o:resource'])));
                $date = $data['o-access:start-date'] ?? null;
                $date = trim((string) $date) ?: null;
                if ($date) {
                    $date .= 'T' . (empty($data['o-access:start-time']) ? '00:00:00' : $data['o-access:start-time'] . ':00');
                }
                $data['o-access:start'] = $date;
                $date = $data['o-access:end-date'] ?? null;
                $date = trim((string) $date) ?: null;
                if ($date) {
                    $date .= 'T' . (empty($data['o-access:end-time']) ? '23:59:59' : $data['o-access:end-time'] . ':59');
                }
                $data['o-access:end'] = $date;
                if (!$data['o:user'] && !$data['o:email'] && !$data['o-access:token']) {
                    $message = new PsrMessage(
                        'You should set either a user or an email or check box for token.', // @translate
                    );
                    $messenger->addError($message);
                } else {
                    unset(
                        $data['csrf'],
                        $data['submit'],
                        $data['o-access:start-date'],
                        $data['o-access:start-time'],
                        $data['o-access:end-date'],
                        $data['o-access:end-time']
                    );
                    if ($data['o:user']) {
                        $data['o:email'] = null;
                        $data['o-access:token'] = null;
                    } elseif ($data['o:email']) {
                        $data['o-access:token'] = null;
                    } else {
                        $data['o-access:token'] = substr(strtr(base64_encode(random_bytes(128)), ['+' => '', '/' => '', '=' => '']), 0, 16);
                    }
                    $response = $api($form)->create('access_requests', $data);
                    if ($response) {
                        $message = new PsrMessage(
                            'Access request successfully created.', // @translate
                        );
                        $messenger->addSuccess($message);
                    }
                    // Reinit the form for a new request.
                    $form = $services->get('FormElementManager')
                        ->get(\Access\Form\Admin\AccessRequestForm::class, $formOptions)
                        ->setOptions($formOptions);
                }
            } else {
                $messenger->addFormErrors($form);
            }
        }

        $accessRequests = $api->search('access_requests', ['resource_id' => $resource->id()])->getContent();
        $requestHtml = $view->partial('common/access-request-list', [
            'resource' => $resource,
            'accessStatus' => $accessStatus,
            'accessRequests' => $accessRequests,
        ]);

        // Admin request form.
        $requestForm = $view->partial('common/access-request-form', [
            'resource' => $resource,
            'accessStatus' => $accessStatus,
            'requestForm' => $form,
        ]);

        $html = <<<'HTML'
            <div id="access" class="section">
                %1$s
                %2$s
            </div>
            HTML;
        echo sprintf($html, $requestHtml, $requestForm);
    }

    public function addResourceFormElements(Event $event): void
    {
        /**
         * @var \Omeka\Api\Request $request
         * @var \Omeka\Settings\Settings $settings
         * @var \Laminas\View\Renderer\PhpRenderer $view
         * @var \Omeka\Api\Representation\AbstractResourceEntityRepresentation $resource
         * @var \Access\Entity\AccessStatus $accessStatus
         * @var \Access\Mvc\Controller\Plugin\AccessStatus $accessStatusForResource
         */
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');

        $accessViaProperty = (bool) $settings->get('access_property');
        $showInAdvancedTab = !$accessViaProperty || $settings->get('access_property_show_in_advanced_tab');

        $view = $event->getTarget();
        $plugins = $services->get('ControllerPluginManager');
        $accessStatusForResource = $plugins->get('accessStatus');

        $assetUrl = $view->plugin('assetUrl');
        $view->headLink()
            ->appendStylesheet($assetUrl('css/common-dialog-admin.css', 'Common'))
            ->appendStylesheet($assetUrl('css/access-admin.css', 'Access'));

        // Get current access if any. The form edits the admin decision, so it
        // is pre-filled from the "set" columns, not from the effective ones: an
        // item that is reserved only because its item set is reserved shows its
        // own level (free), not the inherited one, so saving it does not freeze
        // an inherited level into an explicit decision.
        $resource = $view->vars()->offsetGet('resource');
        $accessStatus = $accessStatusForResource($resource);
        if ($accessStatus) {
            $level = $accessStatus->getLevelSet();
            $embargoStart = $accessStatus->getEmbargoStartSet();
            $embargoEnd = $accessStatus->getEmbargoEndSet();
        } else {
            $level = null;
            $embargoStart = null;
            $embargoEnd = null;
        }

        $valueOptions = [
            AccessStatus::FREE => 'Free', // @translate'
            AccessStatus::RESERVED => 'Reserved', // @translate
            AccessStatus::PROTECTED => 'Protected', // @translate
            AccessStatus::FORBIDDEN => 'Forbidden', // @translate
        ];
        // There is no difference between reserved and protected when only the
        // file is protected.
        $fullAccess = (bool) $settings->get('access_full');
        if (!$fullAccess) {
            unset($valueOptions[AccessStatus::PROTECTED]);
            if ($level === AccessStatus::PROTECTED) {
                $level = AccessStatus::RESERVED;
            }
        }

        $levelElement = new \Common\Form\Element\OptionalRadio('access[o-access:level]');
        $levelElement
            ->setLabel('Access level') // @translate
            ->setValueOptions($valueOptions)
            ->setAttributes([
                'id' => 'o-access-level',
                'value' => $level,
                'disabled' => $accessViaProperty ? 'disabled' : false,
            ]);

        // Html element "datetime" is deprecated and "datetime-local" requires
        // time, even with a pattern, so use elements date and time to avoid js.
        // TODO Create a full form element with view for standard date + time.

        $embargoStartElementDate = new \Laminas\Form\Element\Date('access[embargo_start_date]');
        $embargoStartElementDate
            ->setLabel('Embargo start') // @translate
            ->setAttributes([
                'id' => 'o-access-embargo-start-date',
                'value' => $embargoStart ? $embargoStart->format('Y-m-d') : '',
                'disabled' => $accessViaProperty ? 'disabled' : false,
            ]);
        $embargoStartElementTime = new \Laminas\Form\Element\Time('access[embargo_start_time]');
        $embargoStartElementTime
            ->setLabel(' ')
            ->setAttributes([
                'id' => 'o-access-embargo-start-time',
                'value' => $embargoStart ? $embargoStart->format('H:i') : '',
                'disabled' => $accessViaProperty ? 'disabled' : false,
            ]);

        $embargoEndElementDate = new \Laminas\Form\Element\Date('access[embargo_end_date]');
        $embargoEndElementDate
            ->setLabel('Embargo end') // @translate
            ->setAttributes([
                'id' => 'o-access-embargo-end-date',
                'value' => $embargoEnd ? $embargoEnd->format('Y-m-d') : '',
                'disabled' => $accessViaProperty ? 'disabled' : false,
            ]);
        $embargoEndElementTime = new \Laminas\Form\Element\Time('access[embargo_end_time]');
        $embargoEndElementTime
            ->setLabel('Embargo end') // @translate
            ->setAttributes([
                'id' => 'o-access-embargo-end-time',
                'value' => $embargoEnd ? $embargoEnd->format('H:i') : '',
                'disabled' => $accessViaProperty ? 'disabled' : false,
            ]);

        if ($accessViaProperty) {
            $levelProperty = $settings->get('access_property_level');
            $levelElement
                ->setLabel(sprintf('Access level (managed via property %s)', $levelProperty)); // @translate
            $embargoStartProperty = $settings->get('access_property_embargo_start');
            $embargoStartElementDate
                ->setLabel(sprintf('Embargo start (managed via property %s)', $embargoStartProperty)); // @translate
            $embargoEndProperty = $settings->get('access_property_embargo_end');
            $embargoEndElementDate
                ->setLabel(sprintf('Embargo end (managed via property %s)', $embargoEndProperty)); // @translate
        }

        // No "copy to items/medias" control anymore: the level set on an item
        // set or an item cascades automatically to the effective level of its
        // children, so there is nothing to copy. A media keeps its own level
        // and still inherits a stricter ancestor level dynamically.

        if ($showInAdvancedTab) {
            echo $view->formRow($levelElement);
            echo preg_replace('~<div class="inputs">(\s*.*\s*)</div>~mU', '<div class="inputs">$1' . $view->formTime($embargoStartElementTime) . '</div>', $view->formRow($embargoStartElementDate));
            echo preg_replace('~<div class="inputs">(\s*.*\s*)</div>~mU', '<div class="inputs">$1' . $view->formTime($embargoEndElementTime) . '</div>', $view->formRow($embargoEndElementDate));
        }
    }

    public function handleViewShowAfter(Event $event): void
    {
        /**
         * @var \Laminas\View\Renderer\PhpRenderer $view
         * @var \Omeka\Api\Representation\AbstractResourceEntityRepresentation $resource
         * @var \Omeka\Settings\Settings $settings
         * @var \Omeka\View\Helper\I18n $i18n
         * @var \Access\Entity\AccessStatus $accessStatus
         * @var \Access\Mvc\Controller\Plugin\AccessStatus $accessStatusForResource
         */
        $services = $this->getServiceLocator();
        $plugins = $services->get('ControllerPluginManager');

        $view = $event->getTarget();
        $vars = $view->vars();

        $resource = $vars->offsetGet('resource');
        if (!$resource) {
            return;
        }
        $accessStatusForResource = $plugins->get('accessStatus');
        $accessStatus = $accessStatusForResource($resource, true);

        echo $view->partial('common/access-status', [
            'resource' => $resource,
            'accessStatus' => $accessStatus,
        ]);
    }

    public function handleViewBrowseAfterItem(Event $event): void
    {
        // Note: there is no item-set show, but a special case for items browse.
        $services = $this->getServiceLocator();
        $placements = $services->get('Omeka\Settings\Site')->get('access_placement', []);
        if (!in_array('browse/items', $placements)) {
            return;
        }
        $view = $event->getTarget();
        echo $view->accessRequest($view->items);
    }

    public function handleViewBrowseAfterItemSet(Event $event): void
    {
        $services = $this->getServiceLocator();
        $placements = $services->get('Omeka\Settings\Site')->get('access_placement', []);
        if (!in_array('browse/item_sets', $placements)) {
            return;
        }
        $view = $event->getTarget();
        echo $view->accessRequest($view->itemSets);
    }

    public function handleViewShowAfterItem(Event $event): void
    {
        $services = $this->getServiceLocator();
        $currentTheme = $services->get('Omeka\Site\ThemeManager')->getCurrentTheme();
        if (method_exists($currentTheme, 'isConfigurableResourcePageBlocks') && $currentTheme->isConfigurableResourcePageBlocks()) {
            return;
        }
        $placements = $services->get('Omeka\Settings\Site')->get('access_placement', []);
        if (!in_array('after/items', $placements)) {
            return;
        }
        $view = $event->getTarget();
        $resources = [$view->item];
        $resources += $view->item->media();
        echo $view->accessRequest($resources);
    }

    public function handleViewShowAfterMedia(Event $event): void
    {
        $services = $this->getServiceLocator();
        $currentTheme = $services->get('Omeka\Site\ThemeManager')->getCurrentTheme();
        if (method_exists($currentTheme, 'isConfigurableResourcePageBlocks') && $currentTheme->isConfigurableResourcePageBlocks()) {
            return;
        }
        $placements = $services->get('Omeka\Settings\Site')->get('access_placement', []);
        if (!in_array('after/media', $placements)) {
            return;
        }
        $view = $event->getTarget();
        $resources = [$view->media->item(), $view->media];
        echo $view->accessRequest($resources);
    }

    public function handleViewShowAfterItemSet(Event $event): void
    {
        $services = $this->getServiceLocator();
        $currentTheme = $services->get('Omeka\Site\ThemeManager')->getCurrentTheme();
        if (method_exists($currentTheme, 'isConfigurableResourcePageBlocks') && $currentTheme->isConfigurableResourcePageBlocks()) {
            return;
        }
        $placements = $services->get('Omeka\Settings\Site')->get('access_placement', []);
        if (!in_array('after/item_sets', $placements)) {
            return;
        }
        $view = $event->getTarget();
        $resources = [$view->itemSet];
        echo $view->accessRequest($resources);
    }

    /**
     * Helper to build search queries.
     */
    public function handleApiSearchQuery(Event $event): void
    {
        /**
         * @var \Doctrine\ORM\QueryBuilder $qb
         * @var \Omeka\Api\Adapter\AbstractResourceEntityAdapter $adapter
         * @var \Omeka\Api\Request $request
         * @var array $query
         */
        $request = $event->getParam('request');
        $query = $request->getContent();

        if (!empty($query['access'])) {
            $adapter = $event->getTarget();
            $qb = $event->getParam('queryBuilder');
            $expr = $qb->expr();

            // Handle single or multiple access levels.
            $accessLevels = is_array($query['access']) ? $query['access'] : [$query['access']];
            $accessLevels = array_intersect($accessLevels, AccessStatusRepresentation::LEVELS);

            if ($accessLevels) {
                // Normally, all resources have a status. Else, a resource
                // without status is free.
                $accessStatusAlias = $adapter->createAlias();
                $levelAlias = $adapter->createAlias();
                $qb
                    ->leftJoin(
                        AccessStatus::class,
                        $accessStatusAlias,
                        \Doctrine\ORM\Query\Expr\Join::WITH,
                        "$accessStatusAlias.id = omeka_root.id"
                    )
                    ->setParameter($levelAlias, array_values($accessLevels), Connection::PARAM_STR_ARRAY);
                $condition = $expr->in("$accessStatusAlias.level", ":$levelAlias");
                $qb->andWhere(in_array(AccessStatus::FREE, $accessLevels, true)
                    ? $expr->orX($condition, $expr->isNull("$accessStatusAlias.id"))
                    : $condition);
            } else {
                // A way to return no value when the query has bad argument.
                $qb
                    ->andWhere('"no" = "access"');
            }
        }
    }

    public function handleViewAdvancedSearch(Event $event): void
    {
        $partials = $event->getParam('partials');
        $partials[] = 'common/advanced-search/access';
        $event->setParam('partials', $partials);
    }

    /**
     * Complete the list of search filters for the browse page.
     */
    public function filterSearchFilters(Event $event): void
    {
        $filters = $event->getParam('filters');
        $query = $event->getParam('query', []);

        if (isset($query['access']) && $query['access'] !== '' && $query['access'] !== []) {
            $services = $this->getServiceLocator();
            $translator = $services->get('MvcTranslator');
            $settings = $services->get('Omeka\Settings');
            $values = is_array($query['access']) ? $query['access'] : [$query['access']];
            $values = array_filter($values);
            if ($values) {
                $filterLabel = $translator->translate('Access'); // @translate
                $accessViaProperty = (bool) $settings->get('access_property');
                $accessLevels = $accessViaProperty
                    ? $settings->get('access_property_levels', AccessStatusRepresentation::LEVELS)
                    : AccessStatusRepresentation::LEVELS;
                $displayValues = [];
                foreach ($values as $value) {
                    if (isset($accessLevels[$value])) {
                        $displayValues[] = $accessViaProperty
                            ? $accessLevels[$value]
                            : $translator->translate($accessLevels[$value]);
                    } else {
                        $displayValues[] = $translator->translate($value);
                    }
                }
                $filters[$filterLabel][] = implode(', ', $displayValues);
            }
        }

        $event->setParam('filters', $filters);
    }

    public function handleGuestWidgets(Event $event): void
    {
        $widgets = $event->getParam('widgets');
        $viewHelpers = $this->getServiceLocator()->get('ViewHelperManager');
        $translate = $viewHelpers->get('translate');
        $partial = $viewHelpers->get('partial');

        $widget = [];
        $widget['label'] = $translate('Access requests'); // @translate
        $widget['content'] = $partial('guest/site/guest/widget/access-requests');
        $widgets['access'] = $widget;

        $event->setParam('widgets', $widgets);
    }

    public function addAdminResourceHeaders(Event $event): void
    {
        $view = $event->getTarget();
        $assetUrl = $view->plugin('assetUrl');
        $view->headLink()
            ->appendStylesheet($assetUrl('css/common-dialog-admin.css', 'Common'))
            ->appendStylesheet($assetUrl('css/access-admin.css', 'Access'));
        $view->headScript()
            ->appendFile($assetUrl('js/common-dialog.js', 'Common'), 'text/javascript', ['defer' => 'defer'])
            ->appendFile($assetUrl('js/access-admin.js', 'Access'), 'text/javascript', ['defer' => 'defer']);
    }

    public function formAddElementsResourceBatchUpdateForm(Event $event): void
    {
        /**
         * @var \Omeka\Settings\Settings $settings
         * @var \Omeka\Form\ResourceBatchUpdateForm $form
         * @var \Access\Form\Admin\BatchEditFieldset $fieldset
         */
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');

        $form = $event->getTarget();
        $formElementManager = $services->get('FormElementManager');

        $fieldset = $formElementManager->get(BatchEditFieldset::class, [
            'full_access' => (bool) $settings->get('access_full'),
            'resource_type' => $event->getTarget()->getOption('resource_type'),
            'access_via_property' => (bool) $settings->get('access_property'),
        ]);

        $form->add($fieldset);
    }

    /**
     * Form filters shouldn't be needed.
     *
     * @todo To be removed.
     */
    public function formAddInputFiltersResourceBatchUpdateForm(Event $event): void
    {
        /** @var \Laminas\InputFilter\InputFilterInterface $inputFilter */
        $accessViaProperty = (bool) $this->getServiceLocator()->get('Omeka\Settings')->get('access_property');
        if ($accessViaProperty) {
            return;
        }

        $inputFilter = $event->getParam('inputFilter');
        $inputFilter
            ->get('access')
            ->add([
                'name' => 'o-access:level',
                'required' => false,
            ])
            ->add([
                'name' => 'embargo_start_update',
                'required' => false,
            ])
            ->add([
                'name' => 'embargo_start_date',
                'required' => false,
            ])
            ->add([
                'name' => 'embargo_start_time',
                'required' => false,
            ])
            ->add([
                'name' => 'embargo_end_update',
                'required' => false,
            ])
            ->add([
                'name' => 'embargo_end_date',
                'required' => false,
            ])
            ->add([
                'name' => 'embargo_end_time',
                'required' => false,
            ])
        ;
    }

    public function handleCron(Event $event): void
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');

        $modeLevel = $settings->get('access_embargo_ended_level', 'free');
        $modeDate = $settings->get('access_embargo_ended_date', 'keep');
        // Skip cron if both level and date are set to 'keep' (no update needed).
        if ($modeLevel === 'keep' && $modeDate === 'keep') {
            return;
        }

        $lastCron = (int) $settings->get('access_cron_last');
        $time = time();
        if ($lastCron + 86400 > $time) {
            return;
        }

        $settings->set('access_cron_last', $time);

        /** @var \Omeka\Job\Dispatcher $dispatcher */
        $dispatcher = $services->get(\Omeka\Job\Dispatcher::class);
        $dispatcher->dispatch(\Access\Job\AccessEmbargoUpdate::class);
    }

    public function handleEasyAdminJobsForm(Event $event): void
    {
        /**
         * @var \EasyAdmin\Form\CheckAndFixForm $form
         * @var \Laminas\Form\Element\Radio $process
         */
        $form = $event->getTarget();
        $fieldset = $form->get('module_tasks');

        $process = $fieldset->get('process');
        $valueOptions = $process->getValueOptions();
        $valueOptions['access_reindex'] = 'Access: Reindex resources'; // @translate
        $process->setValueOptions($valueOptions);

        // Describe the task for the check-and-fix ui (recent EasyAdmin only).
        if (method_exists($form, 'addTaskSubjects')) {
            $form->addTaskSubjects([
                'access_reindex' => [
                    'name' => 'Access: Reindex statuses', // @translate
                    'description' => 'Reindex the access status of resources.', // @translate
                    'actions' => [
                        'access_reindex' => 'Reindex', // @translate
                    ],
                ],
            ]);
        }

        // Flag it as dangerous (hidden until "Display dangerous tasks"):
        // the reindex rewrites the access status of every resource.
        if (method_exists($form, 'addDangerousTasks')) {
            $form->addDangerousTasks([
                'access_reindex',
            ]);
        }

        $fieldset
            ->add([
                'name' => 'access_reindex_settings',
                'type' => \Access\Form\Admin\AccessReindexFieldset::class,
                'options' => [
                    'label' => 'Options to reindex accesses', // @translate
                ],
                'attributes' => [
                    'class' => 'access_reindex',
                ],
            ])
        ;
    }

    public function handleEasyAdminJobs(Event $event): void
    {
        $process = $event->getParam('process');
        if ($process === 'access_reindex') {
            $params = $event->getParam('params');
            $options = $params['module_tasks']['access_reindex_settings'] ?? [];
            $event->setParam('job', \Access\Job\AccessStatusRebuild::class);
            $event->setParam('args', [
                'copy_to_properties' => !empty($options['copy_to_properties']),
            ]);
        }
    }

    /**
     * Manage the .htaccess rewrite rule for file access control.
     *
     * In read mode ($types is null): parse the .htaccess to detect current
     * protected types, sync the setting, and display status messages.
     *
     * In write mode ($types is an array): update the .htaccess rule to match
     * the requested types. An empty array removes the rule.
     *
     * @param array|null $types Null for read mode, array for write mode.
     */
    /**
     * Remove a block of the module written without end marker.
     *
     * Only the comments, the condition of the signed urls and the rules of the
     * module that follow the marker are removed, so the rules of other modules
     * or of the core are kept, even without blank line between them. The last
     * rule may end the file without new line.
     */
    protected function removeHtaccessBlockWithoutEndMarker(string $htaccess, string $marker): string
    {
        return preg_replace(
            '/' . preg_quote($marker, '/') . '\s*\n'
            . '(?:[ \t]*#[^\n]*\n)*'
            . '(?:[ \t]*RewriteCond[^\n]*access_signature[^\n]*\n)?'
            . '(?:[ \t]*RewriteRule[^\n]*(?:access\/files\/|data\/scripts\/file\.php)[^\n]*(?:\n|$))+/',
            '',
            $htaccess
        );
    }

    /**
     * Build the block of rules of the htaccess to protect the files.
     *
     * The first rule sends the signed urls to a light script, the second one
     * sends the other urls to the module.
     *
     * @see \Access\Stdlib\FileSignature
     */
    protected function htaccessBlock(array $types, string $flags): string
    {
        // The classes of the module are not loaded during upgrade.
        require_once __DIR__ . '/src/Stdlib/FileSignature.php';
        $typesPattern = implode('|', $types);
        $modulePath = is_dir(OMEKA_PATH . '/modules/Access') ? 'modules/Access' : 'composer-addons/modules/Access';
        return '# Module Access: protect files.' . "\n"
            . '# This rule is automatically managed by the module.' . "\n"
            . 'RewriteCond %{QUERY_STRING} (^|&)' . \Access\Stdlib\FileSignature::QUERY_ARG . '=' . "\n"
            . 'RewriteRule "^(?:access/)?files/(' . $typesPattern . ')/(.*)$" "' . $modulePath . '/data/scripts/file.php" [END,E=ACCESS_FILE:$1/$2]' . "\n"
            . 'RewriteRule "^files/(' . $typesPattern . ')/(.*)$" "access/files/$1/$2" [' . $flags . ']' . "\n"
            . '# /Module Access: protect files.';
    }

    protected function manageHtaccess(?array $types = null): void
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $messenger = $services->get('ControllerPluginManager')->get('messenger');

        $htaccessPath = OMEKA_PATH . '/.htaccess';
        $isWritable = is_writable($htaccessPath);
        $htaccess = file_get_contents($htaccessPath);
        if ($htaccess === false) {
            $message = new PsrMessage(
                'The file .htaccess is not readable at the root of Omeka.' // @translate
            );
            $messenger->addError($message);
            return;
        }

        $marker = '# Module Access: protect files.';
        $markerEnd = '# /Module Access: protect files.';
        $isWriteMode = $types !== null;

        // Parse existing rule to find currently protected types.
        $currentTypes = [];
        $currentFlags = null;
        $hasMarker = strpos($htaccess, $marker) !== false;
        $hasLegacyRule = false;
        if ($hasMarker) {
            // Match the RewriteRule line after the marker (skip optional
            // comment lines).
            // The rule of the signed urls is skipped.
            if (preg_match('/' . preg_quote($marker, '/') . '\s*\n(?:\s*#[^\n]*\n)*(?:\s*RewriteCond[^\n]*\n)*(?:\s*RewriteRule[^\n]*data\/scripts\/file\.php[^\n]*\n)?\s*RewriteRule\s+"\^files\/\(([^)]+)\)\/[^"]*"\s+"[^"]*"\s+\[([^\]]+)\]/', $htaccess, $matches)) {
                $currentTypes = explode('|', $matches[1]);
                $currentFlags = $matches[2];
            }
        } else {
            // Detect legacy rules (without marker) that redirect to
            // /access/files/. Match active (non-commented) RewriteRule lines.
            // Two formats: grouped `(original|large)` or individual `original`.
            $knownTypes = $this->knownFileTypes();
            // Format: files/(original|large)/ with optional flags.
            if (preg_match_all('/^\s*RewriteRule\s+.*files\/\(([^)]+)\).*\/access\/files\/[^\n\[]*(?:\[([^\]\n]+)\])?[^\n]*$/m', $htaccess, $matches)) {
                foreach ($matches[1] as $group) {
                    $currentTypes = array_merge($currentTypes, explode('|', $group));
                }
                foreach ($matches[2] as $f) {
                    if ($f !== '') {
                        $currentFlags = $currentFlags ?? $f;
                        break;
                    }
                }
                $hasLegacyRule = true;
            }
            // Format: files/original/ (individual type, no group).
            if (preg_match_all('/^\s*RewriteRule\s+["\^]*files\/(' . implode('|', $knownTypes) . ')\/.*\/access\/files\/[^\n\[]*(?:\[([^\]\n]+)\])?[^\n]*$/m', $htaccess, $matches)) {
                $currentTypes = array_merge($currentTypes, $matches[1]);
                foreach ($matches[2] as $f) {
                    if ($f !== '') {
                        $currentFlags = $currentFlags ?? $f;
                        break;
                    }
                }
                $hasLegacyRule = true;
            }
            // Keep standard types and well-formed custom types (alphanumeric
            // with hyphens); drop anything unsafe captured from the regex.
            $currentTypes = array_values(array_unique(array_filter(
                $currentTypes,
                fn ($v) => in_array($v, $knownTypes, true) || preg_match('/^[a-zA-Z0-9][-a-zA-Z0-9]*$/', $v)
            )));
        }

        // Preserve the existing RewriteRule flags (e.g. "P" behind a reverse
        // proxy) or fall back to the saved setting, then to "NC,L".
        if ($currentFlags !== null) {
            $settings->set('access_htaccess_flags', $currentFlags);
        }
        $flags = $settings->get('access_htaccess_flags') ?: 'NC,L';

        $knownStandardTypes = $this->knownFileTypes();

        // Read mode: sync setting from .htaccess state and display info.
        if (!$isWriteMode) {
            // Split detected types into standard (checkboxes) and custom
            // (text).
            $standardCurrent = array_values(array_intersect($currentTypes, $knownStandardTypes));
            $customCurrent = array_values(array_diff($currentTypes, $knownStandardTypes));

            // Do not overwrite saved settings from an empty .htaccess when the
            // file is not writable: the saved value is the user's intent that
            // the module could not apply (manual edit required).
            $savedTypes = $settings->get('access_htaccess_types', []);
            $savedCustom = (string) $settings->get('access_htaccess_custom_types', '');
            $unwritableMismatch = !$isWritable
                && empty($currentTypes)
                && (!empty($savedTypes) || $savedCustom !== '');
            if (!$unwritableMismatch) {
                $settings->set('access_htaccess_types', $standardCurrent);
                $settings->set('access_htaccess_custom_types', implode(' ', $customCurrent));
            }

            if ($hasLegacyRule && $isWritable) {
                $message = new PsrMessage(
                    'A legacy .htaccess rule protects file types "{types}" but is not managed by the module. Save the configuration to convert it to the managed format.', // @translate
                    ['types' => implode(', ', $currentTypes)]
                );
                $messenger->addWarning($message);
            } elseif ($hasLegacyRule) {
                $message = new PsrMessage(
                    'A legacy .htaccess rule protects file types "{types}" but is not managed by the module, so the signed thumbnails are slow, and the file .htaccess is not writable. Replace the legacy rule manually in the file .htaccess at the root of Omeka by the following lines:{line_break}{rule}', // @translate
                    [
                        'types' => implode(', ', $currentTypes),
                        'line_break' => '<br><pre>',
                        'rule' => htmlspecialchars($this->htaccessBlock($currentTypes, $flags)) . '</pre>',
                    ]
                );
                $message->setEscapeHtml(false);
                $messenger->addWarning($message);
            } elseif ($unwritableMismatch) {
                $wantedTypes = array_values(array_unique(array_merge(
                    $savedTypes,
                    array_filter(array_map('trim', preg_split('/[\s,|]+/', $savedCustom)))
                )));
                $exampleRule = $this->htaccessBlock($wantedTypes, $flags);
                $message = new PsrMessage(
                    'The file .htaccess is not writable, so the rule for types "{types}" set below could not be applied. Add the following lines manually in the file .htaccess at the root of Omeka, just after "RewriteEngine On":{line_break}{rule}', // @translate
                    [
                        'types' => implode(', ', $wantedTypes),
                        'line_break' => '<br><pre>',
                        'rule' => htmlspecialchars($exampleRule) . '</pre>',
                    ]
                );
                $message->setEscapeHtml(false);
                $messenger->addWarning($message);
            } elseif (empty($currentTypes)) {
                $exampleRule = $this->htaccessBlock(['original', 'large'], $flags);
                $message = new PsrMessage(
                    'No .htaccess rule is set to protect files. To control access to files, add the following lines in the file .htaccess at the root of Omeka, just after "RewriteEngine On":{line_break}{rule}', // @translate
                    [
                        'line_break' => '<br><pre>',
                        'rule' => htmlspecialchars($exampleRule) . '</pre>',
                    ]
                );
                $message->setEscapeHtml(false);
                $messenger->addError($message);
            } else {
                $message = new PsrMessage(
                    'The .htaccess rule is managed by the module and protects file types: {types}.', // @translate
                    ['types' => implode(', ', $currentTypes)]
                );
                $messenger->addSuccess($message);
                if (strpos($htaccess, 'data/scripts/file.php') === false) {
                    if ($isWritable) {
                        $messenger->addWarning(new PsrMessage(
                            'The .htaccess rule does not send the signed thumbnails to the quick script of the module. Save the configuration to update it.' // @translate
                        ));
                    } else {
                        $message = new PsrMessage(
                            'The .htaccess rule does not send the signed thumbnails to the quick script of the module, so they are slow, and the file .htaccess is not writable. Replace the block of the module manually in the file .htaccess at the root of Omeka by the following lines:{line_break}{rule}', // @translate
                            [
                                'line_break' => '<br><pre>',
                                'rule' => htmlspecialchars($this->htaccessBlock($currentTypes, $flags)) . '</pre>',
                            ]
                        );
                        $message->setEscapeHtml(false);
                        $messenger->addWarning($message);
                    }
                }
            }
            return;
        }

        // Write mode: merge standard types with custom types from setting.
        $customTypesStr = $settings->get('access_htaccess_custom_types', '');
        $customTypes = array_filter(array_map('trim', preg_split('/[\s,|]+/', $customTypesStr)));
        // Sanitize custom types: only alphanumeric and hyphens.
        $customTypes = array_filter($customTypes, fn ($v) => preg_match('/^[a-zA-Z0-9][-a-zA-Z0-9]*$/', $v));
        $allTypes = array_values(array_unique(array_merge($types, $customTypes)));

        // Build the new block (or empty if no types). The block is bounded by
        // an explicit start and end marker so removal cannot accidentally
        // swallow neighbouring rules.
        $newBlock = empty($allTypes) ? '' : $this->htaccessBlock($allTypes, $flags);

        // Nothing changed: same types and already in managed format.
        $sortedCurrent = $currentTypes;
        $sortedAll = $allTypes;
        sort($sortedCurrent);
        sort($sortedAll);
        if ($sortedCurrent === $sortedAll
            && !$hasLegacyRule
            && (!$allTypes || strpos($htaccess, $this->htaccessBlock($allTypes, $flags)) !== false)
        ) {
            $settings->set('access_htaccess_types', $types);
            return;
        }

        if (!$isWritable) {
            // Save the setting anyway so the admin sees what they want.
            $settings->set('access_htaccess_types', $types);
            if (!empty($allTypes)) {
                $message = new PsrMessage(
                    'The file .htaccess is not writable. Add the following lines manually in the file .htaccess at the root of Omeka, just after "RewriteEngine On":{line_break}{rule}', // @translate
                    [
                        'line_break' => '<br><pre>',
                        'rule' => htmlspecialchars($newBlock) . '</pre>',
                    ]
                );
                $message->setEscapeHtml(false);
                $messenger->addWarning($message);
            } else {
                $message = new PsrMessage(
                    'The file .htaccess is not writable. Remove the lines starting with "{marker}" manually from the file .htaccess at the root of Omeka.', // @translate
                    ['marker' => $marker]
                );
                $messenger->addWarning($message);
            }
            return;
        }

        // Remove existing marker block. Prefer bounded removal between explicit
        // start and end markers; fall back to the legacy "first RewriteRule
        // after marker" heuristic for blocks written before the end marker
        // existed.
        $hasEndMarker = strpos($htaccess, $markerEnd) !== false;
        if ($hasMarker && $hasEndMarker) {
            $htaccess = preg_replace(
                '/' . preg_quote($marker, '/')
                . '.*?'
                . preg_quote($markerEnd, '/')
                . '\s*\n?/s',
                '',
                $htaccess
            );
        } elseif ($hasMarker) {
            $htaccess = $this->removeHtaccessBlockWithoutEndMarker($htaccess, $marker);
        }

        // Remove legacy rules (without marker) that redirect to /access/files/.
        if ($hasLegacyRule) {
            // Remove grouped format: files/(original|large)/
            $htaccess = preg_replace('/^\s*RewriteRule\s+.*files\/\([^)]+\).*\/access\/files\/.*\n?/m', '', $htaccess);
            // Remove individual format: files/original/ or files/large/ etc.
            $knownTypes = $this->knownFileTypes();
            $htaccess = preg_replace('/^\s*RewriteRule\s+.*files\/(' . implode('|', $knownTypes) . ')\/.*\/access\/files\/.*\n?/m', '', $htaccess);
        }

        // Insert new block after "RewriteEngine On" if types are selected.
        if (!empty($newBlock)) {
            // Use preg_match + substr_replace to avoid backreference
            // interpretation of $1/$2 in the RewriteRule replacement.
            if (preg_match('/RewriteEngine\s+On\s*\n/', $htaccess, $m, PREG_OFFSET_CAPTURE)) {
                $insertPos = $m[0][1] + strlen($m[0][0]);
                $htaccess = substr_replace($htaccess, "\n" . $newBlock . "\n\n", $insertPos, 0);
            }
        }

        file_put_contents($htaccessPath, $htaccess);
        $settings->set('access_htaccess_types', $types);

        if (!empty($allTypes)) {
            $message = new PsrMessage(
                'The .htaccess rule has been updated to protect file types: {types}.', // @translate
                ['types' => implode(', ', $allTypes)]
            );
            $messenger->addSuccess($message);
        } else {
            $message = new PsrMessage(
                'The .htaccess rule for file protection has been removed.' // @translate
            );
            $messenger->addSuccess($message);
        }
    }

    protected function infoEmbargo(): void
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');

        $modeLevel = $settings->get('access_embargo_ended_level', 'free');
        $modeDate = $settings->get('access_embargo_ended_date', 'keep');

        if ($modeLevel === 'free' && $modeDate === 'clear') {
            $message = new PsrMessage(
                'According to setting, when embargo ends, the access level is set to "free" and the embargo dates are cleared.' // @translate
            );
        } elseif ($modeLevel === 'free' && $modeDate === 'keep') {
            $message = new PsrMessage(
                'According to setting, when embargo ends, the access level is set to "free" and the embargo dates are kept.' // @translate
            );
        } elseif ($modeLevel === 'under' && $modeDate === 'clear') {
            $message = new PsrMessage(
                'According to setting, when embargo ends, the access level is set to the level under ("free" for reserved, "reserved" for protected/forbidden) and the embargo dates are cleared.' // @translate
            );
        } elseif ($modeLevel === 'under' && $modeDate === 'keep') {
            $message = new PsrMessage(
                'According to setting, when embargo ends, the access level is set to the level under ("free" for reserved, "reserved" for protected/forbidden) and the embargo dates are kept.' // @translate
            );
        } elseif ($modeLevel === 'keep' && $modeDate === 'clear') {
            $message = new PsrMessage(
                'According to setting, when embargo ends, the access level is kept and the embargo dates are cleared.' // @translate
            );
        } else {
            $message = new PsrMessage(
                'According to setting, when embargo ends, the access level and the embargo dates are kept.' // @translate
            );
        }

        /** @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger */
        $messenger = $services->get('ControllerPluginManager')->get('messenger');
        $messenger->addSuccess($message);
    }

    /**
     * Warn when the folders of the module Derivative Media are not protected by
     * the rewrite rule.
     *
     * Derivative Media stores its files in its own folders (zip, pdf, alto,
     * mp3, etc.), that the default rule does not cover, since it only protects
     * the folders of Omeka. So the derivatives of a reserved file remain
     * downloadable directly, whatever the access level of the original.
     */
    /**
     * Wrap a remote store that is not declared in the config of the module.
     *
     * @see \Access\Service\File\Store\RemoteStoreDelegatorFactory
     */
    public function wrapRemoteStore(): void
    {
        $services = $this->getServiceLocator();
        // The service manager has no public method to resolve an alias.
        $read = \Closure::bind(function (): array {
            $name = $this->aliases['Omeka\File\Store'] ?? 'Omeka\File\Store';
            return [$name, $this->delegators[$name] ?? [], $this->services[$name] ?? null];
        }, $services, \Laminas\ServiceManager\ServiceManager::class);
        [$name, $delegators, $instance] = $read();

        if ($name === \Omeka\File\Store\Local::class
            || in_array(Service\File\Store\RemoteStoreDelegatorFactory::class, $delegators, true)
        ) {
            return;
        }

        if ($instance === null) {
            $services->addDelegator($name, Service\File\Store\RemoteStoreDelegatorFactory::class);
            return;
        }

        if ($instance instanceof \Omeka\File\Store\Local || $instance instanceof \Access\File\Store\RemoteStore) {
            return;
        }

        // The store is already created, so replace it.
        $allowOverride = $services->getAllowOverride();
        $services->setAllowOverride(true);
        $services->setService($name, new \Access\File\Store\RemoteStore($instance, $services->get('Omeka\Settings'), $services));
        $services->setAllowOverride($allowOverride);
    }

    /**
     * Warn about the protection of the files of a remote store.
     */
    protected function checkRemoteStore(): void
    {
        $services = $this->getServiceLocator();
        $store = $services->get('Omeka\File\Store');
        if (!$store instanceof \Access\File\Store\RemoteStore) {
            return;
        }
        $messenger = $services->get('ControllerPluginManager')->get('messenger');
        $messenger->addWarning(new PsrMessage(
            'The files are stored remotely, so the protected files are sent by the module. They are protected only if the store does not list its files publicly and if their url was not disclosed before. With the module Archive Repertory, the files should not keep their original names.' // @translate
        ));
        if (!ini_get('allow_url_fopen') && !function_exists('curl_init')) {
            $messenger->addError(new PsrMessage(
                'The php option "allow_url_fopen" or the php extension "curl" is required to send the protected files of a remote store, unless the store returns signed urls.' // @translate
            ));
        }
        if (static::hasGuessableRemoteFiles($store, $services)) {
            $messenger->addError(new PsrMessage(
                'The files of the remote store are readable directly in the store by anybody who guesses their url, because they are not private and the module Archive Repertory keeps their original names: the reserved files are not protected. Set an expiration in the module Amazon S3 or Any Cloud to use private files and signed urls, or set Archive Repertory to hash the filenames.' // @translate
            ));
        }
    }

    /**
     * Check if the files of a remote store are public with readable names.
     *
     * @param \Omeka\File\Store\StoreInterface $store The real store or the
     *   store wrapped by the module.
     */
    public static function hasGuessableRemoteFiles($store, $services): bool
    {
        $realStore = $store instanceof \Access\File\Store\RemoteStore ? $store->getStore() : $store;
        // Archive Repertory renames the files of the remote store of the module
        // Amazon S3 only: the other stores keep the random names of Omeka.
        if (!$realStore instanceof \AmazonS3\File\Store\AwsS3
            || \Access\File\Store\RemoteStore::isSignedUri((string) $realStore->getUri('original/access-check.jpg'))
        ) {
            return false;
        }
        $module = $services->get('Omeka\ModuleManager')->getModule('ArchiveRepertory');
        return $module
            && $module->getState() === \Omeka\Module\Manager::STATE_ACTIVE
            && $services->get('Omeka\Settings')->get('archiverepertory_media_convert') !== 'hash';
    }

    protected function checkDerivativeMediaFolders(): void
    {
        $services = $this->getServiceLocator();

        $module = $services->get('Omeka\ModuleManager')->getModule('DerivativeMedia');
        if (!$module || $module->getState() !== \Omeka\Module\Manager::STATE_ACTIVE) {
            return;
        }

        $settings = $services->get('Omeka\Settings');
        $messenger = $services->get('ControllerPluginManager')->get('messenger');

        $dirs = $this->derivativeMediaFolders($settings);
        if (!$dirs) {
            return;
        }

        $covered = $settings->get('access_htaccess_types') ?: [];
        $custom = (string) $settings->get('access_htaccess_custom_types', '');
        $covered = array_merge($covered, preg_split('/[\s,]+/', $custom, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $covered = array_map('trim', $covered);

        $missing = array_values(array_diff($dirs, $covered));
        if (!$missing) {
            return;
        }

        // The folders of a remote store cannot be checked locally.
        if ($services->get('Omeka\File\Store') instanceof \Access\File\Store\RemoteStore) {
            $messenger->addWarning(new PsrMessage(
                'The module Derivative Media may store files in folders that are not protected: {dirs}. Add them to the option "Custom directory paths to protect via .htaccess" below.', // @translate
                ['dirs' => implode(', ', $missing)]
            ));
            return;
        }

        $basePath = $services->get('Config')['file_store']['local']['base_path']
            ?: (OMEKA_PATH . '/files');

        // A folder may also be protected by an .htaccess denying any direct web
        // access, like the ones written for the private data of the modules.
        // Such a folder needs no rewrite rule: the rule only serves a file
        // through the controller, that is useless for data never requested by
        // an url.
        $missing = array_values(array_filter(
            $missing,
            fn ($dir) => !$this->isDirectoryDenied($basePath, (string) $dir)
        ));
        if (!$missing) {
            return;
        }

        $filled = [];
        $empty = [];
        foreach ($missing as $dir) {
            $path = $basePath . '/' . $dir;
            $isFilled = is_dir($path) && (bool) glob($path . '/*');
            $isFilled ? $filled[] = $dir : $empty[] = $dir;
        }

        if ($settings->get('access_htaccess_skip')) {
            $messenger->addWarning(new PsrMessage(
                'The module Derivative Media stores files in folders that are not protected: {dirs}. The automatic management of .htaccess is disabled, so add them to the rewrite rule manually.', // @translate
                ['dirs' => implode(', ', $missing)]
            ));
            return;
        }

        if ($filled) {
            $messenger->addError(new PsrMessage(
                'The folders of the module Derivative Media {dirs} contain files and are not protected: the derivatives of a reserved file can be downloaded directly. Add them to the option "Custom directory paths to protect via .htaccess" below.', // @translate
                ['dirs' => implode(', ', $filled)]
            ));
        }

        if ($empty) {
            $messenger->addWarning(new PsrMessage(
                'The module Derivative Media may create the folders {dirs}, that are not protected. Add them to the option "Custom directory paths to protect via .htaccess" below before building derivatives.', // @translate
                ['dirs' => implode(', ', $empty)]
            ));
        }
    }

    /**
     * Is a directory protected by an .htaccess denying any direct web access?
     *
     * The check walks up to the base directory, since a deny set on a parent
     * applies to its children, for example "files/iiif" for "files/iiif/3".
     */
    protected function isDirectoryDenied(string $basePath, string $dir): bool
    {
        $path = $basePath . '/' . $dir;
        while (strlen($path) >= strlen($basePath)) {
            $htaccess = $path . '/.htaccess';
            if (file_exists($htaccess)
                && preg_match('~^\s*(Require\s+all\s+denied|Deny\s+from\s+all)~mi', (string) file_get_contents($htaccess))
            ) {
                return true;
            }
            $parent = dirname($path);
            if ($parent === $path) {
                break;
            }
            $path = $parent;
        }
        return false;
    }

    /**
     * The folders are the ones of the item level derivatives, and the first
     * segment of each converter of the media level ones.
     *
     * @return string[]
     */
    protected function derivativeMediaFolders(\Omeka\Settings\Settings $settings): array
    {
        $dirs = [];

        if (class_exists('DerivativeMedia\Module')) {
            foreach (\DerivativeMedia\Module::DERIVATIVES as $derivative) {
                if (!empty($derivative['dir'])) {
                    $dirs[] = (string) $derivative['dir'];
                }
            }
        }

        foreach (['image', 'audio', 'video', 'pdf'] as $mediaType) {
            $converters = $settings->get('derivativemedia_converters_' . $mediaType) ?: [];
            foreach (array_keys($converters) as $pattern) {
                // Comments are stored as keys beginning with a sharp.
                $pattern = trim((string) $pattern);
                if ($pattern === '' || mb_substr($pattern, 0, 1) === '#') {
                    continue;
                }
                $dir = trim(strtok($pattern, '/'));
                if ($dir !== '' && $dir !== $pattern) {
                    $dirs[] = $dir;
                }
            }
        }

        return array_values(array_unique($dirs));
    }

    /**
     * Warn when the reverse-proxy detection does not match the saved trusted
     * proxies list, when private IPs are listed in rules, or when the current
     * request IP matches a rule (likely bypass).
     */
    protected function checkIpProxySetting(): void
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $messenger = $services->get('ControllerPluginManager')->get('messenger');

        $hasProxyHeader = !empty($_SERVER['HTTP_X_FORWARDED_FOR'])
            || !empty($_SERVER['HTTP_X_REAL_IP']);
        $proxyActive = (bool) $services->get('Omeka\ClientIp')->getTrustedProxies();

        if ($hasProxyHeader && !$proxyActive) {
            $messenger->addWarning(new PsrMessage(
                'A reverse proxy is detected (header X-Forwarded-For or X-Real-IP) but no trusted proxy is configured: all visitors are seen with the proxy IP. Fill the trusted reverse proxies of the main settings (section Security) with the internal IP of your reverse proxy.' // @translate
            ));
        } elseif (!$hasProxyHeader && $proxyActive) {
            $messenger->addWarning(new PsrMessage(
                'Trusted proxies are configured in the main settings but no reverse proxy header is detected on the current request. Clear the list or verify the proxy configuration.' // @translate
            ));
        }

        // Detect private/loopback IPs and the current REMOTE_ADDR in rules.
        $rules = $settings->get('access_ip_rules', []);
        if (!is_array($rules) || !$rules) {
            return;
        }

        $privates = [];
        $remoteListed = null;
        $remote = $_SERVER['REMOTE_ADDR'] ?? null;
        foreach ($rules as $source => $rule) {
            $source = (string) ($rule['source'] ?? $source);
            if ($this->isPrivateOrLoopbackIp((string) strtok($source, '/'))) {
                $privates[] = $source;
            }
            if ($remote && !$remoteListed && is_array($rule) && IpRange::contains($rule, $remote)) {
                $remoteListed = $remote;
            }
        }

        if ($privates) {
            $messenger->addWarning(new PsrMessage(
                'The IP rules contain private or loopback addresses ({ips}). Unless used for a real intranet, they are likely a reverse-proxy/Docker bridge and grant access to every external visitor when no trusted proxy is configured.', // @translate
                ['ips' => implode(', ', $privates)]
            ));
        }

        if ($remoteListed && !$proxyActive) {
            $messenger->addError(new PsrMessage(
                'The current request comes from IP {ip} which is listed in the IP rules and no trusted proxy is configured: this IP likely is the reverse proxy and grants public access to the listed item sets.', // @translate
                ['ip' => $remoteListed]
            ));
        }
    }

    /**
     * Warn when the site is reachable in ipv6 but the ip rules are ipv4 only.
     *
     * The visitors of an institution may connect in ipv6, so they are not
     * recognized by the ipv4 ranges of the institution.
     */
    protected function checkIpv6Rules(): void
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $rules = $settings->get('access_ip_rules', []);
        if (!is_array($rules) || !$rules) {
            return;
        }
        foreach ($rules as $source => $rule) {
            if (strpos((string) ($rule['source'] ?? $source), ':') !== false) {
                return;
            }
        }

        $messenger = $services->get('ControllerPluginManager')->get('messenger');
        $clientIp = (string) IpRange::normalizeIp((new \Access\Service\BypassResolver($settings, null, $services->get('Omeka\ClientIp')))->resolveClientIp());
        if (strpos($clientIp, ':') !== false && $clientIp !== '::') {
            $messenger->addWarning(new PsrMessage(
                'The current request comes from the ipv6 address {ip}, but the ip rules contain only ipv4 addresses: the visitors of the institutions who connect in ipv6 are not recognized. Ask the institutions for their ipv6 ranges and add them to the rules.', // @translate
                ['ip' => $clientIp]
            ));
            return;
        }

        $host = strtolower((string) parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
        if ($host && !filter_var($host, FILTER_VALIDATE_IP) && function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_AAAA);
            if ($records) {
                $messenger->addWarning(new PsrMessage(
                    'The site {host} is reachable in ipv6, but the ip rules contain only ipv4 addresses: the visitors of the institutions who connect in ipv6 are not recognized. Ask the institutions for their ipv6 ranges and add them to the rules.', // @translate
                    ['host' => $host]
                ));
            }
        }
    }

    protected function isPrivateOrLoopbackIp(string $ip): bool
    {
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) === false;
    }

    /**
     * Store the query arg "access" to check individual http requests to files.
     *
     * This process avoids to use a specific url to get access by the end user,
     * but requires to check rights each time.
     *
     * @todo This process is not enable for now.
     */
    /*
    protected function storeSingleAccess(Event $event)
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $modes = $settings->get('access_modes');
        // Mode "user" is managed directly via authentication.
        $singleModes = array_intersect(['email', 'token'], $modes);
        if (!count($singleModes)) {
            return;
        }

        // The access is refreshed on each browse or show page, but only when
        // the argument is present in the query, so it's not lost for subsequent
        // http requests.
        if (!array_key_exists('access', $_GET)) {
            return;
        }

        $access = $_GET['access'];

        $session = new \Laminas\Session\Container('Access');
        $session->offsetSet('access', $access);
    }
    */

    /**
     * Check ips and item sets and prepare the quick hidden setting.
     */
    protected function prepareIpItemSets(): bool
    {
        $services = $this->getServiceLocator();

        /**
         * @var \Omeka\\Api\Manager $api
         * @var \Omeka\Settings\Settings $settings
         * @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger
         */
        $plugins = $services->get('ControllerPluginManager');
        $api = $services->get('Omeka\ApiManager');
        $settings = $services->get('Omeka\Settings');
        $messenger = $plugins->get('messenger');

        $rules = $settings->get('access_ip_rules') ?: [];

        $listIps = [];
        $hasError = false;
        foreach ($rules as $rule) {
            // A rule may have several sources, stored as separate entries.
            $ips = $this->splitRuleSources((string) ($rule['source'] ?? ''));
            $allow = $this->normalizeRuleItemSets($rule['allow'] ?? []);
            $forbid = $this->normalizeRuleItemSets($rule['forbid'] ?? []);
            if (!$ips && !$allow && !$forbid) {
                continue;
            }
            $checked = $this->checkRuleItemSets($api, $allow, $forbid);
            foreach ($ips ?: [''] as $ip) {
                $range = $ip === '' ? null : \Access\Stdlib\IpRange::fromCidr($ip);
                if (!$range) {
                    $messenger->addError(new PsrMessage(
                        'The ip "{ip}" is empty or invalid.', // @translate
                        ['ip' => $ip]
                    ));
                    $hasError = true;
                    continue;
                }
                if ($checked === null) {
                    $messenger->addError(new PsrMessage(
                        'The item sets selected for ip {ip} are unknown or duplicated.', // @translate
                        ['ip' => $ip]
                    ));
                    $hasError = true;
                    continue;
                }
                // The source is normalized, so the exact ip matches whatever
                // its notation (ipv6 compressed or not, upper or lower case).
                $prefix = strpos($ip, '/') === false ? '' : '/' . substr($ip, strpos($ip, '/') + 1);
                $ip = \Access\Stdlib\IpRange::normalizeIp(strtok($ip, '/')) . $prefix;
                $listIps[$ip] = ['source' => $ip] + $range;
                $listIps[$ip]['allow'] = $checked['allow'];
                $listIps[$ip]['forbid'] = $checked['forbid'];
            }
        }

        if ($hasError) {
            return false;
        }

        // Move the ip 0.0.0.0/0 as last ip, it will be possible to find a more
        // precise rule if any.
        foreach (['0.0.0.0', '0.0.0.0/0', '::'] as $ip) {
            if (isset($listIps[$ip])) {
                $v = $listIps[$ip];
                unset($listIps[$ip]);
                $listIps[$ip] = $v;
            }
        }

        // The rules are keyed by source (ip/cidr) and store the complete
        // normalized entry (source, allow, forbid, numberized cidr range), so
        // no separate resolved setting is needed.
        $settings->set('access_ip_rules', $listIps);

        return true;
    }

    /**
     * Split the sources of a rule, separated by spaces, commas or new lines.
     *
     * @return string[]
     */
    protected function splitRuleSources(string $sources): array
    {
        return array_values(array_unique(array_filter(preg_split('/[\s,]+/', trim($sources)) ?: [], 'strlen')));
    }

    /**
     * Group the rules that have the same item sets, so a rule is displayed with
     * all its sources.
     *
     * @param bool $isSso The sso rules have a select for a single source, so
     *   several sources are displayed in the manual field.
     */
    protected function groupRulesBySources(array $rules, bool $isSso): array
    {
        $groups = [];
        foreach ($rules as $source => $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $allow = array_map('intval', $rule['allow'] ?? []);
            $forbid = array_map('intval', $rule['forbid'] ?? []);
            sort($allow);
            sort($forbid);
            $key = json_encode([$allow, $forbid]);
            $groups[$key]['allow'] = $rule['allow'] ?? [];
            $groups[$key]['forbid'] = $rule['forbid'] ?? [];
            $groups[$key]['sources'][] = (string) ($rule['source'] ?? $source);
        }
        $result = [];
        foreach ($groups as $group) {
            $sources = $group['sources'];
            $row = ['allow' => $group['allow'], 'forbid' => $group['forbid']];
            if ($isSso && count($sources) > 1) {
                $row = ['source' => '', 'source_manual' => implode(' ', $sources)] + $row;
            } else {
                $row = ['source' => implode(' ', $sources)] + $row;
            }
            $result[] = $row;
        }
        return $result;
    }

    /**
     * Normalize a rule item-set list (from the form or a migrated setting) to a
     * list of unique positive integer ids.
     *
     * @param mixed $itemSets
     * @return int[]
     */
    protected function normalizeRuleItemSets($itemSets): array
    {
        if (!is_array($itemSets)) {
            $itemSets = $itemSets === null || $itemSets === '' ? [] : [$itemSets];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemSets), fn ($v) => $v > 0)));
        return $ids;
    }

    /**
     * Check that the allow and forbid item sets exist and do not overlap.
     *
     * @param int[] $allow
     * @param int[] $forbid
     * @return array{allow:int[],forbid:int[]}|null Null when invalid.
     */
    protected function checkRuleItemSets($api, array $allow, array $forbid): ?array
    {
        if (array_intersect($allow, $forbid)) {
            return null;
        }
        $all = array_values(array_unique(array_merge($allow, $forbid)));
        if ($all) {
            $checked = $api->search('item_sets', ['id' => $all], ['returnScalar' => 'id'])->getContent();
            if (count($checked) !== count($all)) {
                return null;
            }
        }
        return ['allow' => $allow, 'forbid' => $forbid];
    }

    /**
     * Check idps and item sets and prepare the quick hidden setting.
     */
    protected function prepareAuthSsoIdpItemSets(): bool
    {
        $services = $this->getServiceLocator();

        /**
         * @var \Omeka\\Api\Manager $api
         * @var \Omeka\Settings\Settings $settings
         * @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger
         */
        $plugins = $services->get('ControllerPluginManager');
        $api = $services->get('Omeka\ApiManager');
        $settings = $services->get('Omeka\Settings');
        $messenger = $plugins->get('messenger');

        $rules = $settings->get('access_auth_sso_idp_rules') ?: [];
        if (!$rules) {
            $settings->set('access_auth_sso_idp_rules', []);
            return true;
        }

        // Known idps (entity ids) from the Single Sign-On module, plus the
        // "federation" fallback. Empty when the module is absent: manual entry
        // (including federation idps) is still accepted.
        $idps = $settings->get('singlesignon_idps') ?: [];
        $knownIdps = [];
        foreach ($idps as $idp) {
            $entityId = is_array($idp) ? ($idp['entity_id'] ?? null) : null;
            if ($entityId) {
                $knownIdps[$entityId] = true;
            }
        }

        $normalizedRules = [];
        $hasError = false;
        foreach ($rules as $rule) {
            // The manual field takes precedence over the select, so a
            // federation idp not in the list can be added. It may contain
            // several idps, stored as separate entries.
            $idpNames = $this->splitRuleSources((string) ($rule['source_manual'] ?? ''))
                ?: $this->splitRuleSources((string) ($rule['source'] ?? ''));
            $allow = $this->normalizeRuleItemSets($rule['allow'] ?? []);
            $forbid = $this->normalizeRuleItemSets($rule['forbid'] ?? []);
            if (!$idpNames && !$allow && !$forbid) {
                continue;
            }
            if (!$idpNames) {
                $messenger->addError(new PsrMessage(
                    'An idp entity id is empty.' // @translate
                ));
                $hasError = true;
                continue;
            }
            $checked = $this->checkRuleItemSets($api, $allow, $forbid);
            foreach ($idpNames as $idpName) {
                // A configured idp or "federation" is expected; a manually
                // entered federation idp is accepted but reported as a notice.
                if ($idpName !== 'federation' && !isset($knownIdps[$idpName]) && $knownIdps) {
                    $messenger->addWarning(new PsrMessage(
                        'The idp "{idp}" is not configured in module Single Sign-On; it is kept as a manual federation idp.', // @translate
                        ['idp' => $idpName]
                    ));
                }
                if ($checked === null) {
                    $messenger->addError(new PsrMessage(
                        'The item sets selected for idp {idp} are unknown or duplicated.', // @translate
                        ['idp' => $idpName]
                    ));
                    $hasError = true;
                    continue;
                }
                // Key the stored rule by its source, so the resolver can look
                // it up directly.
                $normalizedRules[$idpName] = ['source' => $idpName, 'allow' => $checked['allow'], 'forbid' => $checked['forbid']];
            }
        }

        if ($hasError) {
            return false;
        }

        $settings->set('access_auth_sso_idp_rules', $normalizedRules);

        return true;
    }

    protected function resourceNameFromRoute(): ?string
    {
        /** @var \Omeka\Mvc\Status $status */
        $services = $this->getServiceLocator();
        $status = $services->get('Omeka\Status');

        // Limit resource templates to the current resource type.
        // The resource type can be known only via the route.
        $controllerToResourceNames = [
            'Omeka\Controller\Admin\Item' => 'items',
            'Omeka\Controller\Admin\Media' => 'media',
            'Omeka\Controller\Admin\ItemSet' => 'item_sets',
            'Omeka\Controller\Site\Item' => 'items',
            'Omeka\Controller\Site\Media' => 'media',
            'Omeka\Controller\Site\ItemSet' => 'item_sets',
            'item' => 'items',
            'media' => 'media',
            'item-set' => 'item_sets',
            'items' => 'items',
            'itemset' => 'item_sets',
            'item_sets' => 'item_sets',
            // Module Annotate.
            'Annotate\Controller\Admin\Annotation' => 'annotations',
            'Annotate\Controller\Site\Annotation' => 'annotations',
            'annotation' => 'annotations',
            'annotations' => 'annotations',
        ];
        $params = $status->getRouteMatch()->getParams();
        $controller = $params['__CONTROLLER__'] ?? $params['controller'] ?? null;
        return $controllerToResourceNames[$controller] ?? null;
    }
}
