<?php

namespace BradTipper\ActivityLog;

use SilverStripe\ORM\DataObject;

/**
 * Adds custom data to log entries. Register under `ActivityLogger.context_providers`.
 */
interface ActivityContextProvider
{
    /**
     * @param string $event e.g. "record.updated"
     * @param DataObject|null $object the record the event is about
     * @param array $data data collected so far
     * @return array values to merge into the entry's data
     */
    public function getActivityContext(string $event, ?DataObject $object, array $data): array;
}
