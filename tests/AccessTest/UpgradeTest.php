<?php declare(strict_types=1);

namespace AccessTest;

use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Tests for the upgrade script of the module.
 *
 * @group upgrade
 */
class UpgradeTest extends AbstractHttpControllerTestCase
{
    use AccessTestTrait;

    protected ?string $htaccess = null;

    protected array $settingsBackup = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        foreach (['access_property', 'access_property_level', 'access_property_levels', 'access_embargo_cascade', 'access_embargo_bypass'] as $name) {
            $this->settingsBackup[$name] = $this->getSettings()->get($name);
        }
        // The upgrade may update the htaccess.
        $this->htaccess = @file_get_contents(OMEKA_PATH . '/.htaccess') ?: null;
    }

    public function tearDown(): void
    {
        if ($this->htaccess !== null) {
            file_put_contents(OMEKA_PATH . '/.htaccess', $this->htaccess);
        }
        foreach ($this->settingsBackup as $name => $value) {
            $this->getSettings()->set($name, $value);
        }
        $this->cleanupResources();
        parent::tearDown();
    }

    /**
     * The upgrade from 3.4.49 rebuilds the index to create the missing
     * statuses.
     */
    public function testUpgradeFrom3449DispatchesRebuild(): void
    {
        $connection = $this->getConnection();
        $lastJobId = (int) $connection->fetchOne('SELECT MAX(`id`) FROM `job`');

        $module = new \Access\Module();
        $module->upgrade('3.4.49', '3.4.50', $this->getServiceLocator());

        $this->assertSame(1, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM `job` WHERE `id` > ? AND `class` = ?',
            [$lastJobId, \Access\Job\AccessStatusRebuild::class]
        ));
    }

    /**
     * The upgrade to 3.4.52 restores "reserved" for the resources set
     * "protected" because the two levels shared the same label.
     */
    public function testUpgradeFrom3451RestoresReservedForSharedLabel(): void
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
        $connection = $this->getConnection();
        $connection->executeStatement(
            'INSERT INTO `value` (`resource_id`, `property_id`, `type`, `value`, `is_public`) VALUES (?, ?, ?, ?, 1)',
            [$item->id(), $this->getPropertyId($term), 'literal', 'Restricted']
        );
        $connection->executeStatement('UPDATE `access_status` SET `level` = ?, `level_set` = ? WHERE `id` = ?', ['protected', 'protected', $item->id()]);

        $module = new \Access\Module();
        $module->upgrade('3.4.51', '3.4.52', $this->getServiceLocator());

        $this->assertSame('reserved', $connection->fetchOne('SELECT `level_set` FROM `access_status` WHERE `id` = ?', [$item->id()]));
        $this->assertSame('protected', $settings->get('access_property_levels')['protected']);
    }

    /**
     * The upgrade to 3.4.52 warns about the medias that are not under the
     * embargo of their item.
     */
    public function testUpgradeFrom3451WarnsMediaWithoutItemEmbargo(): void
    {
        $settings = $this->getSettings();
        $settings->set('access_embargo_cascade', false);
        $settings->set('access_embargo_bypass', false);
        $item = $this->createItem();
        $mediaId = $this->createMedia($item)->id();
        $connection = $this->getConnection();
        $connection->executeStatement('UPDATE `access_status` SET `embargo_end` = ? WHERE `id` = ?', ['2099-12-31 23:59:59', $item->id()]);
        $connection->executeStatement('UPDATE `access_status` SET `embargo_end` = NULL WHERE `id` = ?', [$mediaId]);

        $messenger = new \Omeka\Mvc\Controller\Plugin\Messenger();
        $messenger->clear();
        $module = new \Access\Module();
        $module->upgrade('3.4.51', '3.4.52', $this->getServiceLocator());

        $warnings = array_map('strval', $messenger->get()[\Omeka\Mvc\Controller\Plugin\Messenger::WARNING] ?? []);
        $this->assertNotEmpty(array_filter($warnings, fn ($w) => strpos($w, '#' . $mediaId) !== false));
    }

    /**
     * The upgrade to 3.4.52 warns about the levels that the next rebuild from
     * the properties would replace.
     */
    public function testUpgradeFrom3451WarnsLevelNotMatchingProperty(): void
    {
        $settings = $this->getSettings();
        $settings->set('access_property', true);
        $settings->set('access_property_level', $settings->get('access_property_level') ?: 'dcterms:accessRights');
        $settings->set('access_property_levels', [
            'free' => 'Open',
            'reserved' => 'Restricted',
            'protected' => 'Protected',
            'forbidden' => 'Closed',
        ]);
        $item = $this->createItem();
        $mediaId = $this->createMedia($item)->id();
        $this->getConnection()->executeStatement('UPDATE `access_status` SET `level_set` = ? WHERE `id` = ?', ['reserved', $mediaId]);

        $messenger = new \Omeka\Mvc\Controller\Plugin\Messenger();
        $messenger->clear();
        $module = new \Access\Module();
        $module->upgrade('3.4.51', '3.4.52', $this->getServiceLocator());

        $warnings = array_map('strval', $messenger->get()[\Omeka\Mvc\Controller\Plugin\Messenger::WARNING] ?? []);
        $this->assertNotEmpty(array_filter($warnings, fn ($w) => strpos($w, 'does not match') !== false && strpos($w, '#' . $mediaId) !== false));
    }

    /**
     * The upgrade to 3.4.52 warns only about the free medias when the embargo
     * is bypassed, because it reserves them.
     */
    public function testUpgradeFrom3451WarnsOnlyFreeMediasWhenBypassed(): void
    {
        $settings = $this->getSettings();
        $settings->set('access_embargo_cascade', false);
        $settings->set('access_embargo_bypass', true);
        $item = $this->createItem();
        $freeMediaId = $this->createMedia($item)->id();
        $reservedMediaId = $this->createMedia($item)->id();
        $connection = $this->getConnection();
        $connection->executeStatement('UPDATE `access_status` SET `embargo_end` = ? WHERE `id` = ?', ['2099-12-31 23:59:59', $item->id()]);
        $connection->executeStatement('UPDATE `access_status` SET `embargo_end` = NULL, `level` = ? WHERE `id` = ?', ['free', $freeMediaId]);
        $connection->executeStatement('UPDATE `access_status` SET `embargo_end` = NULL, `level` = ? WHERE `id` = ?', ['reserved', $reservedMediaId]);

        $messenger = new \Omeka\Mvc\Controller\Plugin\Messenger();
        $messenger->clear();
        $module = new \Access\Module();
        $module->upgrade('3.4.51', '3.4.52', $this->getServiceLocator());

        $warnings = implode("\n", array_map('strval', $messenger->get()[\Omeka\Mvc\Controller\Plugin\Messenger::WARNING] ?? []));
        $this->assertStringContainsString('#' . $freeMediaId, $warnings);
        $this->assertStringNotContainsString('#' . $reservedMediaId, $warnings);
    }
}
