<?php

declare(strict_types=1);

namespace Yatra\Security;

/**
 * Refuses REST requests whose address was bent away from what it says.
 *
 * WordPress lets a `rest_route` query value override the route in the path
 * (`/wp-json/yatra/v1/x?rest_route=/wp/v2/users`) and a `_method` query value
 * turn a GET into a POST or DELETE. Neither is ever needed by a Yatra client,
 * but both let one crafted link do real work with the logged-in user's cookie
 * and nonce: the Patchstack report of December 2026 made Yatra's admin app
 * fetch such an address and so create an administrator.
 *
 * Two rules, for the main REST request only (internal rest_do_request() calls
 * and WP-CLI are never touched):
 *  1. An address that names a Yatra route (in its path or in any rest_route
 *     value) must be served by a Yatra route.
 *  2. A Yatra route reached with a real GET/HEAD may not be run as another
 *     method through `_method` or a method-override header.
 *
 * This blocks unconditionally (not through Guard's monitor mode): no honest
 * request has either shape.
 *
 * @since 3.3.7
 */
final class RestRouteGuard
{
    /** The main request is checked once; later dispatches are internal. */
    private static bool $checked = false;

    public static function init(): void
    {
        add_filter('rest_pre_dispatch', [self::class, 'check'], 1, 3);
    }

    /**
     * @param mixed $result
     * @param mixed $server
     * @param mixed $request
     * @return mixed
     */
    public static function check($result, $server, $request)
    {
        if (self::$checked || !defined('REST_REQUEST') || !REST_REQUEST || !($request instanceof \WP_REST_Request)) {
            return $result;
        }
        self::$checked = true;

        $route = (string) $request->get_route();
        $isYatra = self::isYatraRoute($route);

        if (!$isYatra && self::addressNamesYatraRoute()) {
            return self::reject('route_override', $route, (string) $request->get_method());
        }

        if ($isYatra && isset($_SERVER['REQUEST_METHOD'])) {
            $real = strtoupper((string) $_SERVER['REQUEST_METHOD']);
            $asked = strtoupper((string) $request->get_method());
            if (in_array($real, ['GET', 'HEAD'], true) && !in_array($asked, ['GET', 'HEAD'], true)) {
                return self::reject('method_override', $route, $asked);
            }
        }

        return $result;
    }

    private static function isYatraRoute(string $route): bool
    {
        return $route === '/yatra' || strpos($route, '/yatra/') === 0;
    }

    /**
     * Does the request address name a Yatra route, in its path
     * (/wp-json/yatra/…) or in any of its rest_route values? PHP keeps only
     * the last of repeated keys, so the raw query string is read.
     */
    private static function addressNamesYatraRoute(): bool
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        $path = rawurldecode((string) wp_parse_url($uri, PHP_URL_PATH));
        $prefix = '/' . trim((string) rest_get_url_prefix(), '/') . '/';
        $at = strpos($path, $prefix);
        if ($at !== false && self::isYatraRoute('/' . ltrim(substr($path, $at + strlen($prefix)), '/'))) {
            return true;
        }

        $query = isset($_SERVER['QUERY_STRING']) ? (string) $_SERVER['QUERY_STRING'] : '';
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            $parts = explode('=', $pair, 2);
            if (urldecode($parts[0]) !== 'rest_route') {
                continue;
            }
            $value = '/' . ltrim(urldecode($parts[1] ?? ''), '/');
            if (self::isYatraRoute($value)) {
                return true;
            }
        }

        return false;
    }

    private static function reject(string $why, string $route, string $method): \WP_Error
    {
        Guard::flag('rest_address_override', [
            'why'    => $why,
            'route'  => $route,
            'method' => $method,
            'user'   => get_current_user_id(),
        ]);

        return new \WP_Error(
            'yatra_rest_address_override',
            __('This request was refused because its address was changed.', 'yatra'),
            ['status' => 400]
        );
    }
}
