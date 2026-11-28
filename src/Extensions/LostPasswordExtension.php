<?php

namespace BradTipper\ActivityLog\Extensions;

use BradTipper\ActivityLog\ActivityLogger;
use SilverStripe\Core\Extension;
use SilverStripe\Security\Member;
use SilverStripe\Security\MemberAuthenticator\LostPasswordHandler;

/**
 * @extends Extension<LostPasswordHandler>
 */
class LostPasswordExtension extends Extension
{
    /**
     * Must not return false: that would veto the password reset.
     */
    protected function onForgotPassword(?Member $member = null): void
    {
        $submitted = $this->owner->getRequest()?->postVar('Email');
        $identifier = $member?->Email ?: (is_string($submitted) ? mb_substr($submitted, 0, 255) : '');

        ActivityLogger::singleton()->log('auth.password_reset_requested', [
            'object' => $member,
            'actor' => null,
            'data' => ['identifier' => $identifier] + ($member ? [] : ['unknown_account' => true]),
        ]);
    }
}
