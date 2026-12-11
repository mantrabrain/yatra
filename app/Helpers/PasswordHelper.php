<?php

declare(strict_types=1);

namespace Yatra\Helpers;

/**
 * Keep Yatra's passwords in the form WordPress itself uses.
 *
 * WordPress reads passwords from $_POST, which it slashes (magic quotes), and
 * hashes/checks them as they arrive: wp-login.php, the profile screen and the
 * password reset all use the slashed text. So "Mike's" is stored as the hash
 * of "Mike\'s". A REST request is not slashed, so a password Yatra saved from
 * one only worked where it was checked unslashed, and never on wp-login.php
 * (or a security plugin's login form) when it held ' " or \.
 *
 * @since 3.3.2
 */
final class PasswordHelper
{
    /**
     * The text to hash or check for a password the customer typed, given as
     * typed (unslashed, e.g. from a REST request).
     */
    public static function forWordPress(string $plain): string
    {
        return wp_slash($plain);
    }

    /**
     * User meta saying the stored hash is known to be in WordPress's form, so
     * healLegacyHash() leaves it alone. Set whenever Yatra or WordPress sets
     * the password from 3.3.2 on.
     */
    public const FORMAT_META = 'yatra_password_format';

    /** Record that this account's password hash is in WordPress's form. */
    public static function markWordPressForm(int $userId): void
    {
        if ($userId > 0) {
            update_user_meta($userId, self::FORMAT_META, 'wp');
        }
    }

    /**
     * Accounts saved by Yatra before 3.3.2 hashed the unslashed text. When
     * that is what matches, store the password the WordPress way so every
     * login screen accepts it.
     *
     * Only for accounts Yatra could have saved that way (Yatra customers, no
     * staff capabilities) whose password hasn't been set since, only for a
     * password that slashing changes, and only once the customer has proven
     * it. Without those limits, typing "Tom\'s" on an account whose real
     * password is "Tom's" would match the unslashed check and replace it.
     *
     * @return bool True when the stored hash was rewritten.
     */
    public static function healLegacyHash(\WP_User $user, string $plain): bool
    {
        $slashed = self::forWordPress($plain);
        if ($slashed === $plain || $plain === '' || (string) $user->user_pass === '') {
            return false;
        }
        if (!self::mayHoldLegacyHash($user)) {
            return false;
        }
        // Typed text that is itself the slashed form of another password
        // ("Tom\\'s" = slashed "Tom's") would also match WordPress's own hash
        // of that password: ambiguous, so never rewrite on it.
        if (self::forWordPress(wp_unslash($plain)) === $plain) {
            return false;
        }
        if (wp_check_password($slashed, $user->user_pass, $user->ID)) {
            self::markWordPressForm((int) $user->ID);
            return false;
        }
        if (!wp_check_password($plain, $user->user_pass, $user->ID)) {
            return false;
        }
        wp_set_password($slashed, $user->ID);
        clean_user_cache($user->ID);
        self::markWordPressForm((int) $user->ID);

        return true;
    }

    /** Could Yatra have stored this account's password unslashed (before 3.3.2)? */
    private static function mayHoldLegacyHash(\WP_User $user): bool
    {
        if (get_user_meta($user->ID, self::FORMAT_META, true) === 'wp') {
            return false;
        }
        if (!in_array('yatra_customer', (array) $user->roles, true)) {
            return false;
        }

        return !user_can($user, 'edit_posts');
    }

    /**
     * WordPress set a password (reset, profile screen, wp_set_password()):
     * it is in WordPress's form from now on.
     *
     * @param mixed $a Hook argument: WP_User (after_password_reset), the
     *                 password (wp_set_password) or the user id (profile_update).
     * @param mixed $b The user id (wp_set_password) or the old user data (profile_update).
     */
    public static function onWordPressPasswordSet($a = null, $b = null): void
    {
        $filter = current_filter();
        if ($filter === 'after_password_reset' && $a instanceof \WP_User) {
            self::markWordPressForm((int) $a->ID);
        } elseif ($filter === 'wp_set_password') {
            self::markWordPressForm((int) $b);
        } elseif ($filter === 'profile_update' && is_object($b) && isset($b->user_pass)) {
            $now = get_userdata((int) $a);
            if ($now && (string) $now->user_pass !== (string) $b->user_pass) {
                self::markWordPressForm((int) $a);
            }
        }
    }

    /** Find the account a login name or email refers to. */
    public static function findUser(string $login): ?\WP_User
    {
        if ($login === '') {
            return null;
        }
        $user = get_user_by('login', $login);
        if (!$user && is_email($login)) {
            $user = get_user_by('email', $login);
        }

        return $user instanceof \WP_User ? $user : null;
    }
}
