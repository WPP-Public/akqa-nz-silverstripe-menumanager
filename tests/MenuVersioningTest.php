<?php

namespace Heyday\MenuManager\Test;

use Heyday\MenuManager\MenuAdmin;
use Heyday\MenuManager\MenuItem;
use Heyday\MenuManager\MenuSet;
use Heyday\MenuManager\TreeField\MenuItemTreeSource;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\Form;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;
use SilverStripe\VersionedAdmin\Forms\HistoryViewerField;

/**
 * Menus are versioned: editing changes draft, and publishing sends the whole menu live.
 */
class MenuVersioningTest extends SapphireTest
{
    protected static $fixture_file = 'MenuTest.yml';

    protected function setUp(): void
    {
        parent::setUp();

        $this->logInWithPermission(['ADMIN']);
    }

    private function admin(array $vars = []): MenuAdmin
    {
        $admin = Injector::inst()->create(MenuAdmin::class);
        $request = new HTTPRequest('GET', '/admin/menu-manager', $vars);
        $request->setSession(new Session([]));

        // Extensions on the admin resolve the current request from the container
        Injector::inst()->registerService($request, HTTPRequest::class);

        $admin->setRequest($request);
        $admin->doInit();

        return $admin;
    }

    private function header(): MenuSet
    {
        return $this->objFromFixture(MenuSet::class, 'header');
    }

    private function publishHeader(): MenuSet
    {
        $set = $this->header();
        $set->publishRecursive();

        return MenuSet::get()->byID($set->ID);
    }

    private function setVersionToZero(string $class, int $id): void
    {
        $table = DataObject::getSchema()->tableName($class);

        DB::prepared_query(
            sprintf('UPDATE "%s" SET "Version" = 0 WHERE "ID" = ?', $table),
            [$id]
        );
    }

    public function testMenusAreVersioned(): void
    {
        $this->assertTrue(MenuSet::singleton()->hasExtension(Versioned::class));
        $this->assertTrue(MenuItem::singleton()->hasExtension(Versioned::class));
    }

    public function testANewMenuStartsAsADraft(): void
    {
        $set = $this->header();

        $this->assertFalse($set->isPublished());
        $this->assertTrue($this->admin()->menuIsModified($set));
    }

    public function testPublishingSendsTheWholeMenuLive(): void
    {
        $set = $this->publishHeader();

        $this->assertTrue($set->isPublished());
        $this->assertFalse($this->admin()->menuIsModified($set));

        $liveItems = Versioned::get_by_stage(MenuItem::class, Versioned::LIVE)
            ->filter('MenuSetID', $set->ID);

        $this->assertCount(3, $liveItems, 'The links are published with the menu that owns them');
    }

    public function testPublishingReachesNestedLinks(): void
    {
        $parent = $this->objFromFixture(MenuItem::class, 'header-1');
        $child = $this->objFromFixture(MenuItem::class, 'header-2');
        $child->ParentItemID = $parent->ID;
        $child->write();

        $grandchild = $this->objFromFixture(MenuItem::class, 'header-3');
        $grandchild->ParentItemID = $child->ID;
        $grandchild->write();

        $set = $this->publishHeader();

        $live = Versioned::get_by_stage(MenuItem::class, Versioned::LIVE)
            ->filter('MenuSetID', $set->ID);

        $this->assertCount(3, $live, 'Publishing a menu reaches links at every level');
        $this->assertFalse($set->hasDraftChanges());
    }

    public function testAddingALinkIsADraftChange(): void
    {
        $set = $this->publishHeader();

        $source = MenuItemTreeSource::create()->setScopeID($set->ID);
        $created = $source->createNode(null);

        $this->assertFalse($created->isPublished());
        $this->assertTrue(
            $this->admin()->menuIsModified($set),
            'A new link leaves the menu with changes to publish'
        );

        $live = Versioned::get_by_stage(MenuItem::class, Versioned::LIVE)
            ->filter('MenuSetID', $set->ID);

        $this->assertCount(3, $live, 'The new link is not live until the menu is published');
    }

    public function testMovingALinkIsADraftChange(): void
    {
        $set = $this->publishHeader();

        $source = MenuItemTreeSource::create()->setScopeID($set->ID);
        $second = $source->getNode((string) $this->objFromFixture(MenuItem::class, 'header-2')->ID);

        $source->moveNode($second, null, 0);

        $this->assertTrue($this->admin()->menuIsModified($set));
        $this->assertTrue(MenuItem::get()->byID($second->ID)->isModifiedOnDraft());
    }

    public function testTheTreeReportsDraftAndModifiedState(): void
    {
        $set = $this->publishHeader();
        $source = MenuItemTreeSource::create()->setScopeID($set->ID);

        $published = $source->getNode((string) $this->objFromFixture(MenuItem::class, 'header-1')->ID);
        $this->assertSame('published', $source->getNodeData($published)['status']);

        $new = $source->createNode(null);
        $this->assertSame('draft', $source->getNodeData($new)['status']);

        $published->MenuTitle = 'Changed';
        $published->write();

        $refreshed = MenuItemTreeSource::create()->setScopeID($set->ID);
        $this->assertSame(
            'modified',
            $refreshed->getNodeData(MenuItem::get()->byID($published->ID))['status']
        );
    }

    public function testDraftStateShowsAsAStatusDot(): void
    {
        $set = $this->publishHeader();
        $source = MenuItemTreeSource::create()->setScopeID($set->ID);
        $new = $source->createNode(null);

        $data = $source->getNodeData($new);
        $badgeTexts = array_column($data['badges'], 'text');

        $this->assertSame('draft', $data['status']);
        $this->assertNotContains('Draft', $badgeTexts);
    }

    public function testPublishActionPublishesTheMenu(): void
    {
        $set = $this->header();
        $admin = $this->admin(['MenuSetID' => (string) $set->ID]);

        $admin->publish([], Form::create($admin, 'EditForm'));

        $this->assertTrue(MenuSet::get()->byID($set->ID)->isPublished());
    }

    public function testUnpublishActionTakesTheMenuOffLive(): void
    {
        $set = $this->publishHeader();
        $admin = $this->admin(['MenuSetID' => (string) $set->ID]);

        $admin->unpublish([], Form::create($admin, 'EditForm'));

        $this->assertFalse(MenuSet::get()->byID($set->ID)->isPublished());
    }

    public function testDevBuildDoesNotRepublishAnUnpublishedMenu(): void
    {
        $set = $this->publishHeader();
        $set->doUnpublish();

        MenuSet::singleton()->requireDefaultRecords();

        $this->assertFalse(MenuSet::get()->byID($set->ID)->isPublished());
    }

    public function testDevBuildLeavesDraftMenuChangesUnpublished(): void
    {
        $set = $this->publishHeader();
        $edited = $this->objFromFixture(MenuItem::class, 'header-1');
        $edited->MenuTitle = 'Draft title';
        $edited->write();

        $new = MenuItem::create();
        $new->MenuTitle = 'Not ready';
        $new->Link = '#';
        $new->MenuSetID = $set->ID;
        $new->write();

        MenuSet::singleton()->requireDefaultRecords();

        $liveEdited = Versioned::get_by_stage(MenuItem::class, Versioned::LIVE)->byID($edited->ID);
        $this->assertSame('Header 1', $liveEdited->MenuTitle);
        $this->assertNull(
            Versioned::get_by_stage(MenuItem::class, Versioned::LIVE)->byID($new->ID)
        );
    }

    public function testADefaultSetCannotBeUnpublished(): void
    {
        Config::modify()->set(MenuSet::class, 'default_sets', ['Header']);
        $set = $this->publishHeader();

        // Not even ADMIN, which Versioned would otherwise always let through
        $this->assertFalse($set->canUnpublish());
        $this->assertFalse($set->canDelete());
        $this->assertNull($set->getCMSActions()->fieldByName('action_unpublish'));
        $this->assertNull($set->getCMSActions()->fieldByName('action_delete'));

        $admin = $this->admin(['MenuSetID' => (string) $set->ID]);

        try {
            $admin->unpublish([], Form::create($admin, 'EditForm'));
            $this->fail('Unpublishing a default set should be refused');
        } catch (\SilverStripe\Control\HTTPResponse_Exception $e) {
            $this->assertSame(403, $e->getResponse()->getStatusCode());
        }

        $this->assertTrue(MenuSet::get()->byID($set->ID)->isPublished());
    }

    public function testDeleteRefusesWithoutAMenuToDelete(): void
    {
        $admin = $this->admin();

        $this->expectException(\SilverStripe\Control\HTTPResponse_Exception::class);
        $admin->delete([], Form::create($admin, 'EditForm'));
    }

    public function testDeleteOnlyEverRemovesTheMenuItWasGiven(): void
    {
        $header = $this->header();
        $footer = $this->objFromFixture(MenuSet::class, 'footer');

        $admin = $this->admin(['MenuSetID' => (string) $header->ID]);
        $admin->delete(['ID' => $footer->ID], Form::create($admin, 'EditForm'));

        $this->assertNull(MenuSet::get()->byID($footer->ID));
        $this->assertNotNull(
            MenuSet::get()->byID($header->ID),
            'The menu that happened to be open is untouched'
        );
    }

    public function testAddingAMenuGivesItAUniqueName(): void
    {
        $before = MenuSet::get()->count();

        // A fresh controller each time: one request only ever redirects once
        foreach ([$this->admin(), $this->admin()] as $admin) {
            $admin->addMenuSet([], Form::create($admin, 'EditForm'));
        }

        $this->assertSame($before + 2, MenuSet::get()->count());

        $added = MenuSet::get()->sort('ID', 'DESC')->limit(2)->column('Name');

        $this->assertSame(['NewMenu2', 'NewMenu'], $added);
        $this->assertSame('New menu', MenuSet::get()->sort('ID', 'DESC')->first()->Title);
    }

    public function testTheNameStaysEditableUnlessTheMenuIsADefault(): void
    {
        $set = MenuSet::create();
        $set->Name = 'Sidebar Menu';
        $set->write();

        $set = MenuSet::get()->byID($set->ID);

        $this->assertSame('SidebarMenu', $set->Name, 'Spaces are removed from the reference');
        $this->assertFalse($set->getCMSFields()->dataFieldByName('Name')->isReadonly());

        $set->Name = 'Aside';
        $set->write();
        $this->assertSame('Aside', MenuSet::get()->byID($set->ID)->Name);

        Config::modify()->set(MenuSet::class, 'default_sets', ['Aside']);
        $this->assertTrue($set->getCMSFields()->dataFieldByName('Name')->isReadonly());
    }

    public function testDeletingAPublishedMenuArchivesIt(): void
    {
        $set = $this->publishHeader();
        $admin = $this->admin(['MenuSetID' => (string) $set->ID]);

        $admin->delete(['ID' => $set->ID], Form::create($admin, 'EditForm'));

        $this->assertNull(MenuSet::get()->byID($set->ID));
        $this->assertCount(
            0,
            Versioned::get_by_stage(MenuSet::class, Versioned::LIVE)->filter('ID', $set->ID)
        );
    }

    public function testDeletingALinkTakesItOffLive(): void
    {
        $set = $this->publishHeader();
        $source = MenuItemTreeSource::create()->setScopeID($set->ID);
        $item = $this->objFromFixture(MenuItem::class, 'header-2');

        $source->deleteNode($source->getNode((string) $item->ID));

        $this->assertNull(MenuItem::get()->byID($item->ID));
        $this->assertCount(
            0,
            Versioned::get_by_stage(MenuItem::class, Versioned::LIVE)->filter('ID', $item->ID)
        );
    }

    public function testRecordsThatPreDateVersioningCanBePublished(): void
    {
        $set = $this->header();

        // Simulate a row written before the extension was applied
        $set->ensureVersionExists();
        $this->assertGreaterThan(0, (int) $set->getField('Version'));

        $this->assertFalse(
            $set->ensureVersionExists(),
            'A record that already has a version is left alone'
        );
    }

    public function testDevBuildMigratesAndPublishesOnlyVersionZeroRecords(): void
    {
        $set = $this->publishHeader();
        $edited = $this->objFromFixture(MenuItem::class, 'header-1');
        $edited->MenuTitle = 'Draft title';
        $edited->write();

        $legacy = MenuItem::create();
        $legacy->MenuTitle = 'Legacy link';
        $legacy->Link = '#';
        $legacy->MenuSetID = $set->ID;
        $legacy->write();
        $this->setVersionToZero(MenuItem::class, $legacy->ID);

        MenuSet::singleton()->requireDefaultRecords();

        $liveEdited = Versioned::get_by_stage(MenuItem::class, Versioned::LIVE)->byID($edited->ID);
        $this->assertSame('Header 1', $liveEdited->MenuTitle);
        $this->assertNotNull(
            Versioned::get_by_stage(MenuItem::class, Versioned::LIVE)->byID($legacy->ID)
        );
        $this->assertGreaterThan(0, (int) MenuItem::get()->byID($legacy->ID)->getField('Version'));
    }

    public function testDevBuildMigratesALegacyMenuAndItsLegacyItems(): void
    {
        $set = $this->header();
        $this->setVersionToZero(MenuSet::class, $set->ID);

        foreach ($set->getAllMenuItems() as $item) {
            $this->setVersionToZero(MenuItem::class, $item->ID);
        }

        MenuSet::singleton()->requireDefaultRecords();

        $this->assertTrue(MenuSet::get()->byID($set->ID)->isPublished());
        $liveItems = Versioned::get_by_stage(MenuItem::class, Versioned::LIVE)
            ->filter('MenuSetID', $set->ID);
        $this->assertCount(3, $liveItems);
    }

    public function testHistoryIsAvailableForAMenu(): void
    {
        $fields = $this->header()->getCMSFields();

        $this->assertInstanceOf(
            HistoryViewerField::class,
            $fields->dataFieldByName('MenuSetHistory')
        );
    }

    /**
     * A link is edited in a narrow panel beside the tree, which is no place for a history viewer.
     * The menu's own History tab covers its links, since publishing is per menu.
     */
    public function testALinkHasNoHistoryTab(): void
    {
        $fields = $this->objFromFixture(MenuItem::class, 'header-1')->getCMSFields();

        $this->assertNull($fields->dataFieldByName('MenuItemHistory'));
        $this->assertNull($fields->fieldByName('Root.History'));
    }

    public function testAnUnsavedMenuHasNoHistoryTab(): void
    {
        $this->assertNull(MenuSet::create()->getCMSFields()->dataFieldByName('MenuSetHistory'));
    }

    public function testTheMenuPickerMarksDrafts(): void
    {
        $draft = MenuSet::create();
        $draft->Name = 'UnpublishedMenu';
        $draft->write();
        $this->assertStringContainsString('draft', $draft->getMenuAdminTitle());

        $published = $this->publishHeader();
        $this->assertStringNotContainsString('draft', $published->getMenuAdminTitle());
    }
}
