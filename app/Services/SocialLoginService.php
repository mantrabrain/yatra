<?php

declare(strict_types=1);

namespace Yatra\Services;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Continue with Google / Facebook …" on Yatra's own login, register and
 * checkout sign-in forms.
 *
 * Yatra does not talk to the social networks itself: OAuth apps, consent
 * screens and account linking are what dedicated social-login plugins do well
 * (and keep up to date). This shows the buttons of the plugin the site already
 * uses, where Yatra's forms are:
 *
 *  - Nextend Social Login is used automatically (its shortcode, returning the
 *    customer to the page they signed in from, e.g. the checkout);
 *  - any other plugin: paste its shortcode in Settings → Customer.
 *
 * Off unless Settings → Customer → "Social login buttons" is on, so no
 * existing site changes. Filter the markup with `yatra_social_login_html`.
 *
 * @since 3.3.3
 */
final class SocialLoginService
{
    public static function enabled(): bool
    {
        return SettingsService::isEnabled('social_login_enabled');
    }

    /** Whether Nextend Social Login is active (used without a shortcode). */
    public static function nextendActive(): bool
    {
        return class_exists('NextendSocialLogin', false) || shortcode_exists('nextend_social_login');
    }

    /**
     * The operator's shortcode, only when it really is one shortcode tag
     * (`[name …]`). Anything else is ignored: this field must not become a
     * way to print arbitrary markup.
     */
    public static function customShortcode(): string
    {
        $code = trim((string) SettingsService::get('social_login_shortcode', ''));
        if ($code === '' || !preg_match('/^\[([A-Za-z0-9_-]+)(\s[^\[\]]*)?\]$/', $code, $m)) {
            return '';
        }

        return shortcode_exists($m[1]) ? $code : '';
    }

    /**
     * The buttons, wrapped with an "or" divider, or '' when off / no provider.
     *
     * @param string $context    'login', 'register' or 'checkout'.
     * @param string $redirectTo Where the customer returns after signing in.
     */
    public static function render(string $context, string $redirectTo = ''): string
    {
        if (!self::enabled() || is_user_logged_in()) {
            return '';
        }

        $redirectTo = $redirectTo !== '' ? $redirectTo : self::currentUrl();
        $redirectTo = wp_validate_redirect($redirectTo, home_url('/'));

        $shortcode = self::customShortcode();
        if ($shortcode === '' && self::nextendActive()) {
            // A shortcode attribute is not HTML: esc_attr() would hand the
            // provider "&amp;" between query args. Percent-encode only what
            // could end the attribute or the shortcode ([ ] " ' < >).
            $attr = str_replace(['[', ']', '"', "'", '<', '>'], ['%5B', '%5D', '%22', '%27', '%3C', '%3E'], esc_url_raw($redirectTo));
            $shortcode = '[nextend_social_login redirect="' . $attr . '"]';
        }

        $buttons = $shortcode !== '' ? trim((string) do_shortcode($shortcode)) : '';

        /**
         * Filter the social login buttons shown on Yatra's forms.
         *
         * @param string $buttons    Buttons markup ('' hides the block).
         * @param string $context    'login', 'register' or 'checkout'.
         * @param string $redirectTo Return URL after signing in.
         */
        $buttons = (string) apply_filters('yatra_social_login_html', $buttons, $context, $redirectTo);
        if ($buttons === '') {
            return '';
        }

        return '<div class="yatra-social-login" data-context="' . esc_attr($context) . '">'
            . '<div class="yatra-social-login-divider" role="separator"><span>'
            . esc_html__('or continue with', 'yatra')
            . '</span></div>'
            . '<div class="yatra-social-login-buttons">' . $buttons . '</div>'
            . '</div>';
    }

    private static function currentUrl(): string
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash((string) $_SERVER['REQUEST_URI']) : '/';
        $host = isset($_SERVER['HTTP_HOST']) ? wp_unslash((string) $_SERVER['HTTP_HOST']) : '';
        if ($host === '') {
            return home_url('/');
        }

        // wp_validate_redirect() in render() rejects a foreign host.
        return esc_url_raw((is_ssl() ? 'https://' : 'http://') . $host . $uri);
    }
}
