<?php

namespace BradTipper\ActivityLog\Jobs;

use BradTipper\ActivityLog\ActivityLogger;
use Psr\Log\LoggerInterface;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

/**
 * Prunes the activity log, then runs again when ActivityLogger.prune_schedule says.
 */
class PruneActivityLogJob extends AbstractQueuedJob
{
    private const DEFAULT_SCHEDULE = 'tomorrow 02:00';

    public function __construct($params = [])
    {
        parent::__construct($params);
        // Part of the job's signature, and shows when a queued run was made with an old schedule
        $this->schedule = (string) ActivityLogger::config()->get('prune_schedule');
    }

    public function getTitle()
    {
        return 'Prune the activity log';
    }

    public function setup()
    {
        parent::setup();
        $this->totalSteps = 1;
    }

    public function process()
    {
        if (self::isEnabled()) {
            // Queued before pruning, so a failed run does not end the schedule
            self::queueNext();
            $days = (int) ActivityLogger::config()->get('retention_days');
            $deleted = ActivityLogger::singleton()->prune($days);
            $this->addMessage("Deleted {$deleted} entries older than {$days} days.");
        } else {
            $this->addMessage('Automatic pruning is off; nothing deleted.');
        }

        $this->currentStep = 1;
        $this->isComplete = true;
    }

    /**
     * Makes the queue match the config: one waiting job, or none when pruning is off.
     * Jobs which are running or paused are left alone.
     */
    public static function ensureScheduled(): void
    {
        $jobs = QueuedJobDescriptor::get()->filter('Implementation', static::class);
        $busy = $jobs->filter('JobStatus', [
            QueuedJob::STATUS_INIT,
            QueuedJob::STATUS_RUN,
            QueuedJob::STATUS_WAIT,
            QueuedJob::STATUS_PAUSED,
        ])->exists();

        $signature = Injector::inst()->create(static::class)->getSignature();
        $keep = false;
        foreach ($jobs->filter('JobStatus', QueuedJob::STATUS_NEW) as $descriptor) {
            if (!$keep && self::isEnabled() && $descriptor->Signature === $signature) {
                $keep = true;
            } else {
                $descriptor->delete();
            }
        }

        if (!$keep && !$busy && self::isEnabled()) {
            self::queueNext();
        }
    }

    /**
     * When the next run is due, or null when pruning is off.
     */
    public static function nextRun(): ?string
    {
        if (!self::isEnabled()) {
            return null;
        }
        $schedule = (string) ActivityLogger::config()->get('prune_schedule');
        $now = DBDatetime::now()->getTimestamp();
        $next = strtotime($schedule, $now);
        // A time which is not in the future would make the job run over and over
        if ($next === false || $next <= $now) {
            Injector::inst()->get(LoggerInterface::class)->error(sprintf(
                'Activity log: prune_schedule "%s" does not give a future time, so "%s" is used',
                $schedule,
                self::DEFAULT_SCHEDULE
            ));
            $next = strtotime(self::DEFAULT_SCHEDULE, $now);
        }
        return date('Y-m-d H:i:s', $next);
    }

    private static function isEnabled(): bool
    {
        return ActivityLogger::config()->get('prune_schedule')
            && (int) ActivityLogger::config()->get('retention_days') > 0;
    }

    private static function queueNext(): void
    {
        // User 0: scheduled runs belong to the system, not whoever happened to queue them
        QueuedJobService::singleton()->queueJob(Injector::inst()->create(static::class), self::nextRun(), 0);
    }
}
