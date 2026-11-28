<?php

namespace BradTipper\ActivityLog\Extensions;

use BradTipper\ActivityLog\ActivityLogger;
use BradTipper\ActivityLog\Jobs\PruneActivityLogJob;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\Command\DbBuild;
use SilverStripe\PolyExecution\PolyOutput;

/**
 * Records a database build as one entry, without logging the default records it writes,
 * and schedules the prune job.
 *
 * @extends Extension<DbBuild>
 */
class DbBuildExtension extends Extension
{
    protected function onBeforeBuild(): void
    {
        ActivityLogger::singleton()->suspend();
    }

    protected function onAfterBuild(PolyOutput $output, bool $populate = true, bool $testMode = false): void
    {
        ActivityLogger::singleton()->resume();
        if (!$testMode) {
            ActivityLogger::singleton()->log('system.build');
            PruneActivityLogJob::ensureScheduled();
        }
    }
}
