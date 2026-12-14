<?php declare(strict_types=1);

namespace AccessTest\Controller;

use AccessTest\AccessTestTrait;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Options to move the access statuses when the properties change.
 *
 * @group config
 */
class ConfigFormPropertiesTest extends AbstractHttpControllerTestCase
{
    use AccessTestTrait;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function tearDown(): void
    {
        $this->logout();
        parent::tearDown();
    }

    public function testTransferIsCheckedAndRemovalIsNot(): void
    {
        $this->dispatch('/admin/module/configure?id=Access');
        $this->assertResponseStatusCode(200);
        $html = $this->getResponse()->getContent();
        $this->assertMatchesRegularExpression('~<input type="checkbox" name="access_property_transfer"[^>]* checked[ >]~', $html);
        $this->assertDoesNotMatchRegularExpression('~<input type="checkbox" name="access_property_remove_previous"[^>]* checked[ >]~', $html);
        $this->assertStringContainsString('name="access_reindex&#x5B;copy_to_properties&#x5D;"', $html);
    }

    /**
     * The move is refused for a new property that already has values, not for
     * a property used before for the access.
     */
    public function testFilledNewPropertiesAreDetected(): void
    {
        $settings = $this->getSettings();
        $keys = ['access_property', 'access_property_level', 'access_property_embargo_start', 'access_property_embargo_end'];
        $saved = array_combine($keys, array_map([$settings, 'get'], $keys));

        $item = $this->createItem();
        $this->api()->update('items', $item->id(), [
            'dcterms:rights' => [['type' => 'literal', 'property_id' => $this->getPropertyId('dcterms:rights'), '@value' => 'CC-BY']],
        ], [], ['isPartial' => true, 'collectionAction' => 'append']);

        $module = $this->getApplication()->getServiceManager()->get('ModuleManager')->getModule('Access');
        $method = new \ReflectionMethod($module, 'filledNewAccessProperties');
        $method->setAccessible(true);

        try {
            $settings->set('access_property_level', 'curation:access');
            $settings->set('access_property_embargo_start', 'dcterms:rights');
            $settings->set('access_property_embargo_end', 'dcterms:rights');
            $old = [
                'access_property' => true,
                'access_property_level' => 'curation:access',
                'access_property_embargo_start' => 'curation:embargo',
                'access_property_embargo_end' => 'curation:embargo',
            ];
            $filled = $method->invoke($module, $old);
            $this->assertCount(1, $filled);
            $this->assertStringStartsWith('dcterms:rights (', $filled[0]);

            $old['access_property_embargo_start'] = 'dcterms:rights';
            $this->assertSame([], $method->invoke($module, $old));
        } finally {
            foreach ($saved as $key => $value) {
                $settings->set($key, $value);
            }
            $this->cleanupResources();
        }
    }
}
