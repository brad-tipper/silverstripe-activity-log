<?php

namespace BradTipper\ActivityLog\Tests;

use BradTipper\ActivityLog\ActivityLogger;
use BradTipper\ActivityLog\Admin\ActivityLogAdmin;
use BradTipper\ActivityLog\Model\ActivityLogEntry;
use BradTipper\ActivityLog\Tests\Stubs\TenantColumnExtension;
use BradTipper\ActivityLog\Tests\Stubs\TenantStampExtension;
use SilverStripe\Core\Config\Config;

/**
 * The "real column" recipe from docs/extending.md.
 */
class CustomColumnTest extends ActivityLogTestCase
{
    protected static $required_extensions = [
        ActivityLogEntry::class => [TenantColumnExtension::class],
        ActivityLogger::class => [TenantStampExtension::class],
    ];

    public function testColumnCanBeFilledShownAndSearched(): void
    {
        Config::modify()->merge(ActivityLogEntry::class, 'search_filters', ['Tenant' => true]);
        Config::modify()->merge(ActivityLogAdmin::class, 'columns', ['Tenant' => 'Tenant name']);
        $this->logInWithPermission('ADMIN');
        $this->clearLog();

        ActivityLogger::create()->log('shop.refunded');

        $this->assertSame('acme', $this->entry('shop.refunded')->Tenant);
        $context = ActivityLogEntry::singleton()->getDefaultSearchContext();
        $this->assertSame(1, $context->getQuery(['Tenant' => 'acm'])->count());
        $this->assertSame(0, $context->getQuery(['Tenant' => 'other'])->count());

        $body = $this->get('admin/activity-log')->getBody();
        $this->assertStringContainsString('Tenant name', $body);
        $this->assertStringContainsString('acme', $body);
    }
}
