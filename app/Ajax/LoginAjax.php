<?php

declare(strict_types=1);

namespace Yatra\Ajax;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * Login AJAX Handler
 * 
 * Handles AJAX login requests
 */
class LoginAjax
{
    /**
     * Constructor - Initialize AJAX hooks
     */
    public function __construct()
    {
        // Register AJAX action for logged-in users
        add_action('wp_ajax_yatra_ajax_login', [$this, 'handleAjaxLogin']);
        
        // Register AJAX action for non-logged-in users
        add_action('wp_ajax_nopriv_yatra_ajax_login', [$this, 'handleAjaxLogin']);

        // Password reset request (delegates to WordPress core's reset flow).
        add_action('wp_ajax_yatra_ajax_lost_password', [$this, 'handleAjaxLostPassword']);
        add_action('wp_ajax_nopriv_yatra_ajax_lost_password', [$this, 'handleAjaxLostPassword']);
    }

    /**
     * Handle AJAX password-reset request.
     *
     * This is a thin, on-site entry point that delegates to WordPress core's
     * retrieve_password(): core generates the reset key and sends its standard
     * reset email. We deliberately do NOT reimplement reset-token crypto. A
     * generic success message is always returned to avoid account enumeration.
     */
    public function handleAjaxLostPassword(): void
    {
        // Rate limiting (shared with login attempts).
        $this->checkRateLimit();

        // Verify nonce (same nonces the login form issues).
        $nonce = $_POST['yatra_login_nonce'] ?? $_POST['nonce'] ?? '';
        if (!wp_verify_nonce($nonce, 'yatra_login_action') && !wp_verify_nonce($nonce, 'yatra_login_nonce')) {
            wp_send_json_error([
                'success' => false,
                'code' => 'security_check_failed',
                'message' => __('Security check failed. Please refresh the page and try again.', 'yatra'),
            ]);
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_send_json_error([
                'success' => false,
                'code' => 'invalid_method',
                'message' => __('Invalid request method.', 'yatra'),
            ]);
        }

        $user_login = sanitize_text_field(wp_unslash($_POST['user_login'] ?? $_POST['log'] ?? ''));

        if ($user_login === '') {
            wp_send_json_error([
                'success' => false,
                'code' => 'empty_user_login',
                'message' => __('Please enter your email address or username.', 'yatra'),
            ]);
        }

        // Populate $_POST['user_login'] for cross-version compatibility:
        // retrieve_password() reads it directly on WordPress older than 5.7,
        // and the explicit argument is used on 5.7+ (extra args are ignored on
        // older cores, so this is safe either way).
        $_POST['user_login'] = $user_login;
        retrieve_password($user_login);

        // Always report success regardless of whether the account exists —
        // prevents user/email enumeration (mirrors WordPress core behavior).
        wp_send_json_success([
            'success' => true,
            'message' => __('If an account exists for that email, a password reset link has been sent. Please check your inbox.', 'yatra'),
        ]);
    }

    /**
     * Handle AJAX login request
     */
    public function handleAjaxLogin(): void
    {
        // Rate limiting check
        $this->checkRateLimit();
        
        // Verify nonce with multiple checks
        $nonce = $_POST['yatra_login_nonce'] ?? $_POST['nonce'] ?? '';
        if (!wp_verify_nonce($nonce, 'yatra_login_action') && !wp_verify_nonce($nonce, 'yatra_login_nonce')) {
            $this->logSecurityEvent('nonce_verification_failed', [
                'nonce' => substr($nonce, 0, 8) . '...',
                'ip' => $this->getClientIp()
            ]);
            
            wp_send_json_error([
                'success' => false,
                'code' => 'security_check_failed',
                'message' => __('Security check failed. Please refresh the page and try again.', 'yatra')
            ]);
        }

        // Validate request method
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_send_json_error([
                'success' => false,
                'code' => 'invalid_method',
                'message' => __('Invalid request method.', 'yatra')
            ]);
        }

        // Get and sanitize form data. The password is kept as typed here (unslashed)
        // and put in WordPress's own form when it is checked: see PasswordHelper.
        $username = sanitize_user(wp_unslash((string) ($_POST['log'] ?? $_POST['username'] ?? '')));
        $password = wp_unslash((string) ($_POST['pwd'] ?? $_POST['password'] ?? ''));
        $remember = isset($_POST['rememberme']) && $_POST['rememberme'] === 'forever';
        $redirect_to = $this->validateRedirectUrl($_POST['redirect_to'] ?? '');

        // Enhanced input validation
        $validation_result = $this->validateLoginInput($username, $password);
        if (!$validation_result['valid']) {
            wp_send_json_error([
                'success' => false,
                'code' => $validation_result['code'],
                'message' => $validation_result['message']
            ]);
        }

        // Log login attempt (security)
        $this->logLoginAttempt($username);

        // Attempt authentication with security checks
        $user = $this->authenticateUser($username, $password);

        if (is_wp_error($user)) {
            $this->handleAuthenticationError($user);
            return; // Exit early
        }

        // Additional security checks
        if (!$this->isUserAllowedToLogin($user)) {
            wp_send_json_error([
                'success' => false,
                'code' => 'user_not_allowed',
                'message' => __('Your account is not allowed to login. Please contact support.', 'yatra')
            ]);
        }

        // Successful login - set up secure session
        $this->setupUserSession($user, $remember);

        // Prepare secure success response
        $response_data = $this->prepareSuccessResponse($user, $redirect_to);

        // Send success response
        wp_send_json_success($response_data);
    }

    /**
     * Check rate limiting for login attempts
     */
    private function checkRateLimit(): void
    {
        $ip = $this->getClientIp();
        $enabled = (bool) apply_filters('yatra_login_rate_limit_enabled', true, $ip);
        if (!$enabled) {
            return;
        }

        // Defaults: 10 attempts per 1 minute (can be overridden via filters).
        $maxAttempts = (int) apply_filters('yatra_login_rate_limit_max_attempts', 10, $ip);
        $windowSeconds = (int) apply_filters('yatra_login_rate_limit_window_seconds', MINUTE_IN_SECONDS, $ip);
        $transient_key = (string) apply_filters('yatra_login_rate_limit_transient_key', 'yatra_login_limit_' . md5($ip), $ip);

        $attempts = (int) (get_transient($transient_key) ?: 0);
        
        // Allow N attempts per window
        if ($maxAttempts > 0 && $attempts >= $maxAttempts) {
            $this->logSecurityEvent('rate_limit_exceeded', ['ip' => $ip]);
            $minutes = (int) max(1, ceil(max(1, $windowSeconds) / 60));
            wp_send_json_error([
                'success' => false,
                'code' => 'rate_limit_exceeded',
                'message' => sprintf(
                    /* translators: %d = minutes to wait */
                    __('Too many login attempts. Please try again in %d minute(s).', 'yatra'),
                    $minutes
                ),
            ]);
        }
        
        // Increment counter
        $ttl = $windowSeconds > 0 ? $windowSeconds : MINUTE_IN_SECONDS;
        set_transient($transient_key, $attempts + 1, $ttl);
    }

    /**
     * Validate login input
     */
    private function validateLoginInput(string $username, string $password): array
    {
        if (empty($username)) {
            return [
                'valid' => false,
                'code' => 'empty_username',
                'message' => __('Please enter your username or email.', 'yatra')
            ];
        }

        if (empty($password)) {
            return [
                'valid' => false,
                'code' => 'empty_password',
                'message' => __('Please enter your password.', 'yatra')
            ];
        }

        if (strlen($username) > 60) {
            return [
                'valid' => false,
                'code' => 'invalid_username_length',
                'message' => __('Username is too long.', 'yatra')
            ];
        }

        if (strlen($password) > 72) {
            return [
                'valid' => false,
                'code' => 'invalid_password_length',
                'message' => __('Password is too long.', 'yatra')
            ];
        }

        return ['valid' => true];
    }

    /**
     * Authenticate user with enhanced security
     */
    private function authenticateUser(string $username, string $password)
    {
        // Accounts Yatra saved before 3.3.2 may hold the unslashed hash: fix it
        // first, so one correct password works here and on wp-login.php.
        $account = \Yatra\Helpers\PasswordHelper::findUser($username);
        if ($account) {
            \Yatra\Helpers\PasswordHelper::healLegacyHash($account, $password);
        }

        // Use WordPress authentication with additional security. WordPress checks
        // passwords in their slashed form (as wp-login.php does).
        $user = wp_authenticate($username, \Yatra\Helpers\PasswordHelper::forWordPress($password));
        
        if (is_wp_error($user)) {
            return $user;
        }

        // Check if user is verified (if email verification is required)
        if ($this->isEmailVerificationRequired() && !get_user_meta($user->ID, 'yatra_email_verified', true)) {
            return new WP_Error('email_not_verified', 
                __('Your email address has not been verified. Please check your email.', 'yatra')
            );
        }

        return $user;
    }

    /**
     * Handle authentication errors
     */
    private function handleAuthenticationError(WP_Error $error): void
    {
        $error_code = $error->get_error_code();
        $error_message = $error->get_error_message();
        
        // Log security events
        $this->logSecurityEvent('authentication_failed', [
            'error_code' => $error_code,
            'error_message' => $error_message
        ]);

        // Provide user-friendly error messages
        if (in_array($error_code, ['invalid_username', 'incorrect_password'], true)) {
            $error_message = __('Invalid username or password. Please try again.', 'yatra');
        } elseif ($error_code === 'email_not_verified') {
            // Keep the specific message from the error
        } else {
            $error_message = __('Login failed. Please try again.', 'yatra');
        }
        
        wp_send_json_error([
            'success' => false,
            'code' => $error_code,
            'message' => $error_message
        ]);
    }

    /**
     * Setup secure user session
     */
    private function setupUserSession(\WP_User $user, bool $remember): void
    {
        wp_set_current_user($user->ID);
        wp_set_auth_cookie($user->ID, $remember);
        
        // Update user metadata
        update_user_meta($user->ID, 'yatra_last_login', current_time('mysql'));
        update_user_meta($user->ID, 'yatra_last_login_ip', $this->getClientIp());
        
        // Clear failed login attempts
        $transient_key = 'yatra_login_limit_' . md5($this->getClientIp());
        delete_transient($transient_key);
    }

    /**
     * Prepare secure success response
     */
    private function prepareSuccessResponse(\WP_User $user, string $redirect_to): array
    {
        // Apply filter for custom redirect logic
        $redirect_url = apply_filters('yatra_login_redirect_url', $redirect_to, $user);
        
        return [
            'success' => true,
            'message' => __('Login successful! Redirecting...', 'yatra'),
            'user_id' => $user->ID,
            'user_login' => $user->user_login,
            'display_name' => $user->display_name,
            'redirect_url' => esc_url($redirect_url),
            'timestamp' => time()
        ];
    }

    /**
     * Validate redirect URL for security
     */
    private function validateRedirectUrl(string $redirect_url): string
    {
        if (empty($redirect_url)) {
            return home_url('/' . \Yatra\Services\SettingsService::getAccountBase());
        }

        $redirect_url = sanitize_url($redirect_url);
        
        // Validate URL is safe
        if (!wp_http_validate_url($redirect_url)) {
            return home_url('/' . \Yatra\Services\SettingsService::getAccountBase());
        }

        // Only allow redirects to same host
        $redirect_host = parse_url($redirect_url, PHP_URL_HOST);
        $site_host = parse_url(home_url(), PHP_URL_HOST);
        
        if ($redirect_host !== $site_host) {
            return home_url('/' . \Yatra\Services\SettingsService::getAccountBase());
        }

        return $redirect_url;
    }

    /**
     * Check if user is allowed to login
     */
    private function isUserAllowedToLogin(\WP_User $user): bool
    {
        // Check if user is active
        if (in_array('inactive', (array) $user->roles, true)) {
            return false;
        }

        // Apply additional checks via filter
        return apply_filters('yatra_user_allowed_to_login', true, $user);
    }

    /**
     * Check if email verification is required
     */
    private function isEmailVerificationRequired(): bool
    {
        return apply_filters('yatra_require_email_verification', false);
    }

    /**
     * Get client IP address
     */
    private function getClientIp(): string
    {
        $ip_keys = ['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'REMOTE_ADDR'];
        
        foreach ($ip_keys as $key) {
            if (!empty($_SERVER[$key])) {
                $ips = explode(',', $_SERVER[$key]);
                $ip = trim($ips[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return $ip;
                }
            }
        }
        
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /**
     * Log security events
     */
    private function logSecurityEvent(string $event, array $data = []): void
    {
        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return;
        }

        $log_data = array_merge([
            'event' => $event,
            'timestamp' => current_time('mysql'),
            'ip' => $this->getClientIp(),
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? ''
        ], $data);

    }

    /**
     * Log login attempts
     */
    private function logLoginAttempt(string $username): void
    {
        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return;
        }

    }
}
