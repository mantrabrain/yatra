<?php

declare(strict_types=1);

namespace Yatra\Hooks;

/**
 * One-time admin notice (3.3.1): trips that now send customers to a booking
 * link on another website.
 *
 * Yatra 3.3 started using the custom booking link that the 2.x → 3.x migration
 * kept from Yatra 2.x "External" trips. On a site migrated before 3.3 such a
 * trip may since have been sold as a normal Yatra trip, and after updating its
 * Book Now button suddenly leaves the site. This notice names those trips so
 * the operator can check them. Dismissible; nothing changes on its own.
 */
class ExternalBookingLinkNoticeHooks
{
    private const OPT_DISMISSED = 'yatra_external_link_notice_dismissed';
    private const CACHE = 'yatra_external_link_notice_trips';

    public static function init(): void
    {
        if (!is_admin()) {
            return;
        }
        add_action('admin_init', [self::class, 'maybeDismiss']);
        add_action('admin_notices', [self::class, 'renderNotice'], 21);
    }

    public static function maybeDismiss(): void
    {
        if (empty($_GET['yatra_dismiss_external_links']) || !current_user_can('manage_options')) {
            return;
        }
        check_admin_referer('yatra_dismiss_external_links');
        update_option(self::OPT_DISMISSED, 1, false);
        delete_transient(self::CACHE);
        wp_safe_redirect(remove_query_arg(['yatra_dismiss_external_links', '_wpnonce']));
        exit;
    }

    /** @return list<array{id:int,title:string}> */
    public static function tripsWithLink(): array
    {
        $cached = get_transient(self::CACHE);
        if (is_array($cached)) {
            return $cached;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'yatra_trips';
        $out = [];
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results("SELECT id, title, custom_fields FROM `{$table}` WHERE status = 'publish' AND custom_fields LIKE '%external\\_booking\\_url%' LIMIT 200");
        foreach ((array) $rows as $row) {
            $fields = json_decode((string) $row->custom_fields, true);
            if (!is_array($fields)) {
                $fields = maybe_unserialize((string) $row->custom_fields);
            }
            $url = is_array($fields) ? trim((string) ($fields['external_booking_url'] ?? '')) : '';
            if ($url !== '' && preg_match('#^https?://#i', $url)) {
                $out[] = ['id' => (int) $row->id, 'title' => (string) $row->title];
            }
        }
        set_transient(self::CACHE, $out, 12 * HOUR_IN_SECONDS);

        return $out;
    }

    public static function renderNotice(): void
    {
        if (!current_user_can('manage_options') || get_option(self::OPT_DISMISSED)) {
            return;
        }
        // Only sites that ran the 2.x migration can have such links from before 3.3.
        if (!get_option('yatra_migration_progress') && !get_option('yatra_migration_started_at')) {
            return;
        }
        $trips = self::tripsWithLink();
        if ($trips === []) {
            return;
        }
        $links = [];
        foreach (array_slice($trips, 0, 10) as $trip) {
            $links[] = sprintf('<a href="%s">%s</a>', esc_url(admin_url('admin.php?page=yatra&subpage=trips&action=edit&id=' . $trip['id'])), esc_html($trip['title'] !== '' ? $trip['title'] : '#' . $trip['id']));
        }
        $more = count($trips) > 10 ? ' ' . sprintf(/* translators: %d: number of further trips */ esc_html__('and %d more', 'yatra'), count($trips) - 10) : '';
        $dismiss = wp_nonce_url(add_query_arg('yatra_dismiss_external_links', 1), 'yatra_dismiss_external_links');

        echo '<div class="notice notice-info"><p><strong>' . esc_html__('Yatra: trips that book on another website', 'yatra') . '</strong> — ';
        echo esc_html(_n(
            'This trip has a custom booking link, kept from Yatra 2.x, so its Book Now button sends customers to that website instead of your checkout:',
            'These trips have a custom booking link, kept from Yatra 2.x, so their Book Now button sends customers to that website instead of your checkout:',
            count($trips),
            'yatra'
        ));
        echo ' ' . implode(', ', $links) . $more . '. ';
        echo esc_html__('If you sell them through Yatra, clear "Custom booking link" in the trip editor.', 'yatra');
        echo ' <a href="' . esc_url($dismiss) . '">' . esc_html__('Dismiss', 'yatra') . '</a></p></div>';
    }
}
