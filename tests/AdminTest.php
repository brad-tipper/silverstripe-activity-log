<?php

namespace BradTipper\ActivityLog\Tests;

use BradTipper\ActivityLog\ActivityLogger;
use BradTipper\ActivityLog\Admin\ActivityLogAdmin;
use BradTipper\ActivityLog\Model\ActivityLogEntry;
use Page;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\GridField\GridFieldExportButton;
use SilverStripe\Forms\GridField\GridFieldFilterHeader;
use SilverStripe\Security\Group;
use SilverStripe\Security\Security;

class AdminTest extends ActivityLogTestCase
{
    private function seed(): void
    {
        ActivityLogger::singleton()->log('shop.refunded', [
            'category' => 'content',
            'message' => 'Refund <script>alert(1)</script>',
            'data' => ['order' => 'ORDER-77'],
            'changes' => ['Title' => ['old' => '<img src=x onerror=alert(2)>', 'new' => '=HYPERLINK("x")']],
        ]);
        ActivityLogger::singleton()->log('auth.login', ['message' => 'Security entry']);
    }

    private function grid(string $tab)
    {
        $admin = ActivityLogAdmin::create();
        $request = new HTTPRequest('GET', "admin/activity-log/{$tab}");
        $request->setSession($this->session());
        Injector::inst()->registerService($request, HTTPRequest::class);
        $request->setRouteParams(['ModelClass' => $tab]);
        $admin->setRequest($request);
        $admin->pushCurrent();
        try {
            $admin->doInit();
            return $admin->getEditForm()->Fields()->first();
        } finally {
            $admin->popCurrent();
        }
    }

    public function testViewsFilterTheirGrid(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->clearLog();
        $this->seed();

        $response = $this->get('admin/activity-log');
        $this->assertSame(200, $response->getStatusCode());
        $body = $response->getBody();
        foreach (['All activity', 'Security', 'Content', 'Forms'] as $title) {
            $this->assertStringContainsString($title, $body);
        }
        $this->assertStringContainsString('Security entry', $body);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $body);

        $security = $this->get('admin/activity-log/security')->getBody();
        $this->assertStringContainsString('Security entry', $security);
        $this->assertStringNotContainsString('Refund', $security);
    }

    public function testViewsColumnsAndExportAreConfigurable(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->clearLog();
        $this->seed();

        $views = ActivityLogAdmin::config()->get('views');
        $views['forms'] = false;
        $views['shop'] = [
            'title' => 'Shop',
            'filters' => ['Event' => 'shop.refunded'],
            'columns' => ['Message' => 'What', 'Data.order' => 'Order number'],
        ];
        Config::modify()->set(ActivityLogAdmin::class, 'views', $views);
        Config::modify()->set(ActivityLogAdmin::class, 'export', false);

        $body = $this->get('admin/activity-log/shop')->getBody();
        $this->assertStringContainsString('Order number', $body);
        $this->assertStringContainsString('ORDER-77', $body);
        $this->assertStringNotContainsString('Security entry', $body);
        $this->assertStringNotContainsString('action_export', $body);
        $this->assertStringNotContainsString('admin/activity-log/forms', $body);
    }

    public function testViewSortAndMultiValueFilters(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->clearLog();
        $this->seed();
        $views = ActivityLogAdmin::config()->get('views');
        $views['oldest'] = [
            'title' => 'Oldest first',
            'filters' => ['Severity' => ['info', 'warning']],
            'sort' => 'Created ASC',
        ];
        Config::modify()->set(ActivityLogAdmin::class, 'views', $views);

        $list = $this->grid('oldest')->getList();

        $this->assertSame(['shop.refunded', 'auth.login'], $list->column('Event'));
    }

    public function testDetailViewEscapesStoredValues(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->clearLog();
        $this->seed();
        $entry = $this->entry('shop.refunded');

        $response = $this->get("admin/activity-log/all/EditForm/field/all/item/{$entry->ID}/view");
        $body = $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('ORDER-77', $body);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $body);
        $this->assertStringNotContainsString('<img src=x', $body);
        $this->assertStringNotContainsString('<script>alert(1)', $body);
    }

    public function testExportIsComplete(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->clearLog();
        $this->seed();

        $grid = $this->grid('content');
        $csv = $grid->getConfig()->getComponentByType(GridFieldExportButton::class)->generateExportFileData($grid);

        $this->assertStringContainsString('ORDER-77', $csv);
        $this->assertStringContainsString('shop.refunded', $csv);
        $this->assertStringNotContainsString('auth.login', $csv);

        // Empty columns stay empty: the exporter retries them using the heading as a field name
        $grid = $this->grid('security');
        $csv = $grid->getConfig()->getComponentByType(GridFieldExportButton::class)->generateExportFileData($grid);
        $this->assertStringContainsString('auth.login', $csv);
        $this->assertStringNotContainsString(ActivityLogEntry::class, $csv);
    }

    public function testSearchFilters(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->clearLog();
        $this->seed();
        $context = \BradTipper\ActivityLog\Model\ActivityLogEntry::singleton()->getDefaultSearchContext();
        $names = array_map(fn ($field) => $field->getName(), $context->getSearchFields()->toArray());

        $this->assertContains('Created', array_map(fn ($name) => preg_replace('/_Search.*/', '', $name), $names));
        $this->assertContains('Event', $names);

        $this->assertSame(1, $context->getQuery(['Event' => 'auth.login'])->count());
        $this->assertSame(1, $context->getQuery(['q' => 'Refund'])->count());
        $today = date('Y-m-d');
        $between = fn (string $from, string $to) => $context
            ->getQuery(['Created_SearchFrom' => $from, 'Created_SearchTo' => $to])
            ->count();
        $this->assertSame(2, $between($today, $today));
        $this->assertSame(0, $between('2000-01-01', '2000-01-02'));
    }

    public function testGridsOfferSearch(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->clearLog();
        $this->seed();

        $this->assertStringContainsString('GridField_all_SearchForm', $this->get('admin/activity-log')->getBody());

        $response = $this->get(
            'admin/activity-log/all/EditForm/field/all/SearchForm/schema',
            null,
            ['X-Formschema-Request' => 'schema,state']
        );
        $this->assertSame(200, $response->getStatusCode());
        foreach (['Created_SearchFrom', 'Created_SearchTo', 'Event', 'Severity', 'ActorName', 'IP'] as $name) {
            $this->assertStringContainsString($name, $response->getBody());
        }

        $header = $this->grid('all')->getConfig()->getComponentByType(GridFieldFilterHeader::class);
        $this->assertNotNull($header);
        $user = Page::create(['Title' => 'With history']);
        $user->write();
        $this->assertNotNull(
            $user->getCMSFields()->dataFieldByName('ActivityLogHistory')
                ->getConfig()->getComponentByType(GridFieldFilterHeader::class)
        );
    }

    public function testAccessNeedsPermission(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $this->autoFollowRedirection = false;

        $this->assertNotSame(200, $this->get('admin/activity-log')->getStatusCode());
    }

    public function testHistoryTabOnRecords(): void
    {
        $this->logInWithPermission('ADMIN');
        $page = Page::create(['Title' => 'With history']);
        $page->write();
        $group = Group::create(['Title' => 'G']);
        $group->write();

        $member = Security::getCurrentUser();
        foreach ([$page, $group, $member] as $record) {
            $this->assertNotNull(
                $record->getCMSFields()->dataFieldByName('ActivityLogHistory'),
                get_class($record) . ' has no history tab'
            );
        }
        $this->assertSame(1, $page->getCMSFields()->dataFieldByName('ActivityLogHistory')->getList()->count());

        $this->logOut();
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $this->assertNull($page->getCMSFields()->dataFieldByName('ActivityLogHistory'));
    }
}
