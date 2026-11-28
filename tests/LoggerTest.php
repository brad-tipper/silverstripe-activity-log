<?php

namespace BradTipper\ActivityLog\Tests;

use BradTipper\ActivityLog\ActivityLogger;
use BradTipper\ActivityLog\Model\ActivityLogEntry;
use BradTipper\ActivityLog\Tasks\PruneActivityLogTask;
use BradTipper\ActivityLog\Tests\Stubs\StubContextProvider;
use BradTipper\ActivityLog\Tests\Stubs\VetoExtension;
use Page;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;

class LoggerTest extends ActivityLogTestCase
{
    private function logger(): ActivityLogger
    {
        return ActivityLogger::singleton();
    }

    public function testCustomEventWithUnknownNameAndData(): void
    {
        $page = Page::create(['Title' => 'Order']);
        $page->write();

        $entry = $this->logger()->log('shop.refunded', [
            'object' => $page,
            'data' => ['amount' => 10, 'api_token' => 'abc123', 'nested' => ['client_secret' => 'xyz']],
        ]);

        $this->assertSame('shop', $entry->Category);
        $this->assertSame('info', $entry->Severity);
        $this->assertSame('10', $entry->dataValue('amount'));
        $this->assertSame('[redacted]', $entry->dataValue('api_token'));
        $this->assertSame('[redacted]', $entry->dataValue('nested.client_secret'));
        $this->assertSame('', $entry->dataValue('nested.missing'));
    }

    public function testConfiguredEventAndMessagePlaceholders(): void
    {
        $events = ActivityLogger::config()->get('events');
        $events['shop.refunded'] = [
            'severity' => 'warning',
            'category' => 'shop',
            'message' => '{actor} refunded ${data.amount}',
        ];
        Config::modify()->set(ActivityLogger::class, 'events', $events);

        $entry = $this->logger()->log('shop.refunded', ['data' => ['amount' => 10]]);

        $this->assertSame('System refunded $10', $entry->Message);
        $this->assertSame('warning', $entry->Severity);
    }

    public function testExclusions(): void
    {
        Config::modify()->set(ActivityLogger::class, 'exclude_events', ['shop.*']);
        $this->assertNull($this->logger()->log('shop.refunded'));

        $this->logInWithPermission('ADMIN');
        $email = \SilverStripe\Security\Security::getCurrentUser()->Email;
        Config::modify()->set(ActivityLogger::class, 'exclude_members', [strtoupper($email)]);
        $this->clearLog();
        $this->assertNull($this->logger()->log('other.event'));

        Config::modify()->set(ActivityLogger::class, 'enabled', false);
        $this->assertNull($this->logger()->log('other.event', ['actor' => null]));
    }

    public function testRequestDetailsAreStoredSafely(): void
    {
        Config::modify()->set(ActivityLogger::class, 'anonymise_ip', true);
        $request = new HTTPRequest('GET', 'Security/changepassword', ['t' => 'reset-token']);
        $request->setIP('203.0.113.42');
        $request->addHeader('User-Agent', 'TestAgent');
        $request->setSession(new Session([]));
        $controller = Controller::create();
        $controller->setRequest($request);
        $controller->pushCurrent();
        try {
            $entry = $this->logger()->log('test.request');
            $this->assertSame('203.0.113.0', $entry->IP);
            $this->assertSame('TestAgent', $entry->UserAgent);
            $this->assertStringNotContainsString('reset-token', json_encode($entry->toMap()));

            Config::modify()->set(ActivityLogger::class, 'exclude_ips', ['203.0.113.0/24']);
            $this->assertNull($this->logger()->log('test.request'));
        } finally {
            $controller->popCurrent();
        }
    }

    public function testLongValuesAreTruncated(): void
    {
        Config::modify()->set(ActivityLogger::class, 'max_value_length', 10);
        $entry = $this->logger()->log('test.long', ['data' => ['text' => str_repeat('é', 50)]]);
        $this->assertSame(str_repeat('é', 10) . '…', $entry->dataValue('text'));
    }

    public function testContextProviderAndModelHook(): void
    {
        Config::modify()->set(ActivityLogger::class, 'context_providers', ['stub' => StubContextProvider::class]);
        Page::add_extension(Stubs\PageDataExtension::class);
        try {
            Page::create(['Title' => 'Hooked'])->write();
        } finally {
            Page::remove_extension(Stubs\PageDataExtension::class);
        }

        $entry = $this->entry('record.created');
        $this->assertSame('acme', $entry->dataValue('tenant'));
        $this->assertSame('created:Hooked', $entry->dataValue('hook'));
    }

    public function testExtensionCanVeto(): void
    {
        ActivityLogger::add_extension(VetoExtension::class);
        try {
            $logger = ActivityLogger::create();
            $this->assertNull($logger->log('veto.me'));
            $this->assertNotNull($logger->log('keep.me'));
        } finally {
            ActivityLogger::remove_extension(VetoExtension::class);
        }
    }

    public function testWithoutLogging(): void
    {
        $this->logger()->withoutLogging(fn () => Page::create(['Title' => 'Quiet'])->write());
        $this->assertSame([], $this->events());
    }

    public function testFailuresDoNotBreakTheSave(): void
    {
        Config::modify()->set(ActivityLogger::class, 'throw_errors', false);
        Config::modify()->set(ActivityLogger::class, 'context_providers', ['bad' => \stdClass::class]);

        $page = Page::create(['Title' => 'Still saved']);
        $page->write();

        $this->assertTrue($page->isInDB());
        $this->assertSame([], $this->events());
    }

    public function testPrune(): void
    {
        DBDatetime::set_mock_now('2020-01-01 00:00:00');
        $this->logger()->log('test.old');
        DBDatetime::clear_mock_now();
        $this->logger()->log('test.new');

        $buffer = new BufferedOutput();
        $task = PruneActivityLogTask::create();
        $input = new ArrayInput(['--days' => '30'], new InputDefinition($task->getOptions()));
        $exit = $task->run($input, new PolyOutput(PolyOutput::FORMAT_ANSI, wrappedOutput: $buffer));

        $this->assertSame(0, $exit);
        $this->assertSame(['test.new'], $this->events());
        $this->assertStringContainsString('Deleted 1 entries', $buffer->fetch());
    }
}
