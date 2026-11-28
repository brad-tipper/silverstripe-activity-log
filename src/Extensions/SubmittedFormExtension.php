<?php

namespace BradTipper\ActivityLog\Extensions;

use BradTipper\ActivityLog\ActivityLogger;
use SilverStripe\Core\Extension;
use SilverStripe\ORM\DataObject;
use SilverStripe\UserForms\Model\Submission\SubmittedForm;

/**
 * Logs userforms submissions, including forms that do not save them. Submitted values are not copied.
 *
 * @extends Extension<SubmittedForm>
 */
class SubmittedFormExtension extends Extension
{
    /**
     * Called by userforms once a submission has been processed.
     */
    protected function updateAfterProcess(): void
    {
        $submission = $this->owner;
        $class = $submission->ParentClass;
        $parent = $class && is_a($class, DataObject::class, true) && $submission->ParentID
            ? DataObject::get($class)->byID($submission->ParentID)
            : null;

        ActivityLogger::singleton()->log('form.submitted', [
            'object' => $parent,
            'data' => $submission->ID ? ['submission_id' => (int) $submission->ID] : ['saved' => false],
        ]);
    }
}
