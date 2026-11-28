<?php

namespace BradTipper\ActivityLog\Tests;

use BradTipper\ActivityLog\Admin\ActivityLogAdmin;
use Page;
use SilverStripe\Core\Config\Config;
use SilverStripe\Forms\GridField\GridFieldExportButton;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;

class MemberActivityTest extends ActivityLogTestCase
{
    private function member(string $email): Member
    {
        $member = Member::create(['FirstName' => 'Sam', 'Email' => $email]);
        $member->write();
        return $member;
    }

    /**
     * @return string[] "event ShortClass" for one of the grids on a record's Activity tab
     */
    private function rows(Member|Group $record, string $grid): array
    {
        $rows = [];
        foreach ($record->getCMSFields()->dataFieldByName($grid)->getList()->sort('ID') as $entry) {
            $rows[] = $entry->Event . ' ' . substr(strrchr('\\' . $entry->ObjectClass, '\\'), 1);
        }
        return $rows;
    }

    public function testMemberShowsWhatTheyDidAndWhatWasDoneToThem(): void
    {
        $editor = $this->member('editor@example.com');
        $this->logInWithPermission('ADMIN');
        $admin = Security::getCurrentUser();
        $this->clearLog();

        // Done to the editor, by the admin
        $editor->Surname = 'Changed';
        $editor->write();
        // Done by the editor
        $this->logInAs($editor);
        $page = Page::create(['Title' => 'Written by the editor']);
        $page->write();
        $this->logInAs($admin);

        $this->assertSame(['auth.login Member', 'record.created Page'], $this->rows($editor, 'ActivityLogByMember'));
        $this->assertSame(['record.updated Member', 'auth.login Member'], $this->rows($editor, 'ActivityLogHistory'));
        $this->assertContains('record.updated Member', $this->rows($admin, 'ActivityLogByMember'));
        $this->assertNotContains('record.created Page', $this->rows($admin, 'ActivityLogByMember'));
    }

    public function testGroupChangesShowOnBothRecords(): void
    {
        $member = $this->member('joiner@example.com');
        $group = Group::create(['Title' => 'Editors']);
        $group->write();
        $this->logInWithPermission('ADMIN');
        $admin = Security::getCurrentUser();
        $this->clearLog();

        // From the group's side, the entry is filed under the group
        $group->Members()->add($member);
        $this->assertSame(['relation.added Group'], $this->rows($member, 'ActivityLogHistory'));
        $group->Members()->remove($member);
        // And from the member's side, under the member
        $member->Groups()->add($group);

        $expected = ['relation.added Group', 'relation.removed Group', 'relation.added Member'];
        $this->assertSame($expected, $this->rows($member, 'ActivityLogHistory'));
        $this->assertSame($expected, $this->rows($group, 'ActivityLogHistory'));
        $this->assertSame($expected, $this->rows($admin, 'ActivityLogByMember'));
    }

    public function testMemberViewNeedsPermissionAndCanBeSwitchedOff(): void
    {
        $member = $this->member('quiet@example.com');
        $this->logInWithPermission('ADMIN');
        $grid = $member->getCMSFields()->dataFieldByName('ActivityLogByMember');
        $this->assertNotNull($grid->getConfig()->getComponentByType(GridFieldExportButton::class));

        Config::modify()->set(ActivityLogAdmin::class, 'export', false);
        $grid = $member->getCMSFields()->dataFieldByName('ActivityLogByMember');
        $this->assertNull($grid->getConfig()->getComponentByType(GridFieldExportButton::class));

        Config::modify()->set(ActivityLogAdmin::class, 'member_actions', false);
        $fields = $member->getCMSFields();
        $this->assertNull($fields->dataFieldByName('ActivityLogByMember'));
        $this->assertNotNull($fields->dataFieldByName('ActivityLogHistory'));

        $this->logOut();
        Config::modify()->set(ActivityLogAdmin::class, 'member_actions', true);
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $this->assertNull($member->getCMSFields()->dataFieldByName('ActivityLogByMember'));
    }

    public function testQueuedJobChangesBelongToTheRunAsMember(): void
    {
        $runner = $this->member('runner@example.com');
        $this->logOut();
        $this->clearLog();
        // How queuedjobs sets its "run as" member from the command line
        $_SESSION['loggedInAs'] = $runner->ID;

        try {
            Group::create(['Title' => 'Made by a job'])->write();
            $runner->changePassword('A-new-Passw0rd-for-the-job!');
        } finally {
            unset($_SESSION['loggedInAs']);
        }
        Group::create(['Title' => 'Made by nobody'])->write();

        $this->logInWithPermission('ADMIN');
        $mine = $this->rows($runner, 'ActivityLogByMember');
        $this->assertContains('record.created Group', $mine);
        $this->assertContains('auth.password_changed Member', $mine);
        $this->assertTrue((bool) $this->entry('auth.password_changed')->getJSON('ExtraData')['by_self']);
        $this->assertSame('System', $this->entry('record.created')->ActorName);
    }
}
