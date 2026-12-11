<?php

declare(strict_types=1);

namespace Yatra\Hooks;

/**
 * REST API Hooks
 *
 * Handles REST API route registration and related functionality
 */
class RestApiHooks
{
    /**
     * Initialize REST API hooks
     */
    public static function init(): void
    {
        // Authentication (login, register, email verification)
        add_action('rest_api_init', [\Yatra\Controllers\AuthController::class, 'registerRoutes']);

        // The "Yatra Customer" role that checkout and registration give new
        // accounts. Its registration was lost in 3.0, so those accounts had no
        // role at all. Registering it gives every such account its role back
        // (WordPress keeps the role name on the user), and add_role() only runs
        // when the role is missing.
        add_action('init', [\Yatra\Controllers\AuthController::class, 'registerCustomerRole'], 5);
        // Passwords set by WordPress from now on are in its own form: see PasswordHelper.
        add_action('after_password_reset', [\Yatra\Helpers\PasswordHelper::class, 'onWordPressPasswordSet'], 10, 2);
        add_action('wp_set_password', [\Yatra\Helpers\PasswordHelper::class, 'onWordPressPasswordSet'], 10, 2);
        add_action('profile_update', [\Yatra\Helpers\PasswordHelper::class, 'onWordPressPasswordSet'], 10, 2);

        // Cache management
        if (class_exists('\Yatra\Controllers\CacheController')) {
            add_action('rest_api_init', [\Yatra\Controllers\CacheController::class, 'registerRoutes']);
        }

        // Test endpoint to verify REST API is working
        add_action('rest_api_init', [self::class, 'registerTestEndpoint']);
    }

    /**
     * Only administrators can probe REST availability (avoids public version/timestamp disclosure).
     */
    public static function canAccessTestEndpoint(): bool
    {
        return current_user_can('manage_options');
    }

    /**
     * Register test endpoint for REST API verification
     */
    public static function registerTestEndpoint(): void
    {
        register_rest_route('yatra/v1', '/test', [
            'methods' => 'GET',
            'callback' => [self::class, 'handleTestEndpoint'],
            'permission_callback' => [self::class, 'canAccessTestEndpoint'],
        ]);
    }

    /**
     * Handle test endpoint request
     */
    public static function handleTestEndpoint(): array
    {
        return [
            'status' => 'success',
            'message' => 'Yatra REST API is working',
            'timestamp' => current_time('timestamp'),
            'version' => YATRA_VERSION ?? 'dev'
        ];
    }
}
