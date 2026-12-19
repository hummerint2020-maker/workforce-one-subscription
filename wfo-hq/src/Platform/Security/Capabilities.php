<?php

namespace WfoHq\Platform\Security;

/**
 * One capability for everything in HQ. It goes to one person (the user who activates the plugin),
 * never to the administrator role, so another admin account on the server cannot open HQ.
 */
final class Capabilities
{
    public const MANAGE = 'wfohq_manage';

    /**
     * Gives the capability to the activating admin, but only while nobody holds it: otherwise any administrator
     * could deactivate and reactivate the plugin to give it to themselves.
     *
     * @return bool true when the activating user now holds the capability
     */
    public static function grantOnActivation(): bool
    {
        $user = wp_get_current_user();
        if ($user->exists() && $user->has_cap(self::MANAGE)) {
            return true;
        }
        if (self::anyoneHolds()) {
            return false; // Someone already runs HQ: more access is given by hand (wp user add-cap).
        }
        if (!$user->exists() || !user_can($user, 'manage_options')) {
            return false; // WP-CLI or a user who is not an admin: grant by hand, see the admin notice.
        }
        $user->add_cap(self::MANAGE);
        return true;
    }

    public static function anyoneHolds(): bool
    {
        $ids = get_users(['capability' => self::MANAGE, 'number' => 1, 'fields' => 'ID']);
        return $ids !== [];
    }
}
