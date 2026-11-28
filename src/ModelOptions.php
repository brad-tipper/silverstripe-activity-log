<?php

namespace BradTipper\ActivityLog;

use BradTipper\ActivityLog\Model\ActivityLogEntry;
use SilverStripe\Core\ClassInfo;

/**
 * Resolves the tracking options for a class from `ActivityLogger.models`.
 */
class ModelOptions
{
    /**
     * Merge the settings of the class and its parents, most specific last.
     * Null means the class is not tracked.
     */
    public static function for(string $class): ?array
    {
        $models = ActivityLogger::config()->get('models') ?? [];
        // The log never tracks itself
        if (!$models || is_a($class, ActivityLogEntry::class, true)) {
            return null;
        }

        $options = null;
        foreach (ClassInfo::ancestry($class) as $ancestor) {
            if (!array_key_exists($ancestor, $models)) {
                continue;
            }
            $settings = $models[$ancestor];
            if ($settings === false || $settings === null) {
                $options = null;
                continue;
            }
            $options = static::merge($options ?? [], is_array($settings) ? $settings : []);
        }

        return $options;
    }

    private static function merge(array $parent, array $child): array
    {
        foreach ($child as $key => $value) {
            if (is_array($value) && is_array($parent[$key] ?? null)) {
                $parent[$key] = array_is_list($value)
                    ? array_values(array_unique(array_merge($parent[$key], $value)))
                    : static::merge($parent[$key], $value);
            } else {
                $parent[$key] = $value;
            }
        }
        return $parent;
    }
}
