<?php

namespace BradTipper\ActivityLog\Tests;

use BradTipper\ActivityLog\ActivityLogger;
use BradTipper\ActivityLog\Model\ActivityLogEntry;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\FunctionalTest;

abstract class ActivityLogTestCase extends FunctionalTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        Config::modify()->set(ActivityLogger::class, 'throw_errors', true);
        $this->logOut();
        $this->clearLog();
    }

    protected function clearLog(): void
    {
        foreach (ActivityLogEntry::get() as $entry) {
            $entry->delete();
        }
    }

    /**
     * Entries in the order they happened, as "event ShortClass".
     */
    protected function events(): array
    {
        $events = [];
        foreach (ActivityLogEntry::get()->sort('ID') as $entry) {
            $class = $entry->ObjectClass ? substr(strrchr('\\' . $entry->ObjectClass, '\\'), 1) : '';
            $events[] = trim($entry->Event . ' ' . $class);
        }
        return $events;
    }

    protected function entry(string $event): ActivityLogEntry
    {
        $entry = ActivityLogEntry::get()->filter('Event', $event)->sort('ID', 'DESC')->first();
        $this->assertNotNull($entry, "No '{$event}' entry. Logged: " . implode(', ', $this->events()));
        return $entry;
    }
}
