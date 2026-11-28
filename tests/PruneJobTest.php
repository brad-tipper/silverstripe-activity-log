<?php

namespace BradTipper\ActivityLog\Tests;

use BradTipper\ActivityLog\ActivityLogger;
use BradTipper\ActivityLog\Jobs\PruneActivityLogJob;
use BradTipper\ActivityLog\Tests\Stubs\FailingLogger;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

class PruneJobTest extends ActivityLogTestCase
{
    private const NOW = '2026-03-10 14:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        DBDatetime::set_mock_now(self::NOW);
        foreach (QueuedJobDescriptor::get() as $descriptor) {
            $descriptor->delete();
        }
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    private function configure(string $key, mixed $value): void
    {
        Config::modify()->set(ActivityLogger::class, $key, $value);
    }

    /**
     * @return array<int, string> "status start-time" for each prune job, oldest first
     */
    private function jobs(): array
    {
        $jobs = [];
        $list = QueuedJobDescriptor::get()->filter('Implementation', PruneActivityLogJob::class)->sort('ID');
        foreach ($list as $descriptor) {
            $jobs[] = $descriptor->JobStatus . ' ' . $descriptor->StartAfter;
        }
        return $jobs;
    }

    private function pending(): QueuedJobDescriptor
    {
        return QueuedJobDescriptor::get()->filter([
            'Implementation' => PruneActivityLogJob::class,
            'JobStatus' => QueuedJob::STATUS_NEW,
        ])->first();
    }

    private function seedOldAndNew(): void
    {
        DBDatetime::set_mock_now('2020-01-01 00:00:00');
        ActivityLogger::singleton()->log('test.old');
        DBDatetime::set_mock_now(self::NOW);
        ActivityLogger::singleton()->log('test.new');
    }

    public function testSchedulesOneJob(): void
    {
        PruneActivityLogJob::ensureScheduled();
        PruneActivityLogJob::ensureScheduled();

        $this->assertSame(['New 2026-03-11 02:00:00'], $this->jobs());
        $this->assertSame(0, (int) $this->pending()->RunAsID);
    }

    public function testChangedScheduleReplacesTheWaitingJob(): void
    {
        PruneActivityLogJob::ensureScheduled();
        $this->configure('prune_schedule', '+6 hours');

        PruneActivityLogJob::ensureScheduled();

        $this->assertSame(['New 2026-03-10 20:00:00'], $this->jobs());
    }

    public function testTurningPruningOffRemovesTheWaitingJob(): void
    {
        foreach (['prune_schedule' => false, 'retention_days' => 0] as $key => $value) {
            Config::nest();
            PruneActivityLogJob::ensureScheduled();
            $this->assertCount(1, $this->jobs());

            $this->configure($key, $value);
            PruneActivityLogJob::ensureScheduled();

            $this->assertSame([], $this->jobs(), $key);
            Config::unnest();
        }
    }

    public function testRunningAndPausedJobsAreLeftAlone(): void
    {
        foreach ([QueuedJob::STATUS_RUN, QueuedJob::STATUS_PAUSED] as $status) {
            PruneActivityLogJob::ensureScheduled();
            $descriptor = $this->pending();
            $descriptor->JobStatus = $status;
            $descriptor->write();

            PruneActivityLogJob::ensureScheduled();

            $this->assertSame(["{$status} 2026-03-11 02:00:00"], $this->jobs());
            $descriptor->delete();
        }
    }

    public function testBrokenJobIsReplaced(): void
    {
        PruneActivityLogJob::ensureScheduled();
        $descriptor = $this->pending();
        $descriptor->JobStatus = QueuedJob::STATUS_BROKEN;
        $descriptor->write();

        PruneActivityLogJob::ensureScheduled();

        $this->assertSame(['Broken 2026-03-11 02:00:00', 'New 2026-03-11 02:00:00'], $this->jobs());
    }

    public function testRunPrunesAndRequeues(): void
    {
        $this->seedOldAndNew();
        PruneActivityLogJob::ensureScheduled();
        $first = $this->pending()->ID;

        DBDatetime::set_mock_now('2026-03-11 02:01:00');
        $this->assertTrue(QueuedJobService::singleton()->runJob($first));

        $this->assertSame(['test.new'], $this->events());
        $this->assertSame(['Complete 2026-03-11 02:00:00', 'New 2026-03-12 02:00:00'], $this->jobs());

        // The next run works the same way, so the chain keeps going
        DBDatetime::set_mock_now('2026-03-12 02:01:00');
        $this->assertTrue(QueuedJobService::singleton()->runJob($this->pending()->ID));
        $this->assertSame('New 2026-03-13 02:00:00', $this->jobs()[2]);
    }

    public function testJobDoesNothingOnceTurnedOff(): void
    {
        $this->seedOldAndNew();
        PruneActivityLogJob::ensureScheduled();
        $id = $this->pending()->ID;
        $this->configure('prune_schedule', false);

        QueuedJobService::singleton()->runJob($id);

        $this->assertSame(['test.old', 'test.new'], $this->events());
        $this->assertSame(['Complete 2026-03-11 02:00:00'], $this->jobs());
    }

    public function testFailedRunStillHasANextRun(): void
    {
        PruneActivityLogJob::ensureScheduled();
        $id = $this->pending()->ID;
        Injector::inst()->registerService(new FailingLogger(), ActivityLogger::class);

        QueuedJobService::singleton()->runJob($id);

        $this->assertSame(['Broken 2026-03-11 02:00:00', 'New 2026-03-11 02:00:00'], $this->jobs());
    }

    public function testScheduleWhichIsNotInTheFutureFallsBack(): void
    {
        foreach (['today 02:00', 'not a time', '-1 day', 'now'] as $schedule) {
            $this->configure('prune_schedule', $schedule);
            $this->assertSame('2026-03-11 02:00:00', PruneActivityLogJob::nextRun(), $schedule);
        }
        $this->configure('prune_schedule', 'next sunday 03:30');
        $this->assertSame('2026-03-15 03:30:00', PruneActivityLogJob::nextRun());
    }
}
