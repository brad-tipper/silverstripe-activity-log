<?php

namespace BradTipper\ActivityLog\Tests;

use DNADesign\Elemental\Extensions\ElementalPageExtension;
use DNADesign\Elemental\Models\ElementContent;
use Page;
use SilverStripe\Assets\File;
use SilverStripe\Core\Config\Config;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\UserForms\Model\EditableFormField\EditableTextField;
use SilverStripe\UserForms\Model\Recipient\EmailRecipient;
use SilverStripe\UserForms\Model\UserDefinedForm;
use SilverStripe\Versioned\Versioned;
use BradTipper\ActivityLog\ActivityLogger;
use BradTipper\ActivityLog\Model\ActivityLogEntry;

class ContentTrackingTest extends ActivityLogTestCase
{
    protected static $required_extensions = [
        Page::class => [ElementalPageExtension::class],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // As in the CMS; Elemental only creates block areas on the draft stage
        Versioned::set_stage(Versioned::DRAFT);
    }

    private function page(): Page
    {
        $page = Page::create(['Title' => 'About']);
        $page->write();
        return $page;
    }

    public function testPageLifecycleLogsOneEntryPerOperation(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->clearLog();

        $page = $this->page();
        $this->assertSame(['record.created Page'], $this->events());

        $this->clearLog();
        $page->Title = 'About us';
        $page->write();
        $this->assertSame(['record.updated Page'], $this->events());
        $changes = $this->entry('record.updated')->getJSON('Changes');
        $this->assertSame(['old' => 'About', 'new' => 'About us'], $changes['Title']);

        $this->clearLog();
        $page->publishRecursive();
        $this->assertSame(['record.published Page'], $this->events());

        $this->clearLog();
        $page->publishSingle();
        $this->assertSame(['record.published Page'], $this->events());

        $this->clearLog();
        $page->doUnpublish();
        $this->assertSame(['record.unpublished Page'], $this->events());

        $page->publishRecursive();
        $page->Title = 'Draft title';
        $page->write();
        $this->clearLog();
        $page->doRevertToLive();
        $this->assertSame(['record.rolled_back Page'], $this->events());

        $this->clearLog();
        $id = $page->ID;
        $page->doArchive();
        $this->assertSame(['record.archived Page'], $this->events());
        $this->assertSame($id, $this->entry('record.archived')->ObjectID);

        $this->clearLog();
        $archived = Versioned::get_latest_version(\SilverStripe\CMS\Model\SiteTree::class, $id);
        $archived->doRestoreToStage();
        $this->assertSame(['record.restored Page'], $this->events());
    }

    public function testDraftOnlyDeleteIsLogged(): void
    {
        $page = $this->page();
        $this->clearLog();

        $page->delete();
        $this->assertSame(['record.deleted Page'], $this->events());
    }

    public function testSaveWithoutMeaningfulChangeIsNotLogged(): void
    {
        $page = $this->page();
        $this->clearLog();

        $page->write();
        $page->forceChange()->write();
        $page->Sort = 99;
        $page->write();
        $this->assertSame([], $this->events());
    }

    public function testEntryRecordsActorAndCategory(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->clearLog();
        $this->page();

        $entry = $this->entry('record.created');
        $member = \SilverStripe\Security\Security::getCurrentUser();
        $this->assertSame((int) $member->ID, $entry->MemberID);
        $this->assertSame('content', $entry->Category);
        $this->assertSame('About', $entry->ObjectTitle);
        $this->assertStringContainsString('created Page "About"', $entry->Message);
    }

    public function testElementalBlocksIncludeTheirPage(): void
    {
        $page = $this->page();
        $this->clearLog();

        $block = ElementContent::create(['Title' => 'Intro', 'HTML' => '<p>Hi</p>']);
        $block->ParentID = $page->ElementalAreaID;
        $block->write();

        $entry = $this->entry('record.created');
        $this->assertSame(ElementContent::class, $entry->ObjectClass);
        $this->assertSame('About', $entry->getJSON('ExtraData')['page'] ?? null);

        $this->clearLog();
        $block->publishSingle();
        $this->assertSame(['record.published ElementContent'], $this->events());
    }

    public function testUserFormFieldsAndRecipients(): void
    {
        $form = UserDefinedForm::create(['Title' => 'Contact']);
        $form->write();
        $this->clearLog();

        $field = EditableTextField::create(
            ['Title' => 'Name', 'ParentID' => $form->ID, 'ParentClass' => UserDefinedForm::class]
        );
        $field->write();
        $recipient = EmailRecipient::create([
            'EmailAddress' => 'to@example.com',
            'EmailFrom' => 'from@example.com',
            'EmailSubject' => 'Hi',
            'FormID' => $form->ID,
            'FormClass' => UserDefinedForm::class,
        ]);
        $recipient->write();

        $this->assertSame(
            ['record.created EditableTextField', 'record.created EmailRecipient'],
            $this->events()
        );
        $this->assertSame('forms', $this->entry('record.created')->Category);
        $this->assertSame('to@example.com', $this->entry('record.created')->ObjectTitle);

        $this->clearLog();
        $form->publishRecursive();
        // Field publishes are switched off; the page publish says it all
        $this->assertSame(['record.published UserDefinedForm'], $this->events());
    }

    public function testFilesAndSiteSettings(): void
    {
        $file = File::create();
        $file->setFromString('hello', 'hello.txt');
        $file->write();
        $this->assertSame(['record.created File'], $this->events());

        $config = SiteConfig::current_site_config();
        $this->clearLog();
        $config->Title = 'New site title';
        $config->write();
        $this->assertSame(['record.updated SiteConfig'], $this->events());
        $this->assertSame('settings', $this->entry('record.updated')->Category);
    }

    public function testGroupMembershipFromEitherSideAndPermissions(): void
    {
        $group = Group::create(['Title' => 'Editors', 'Code' => 'editors']);
        $group->write();
        $member = Member::create(['FirstName' => 'Sam', 'Email' => 'sam@example.com']);
        $member->write();

        $this->clearLog();
        $group->Members()->add($member);
        $this->assertSame(['relation.added Group'], $this->events());
        $entry = $this->entry('relation.added');
        $this->assertSame('permissions', $entry->Category);
        $this->assertSame('Sam', $entry->getJSON('ExtraData')['item']);

        $this->clearLog();
        $group->Members()->remove($member);
        $this->assertSame(['relation.removed Group'], $this->events());

        $this->clearLog();
        $member->Groups()->add($group);
        $this->assertSame(['relation.added Member'], $this->events());

        $this->clearLog();
        $member->DirectGroups()->setByIDList([]);
        $this->assertSame(['relation.removed Member'], $this->events());

        $this->clearLog();
        Permission::grant($group->ID, 'ADMIN');
        $entry = $this->entry('record.created');
        $this->assertSame('ADMIN', $entry->ObjectTitle);
        $this->assertSame('warning', $entry->Severity);
        $this->assertSame('Editors', $entry->getJSON('ExtraData')['group']);
    }

    public function testModelsAndEventsCanBeSwitchedOff(): void
    {
        $models = ActivityLogger::config()->get('models');
        $models[\SilverStripe\CMS\Model\SiteTree::class]['events'] = ['created' => false];
        $models[File::class] = false;
        Config::modify()->set(ActivityLogger::class, 'models', $models);

        $page = $this->page();
        $file = File::create(['Name' => 'a.txt']);
        $file->write();
        $this->assertSame([], $this->events());

        $page->Title = 'Changed';
        $page->write();
        $this->assertSame(['record.updated Page'], $this->events());
    }

    public function testValuesAreOptionalPerModel(): void
    {
        $models = ActivityLogger::config()->get('models');
        $models[\SilverStripe\CMS\Model\SiteTree::class]['record_changes'] = false;
        Config::modify()->set(ActivityLogger::class, 'models', $models);

        $page = $this->page();
        $page->Title = 'Changed';
        $page->write();

        $entry = $this->entry('record.updated');
        $this->assertSame([], $entry->getJSON('Changes'));
        $this->assertStringContainsString('Title', $entry->Message);
    }

    public function testEveryEntryIsReadOnly(): void
    {
        $this->page();
        $this->logInWithPermission('ADMIN');
        $entry = ActivityLogEntry::get()->first();

        $this->assertTrue($entry->canView());
        $this->assertFalse($entry->canEdit());
        $this->assertFalse($entry->canDelete());
        $this->assertFalse($entry->canCreate());
    }
}
