<?php

namespace BradTipper\ActivityLog\Tests;

use BradTipper\ActivityLog\Model\ActivityLogEntry;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Security\IdentityStore;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use SilverStripe\UserForms\Model\EditableFormField\EditableTextField;
use SilverStripe\UserForms\Model\UserDefinedForm;

class AuthTrackingTest extends ActivityLogTestCase
{
    private const PASSWORD = 'Correct-Horse-Battery-9!';

    private function member(): Member
    {
        $member = Member::create(['FirstName' => 'Sam', 'Email' => 'sam@example.com']);
        $member->write();
        $member->changePassword(self::PASSWORD);
        $this->clearLog();
        return $member;
    }

    private function submitLogin(string $email, string $password): void
    {
        $this->get('Security/login');
        $this->submitForm('MemberLoginForm_LoginForm', null, ['Email' => $email, 'Password' => $password]);
    }

    private function assertNeverStored(string $secret): void
    {
        foreach (ActivityLogEntry::get() as $entry) {
            $this->assertStringNotContainsString($secret, json_encode($entry->toMap()));
        }
    }

    public function testLoginAndLogout(): void
    {
        $member = $this->member();

        $this->submitLogin('sam@example.com', self::PASSWORD);
        $this->assertSame(['auth.login Member'], $this->events());
        $entry = $this->entry('auth.login');
        $this->assertSame((int) $member->ID, $entry->MemberID);
        $this->assertSame('auth', $entry->Category);

        $this->clearLog();
        Security::setCurrentUser($member);
        Injector::inst()->get(IdentityStore::class)->logIn($member);
        $this->clearLog();
        Injector::inst()->get(IdentityStore::class)->logOut();
        $this->assertSame(['auth.logout Member'], $this->events());
        $this->assertSame((int) $member->ID, $this->entry('auth.logout')->MemberID);
        $this->assertNeverStored(self::PASSWORD);
    }

    public function testFailedLoginsAndLockout(): void
    {
        Config::modify()->set(Member::class, 'lock_out_after_incorrect_logins', 2);
        $this->member();

        $this->submitLogin('sam@example.com', 'wrong-guess-1');
        $this->assertSame(['auth.login_failed Member'], $this->events());
        $entry = $this->entry('auth.login_failed');
        $this->assertSame(0, $entry->MemberID, 'Nobody is logged in');
        $this->assertSame('sam@example.com', $entry->getJSON('ExtraData')['identifier']);

        $this->clearLog();
        $this->submitLogin('sam@example.com', 'wrong-guess-2');
        $this->assertEqualsCanonicalizing(['auth.login_failed Member', 'auth.locked_out Member'], $this->events());
        $this->assertSame('critical', $this->entry('auth.locked_out')->Severity);

        $this->clearLog();
        $this->submitLogin('nobody@example.com', 'wrong-guess-3');
        $this->assertSame(['auth.login_failed'], $this->events());
        $this->assertTrue($this->entry('auth.login_failed')->getJSON('ExtraData')['unknown_account']);
        $this->assertNeverStored('wrong-guess');
    }

    public function testPasswordChange(): void
    {
        $member = $this->member();

        $member->changePassword('Another-Long-Passw0rd!');
        $this->assertSame(['auth.password_changed Member'], $this->events());
        $this->assertNeverStored('Another-Long-Passw0rd!');
        $this->assertNeverStored(Member::get()->byID($member->ID)->Password);

        $this->logInWithPermission('ADMIN');
        $this->clearLog();
        $member->changePassword('Admin-Set-Passw0rd!!');
        $entry = $this->entry('auth.password_changed');
        $this->assertFalse($entry->getJSON('ExtraData')['by_self']);
        $this->assertNotSame((int) $member->ID, $entry->MemberID);
    }

    public function testPasswordResetRequest(): void
    {
        $member = $this->member();

        $this->get('Security/lostpassword');
        $this->submitForm('LostPasswordForm_lostPasswordForm', null, ['Email' => 'sam@example.com']);

        $entry = $this->entry('auth.password_reset_requested');
        $this->assertSame((int) $member->ID, $entry->ObjectID);
        $this->assertSame(['auth.password_reset_requested Member'], $this->events());
        $this->assertNotEmpty($this->findEmail('sam@example.com'), 'The reset must not be vetoed');
    }

    public function testFormSubmissionDoesNotCopyValues(): void
    {
        // Otherwise the first page view creates it, which is logged
        \SilverStripe\SiteConfig\SiteConfig::current_site_config();
        $form = UserDefinedForm::create(['Title' => 'Contact', 'URLSegment' => 'contact']);
        $form->write();
        $field = EditableTextField::create([
            'Name' => 'message',
            'Title' => 'Message',
            'ParentID' => $form->ID,
            'ParentClass' => UserDefinedForm::class,
        ]);
        $field->write();
        $form->publishRecursive();
        $this->clearLog();

        $this->get('contact');
        $this->submitForm('UserForm_Form_' . $form->ID, null, ['message' => 'my private message']);

        $this->assertSame(['form.submitted UserDefinedForm'], $this->events());
        $this->assertArrayHasKey('submission_id', $this->entry('form.submitted')->getJSON('ExtraData'));
        $this->assertNeverStored('my private message');
    }
}
