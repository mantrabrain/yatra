<?php
/**
 * Single Taxonomy Page Template (Destination, Activity, Category)
 * Shows trips filtered by the selected taxonomy with full filtering capabilities
 * 
 * @package Yatra
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Get taxonomy data from global
$taxonomy_data = $GLOBALS['yatra_taxonomy_data'] ?? null;

if (!$taxonomy_data) {
    wp_die(__('No taxonomy data found', 'yatra'));
}

$type = $taxonomy_data->type;
$entity = $taxonomy_data; // Use the taxonomy object itself as entity

// Helper function to safely get array from $_GET
function yatra_get_filter_array($key, $sanitize_callback = 'sanitize_text_field') {
    if (!isset($_GET[$key])) {
        return [];
    }
    
    $value = $_GET[$key];
    
    // If it's already an array, sanitize each element
    if (is_array($value)) {
        return array_map($sanitize_callback, $value);
    }
    
    // If it's a string, convert to array and sanitize
    if (is_string($value) && !empty($value)) {
        // Handle comma-separated values
        $array = explode(',', $value);
        return array_map($sanitize_callback, array_filter($array));
    }
    
    return [];
}

// Get active filters from URL parameters (same as main trip listing)
$active_filters = [
    'destination'        => sanitize_text_field($_GET['destination'] ?? ''),
    'activity'           => sanitize_text_field($_GET['activity'] ?? ''),
    'price_min'          => !empty($_GET['price_min']) ? intval($_GET['price_min']) : '',
    'price_max'          => !empty($_GET['price_max']) ? intval($_GET['price_max']) : '',
    'trip_type'          => sanitize_text_field($_GET['trip_type'] ?? ''),
    'sort'               => sanitize_text_field($_GET['sort'] ?? ''),
    'difficulty'         => yatra_get_filter_array('difficulty', 'intval'),
    'rating'             => yatra_get_filter_array('rating', 'intval'),
    'categories'         => yatra_get_filter_array('categories', 'intval'),
    'destinations'       => yatra_get_filter_array('destinations', 'intval'),
    'activities'         => yatra_get_filter_array('activities', 'intval'),
    'accommodation'      => yatra_get_filter_array('accommodation', 'sanitize_text_field'),
    'included_services'  => yatra_get_filter_array('included_services', 'sanitize_text_field'),
    'special_offers'     => yatra_get_filter_array('special_offers', 'sanitize_text_field'),
    'booking_options'    => yatra_get_filter_array('booking_options', 'sanitize_text_field'),
    'age_suitability'    => yatra_get_filter_array('age_suitability', 'sanitize_text_field'),
];

// Get type labels
$type_labels = [
    'destination' => [
        'singular' => __('Destination', 'yatra'),
        'plural' => __('Destinations', 'yatra'),
        /* translators: %s: destination name (e.g. "Nepal"). */
        'trips_title' => __('Trips in %s', 'yatra'),
    ],
    'activity' => [
        'singular' => __('Activity', 'yatra'),
        'plural' => __('Activities', 'yatra'),
        /* translators: %s: term name (activity or category, e.g. "Hiking" or "Adventure"). */
        'trips_title' => __('%s Trips', 'yatra'),
    ],
    'category' => [
        'singular' => __('Category', 'yatra'),
        'plural' => __('Categories', 'yatra'),
        /* translators: %s: term name (activity or category, e.g. "Hiking" or "Adventure"). */
        'trips_title' => __('%s Trips', 'yatra'),
    ],
];

$labels = $type_labels[$type] ?? $type_labels['category'];

// Pagination: repository + handler totals; page size from WordPress Reading (posts per page)
$trips        = is_array($taxonomy_data->trips ?? null) ? $taxonomy_data->trips : [];
$per_page     = isset($taxonomy_data->trips_per_page) ? (int) $taxonomy_data->trips_per_page : yatra_get_posts_per_page();
$total_trips  = isset($taxonomy_data->trips_total) ? (int) $taxonomy_data->trips_total : count($trips);
$total_pages  = isset($taxonomy_data->trips_pages) ? max(1, (int) $taxonomy_data->trips_pages) : ($total_trips > 0 ? (int) ceil($total_trips / max(1, $per_page)) : 1);
$current_page = isset($taxonomy_data->trips_current_page) ? (int) $taxonomy_data->trips_current_page : yatra_get_archive_listing_paged();
$current_page = min(max(1, $current_page), $total_pages);
$paged_trips  = $trips;

// Get entity image (no external hardcoded external URL)
$entity_image = '';

// Prefer explicit featured_image or image when present
if (!empty($taxonomy_data->featured_image)) {
    $entity_image = wp_get_attachment_url($taxonomy_data->featured_image);
} elseif (!empty($taxonomy_data->image)) {
    $entity_image = $taxonomy_data->image;
}

// If still empty, try resolving from icon configuration (same logic as listing-destination.php)
if (empty($entity_image) && !empty($taxonomy_data->icon)) {
    $icon = maybe_unserialize($taxonomy_data->icon);

    if (is_array($icon)) {
        $type  = $icon['type']  ?? '';
        $value = $icon['value'] ?? '';

        if ($type === 'image' && !empty($value)) {
            if (is_numeric($value)) {
                $maybe_url = wp_get_attachment_image_url((int) $value, 'large');
                if (!empty($maybe_url)) {
                    $entity_image = $maybe_url;
                }
            } elseif (is_string($value) && filter_var($value, FILTER_VALIDATE_URL)) {
                $entity_image = $value;
            }
        } elseif (!empty($icon['url']) && filter_var($icon['url'], FILTER_VALIDATE_URL)) {
            // Legacy format: ['url' => 'https://...']
            $entity_image = $icon['url'];
        } elseif (!empty($icon['id'])) {
            // Legacy format: ['id' => attachment_id]
            $maybe_url = wp_get_attachment_image_url((int) $icon['id'], 'large');
            if (!empty($maybe_url)) {
                $entity_image = $maybe_url;
            }
        }
    } elseif (is_numeric($icon)) {
        $maybe_url = wp_get_attachment_image_url((int) $icon, 'large');
        if (!empty($maybe_url)) {
            $entity_image = $maybe_url;
        }
    } elseif (is_string($icon) && filter_var($icon, FILTER_VALIDATE_URL)) {
        $entity_image = $icon;
    }
}

// Final internal placeholder fallback (no external Unsplash)
if (empty($entity_image)) {
    $placeholder_src = plugins_url('assets/images/placeholder.png', dirname(__FILE__));
    $entity_image = $placeholder_src;
}

yatra_get_header();

// Trip-listing card layout (Settings → Design); follows the site-wide setting.
$yatra_listing_layout_class = \Yatra\Providers\FrontendAssetsProvider::listingLayoutClasses(
    \Yatra\Providers\FrontendAssetsProvider::resolveListingLayout()
);
?>

<div class="yatra-listing-page yatra-taxonomy-page yatra-<?php echo esc_attr($type); ?>-page<?php echo $yatra_listing_layout_class ? ' ' . esc_attr($yatra_listing_layout_class) : ''; ?>">
    
    <!-- Hero Section -->
    <div class="yatra-taxonomy-hero"<?php echo $entity_image ? ' style="background-image: url(' . esc_url($entity_image) . ');"' : ''; ?>>
        <div class="yatra-taxonomy-hero-overlay"></div>
        <div class="yatra-taxonomy-hero-content">
            <h1 class="yatra-taxonomy-title"><?php echo esc_html($taxonomy_data->name); ?></h1>
            <?php if (!empty($taxonomy_data->description)): ?>
            <p class="yatra-taxonomy-description"><?php echo wp_kses_post($taxonomy_data->description); ?></p>
            <?php endif; ?>
            <div class="yatra-taxonomy-stats">
                <span class="yatra-taxonomy-trip-count">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 011.447-.894L9 7m0 13l6-3m-6 3V7m6 10l4.553 2.276A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 0L9 7"/>
                    </svg>
                    <?php
                    /* translators: %d: total number of trips in this taxonomy term. */
                    echo sprintf(_n('%d Trip', '%d Trips', $total_trips, 'yatra'), (int) $total_trips);
                    ?>
                </span>
            </div>
        </div>
    </div>

    <div class="yatra-listing-wrapper">
        <div class="yatra-listing-container">
            
            <!-- Full Width Content (no sidebar) -->
            <div class="yatra-listing-content-full">
                    <!-- Results Header -->
                    <div class="yatra-results-header">
                        <div class="yatra-results-info">
                            <h2><?php echo sprintf(esc_html($labels['trips_title']), esc_html($taxonomy_data->name)); ?></h2>
                            <p class="yatra-results-count">
                                <?php 
                                $start_item = ($current_page - 1) * $per_page + 1;
                                $end_item = min($current_page * $per_page, $total_trips);
                                
                                if ($total_trips > 0) {
                                    echo sprintf(
                                        /* translators: 1: first item index on the page, 2: last item index on the page, 3: total trips, 4: current page number, 5: total page count. */
                                        __('Showing <strong>%1$d-%2$d</strong> of %3$d trips (Page %4$d of %5$d)', 'yatra'),
                                        $start_item,
                                        $end_item,
                                        $total_trips,
                                        $current_page,
                                        $total_pages
                                    );
                                } else {
                                    echo esc_html__('No trips found', 'yatra');
                                }
                                ?>
                            </p>
                        </div>
                        <div class="yatra-results-controls">
                            <div class="yatra-sort-control">
                                <label><?php echo esc_html__('Sort by:', 'yatra'); ?></label>
                                <?php
                                $current_trip_sort = isset($_GET['sort']) ? sanitize_text_field(wp_unslash((string) $_GET['sort'])) : '';
                                $sort_definitions = [
                                    '' => __('Recommended', 'yatra'),
                                    'most_popular' => __('Most Popular', 'yatra'),
                                    'price_low' => __('Price: Low to High', 'yatra'),
                                    'price_high' => __('Price: High to Low', 'yatra'),
                                    'rating_high' => __('Rating: Highest', 'yatra'),
                                    'duration_short' => __('Duration: Shortest', 'yatra'),
                                    'duration_long' => __('Duration: Longest', 'yatra'),
                                ];
                                ?>
                                <select id="yatra-sort-filter" class="yatra-sort-filter-select" aria-label="<?php esc_attr_e('Sort trips', 'yatra'); ?>">
                                    <?php foreach ($sort_definitions as $sort_key => $sort_label) : ?>
                                        <option value="<?php echo esc_attr(esc_url(yatra_build_current_request_sort_url($sort_key))); ?>"<?php selected($sort_key, $current_trip_sort, true); ?>><?php echo esc_html($sort_label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="yatra-view-toggle">
                                <button class="yatra-view-btn active" data-view="grid" title="<?php echo esc_attr__('Grid View', 'yatra'); ?>">
                                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"/>
                                    </svg>
                                </button>
                                <button class="yatra-view-btn" data-view="list" title="<?php echo esc_attr__('List View', 'yatra'); ?>">
                                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/>
                                    </svg>
                                </button>
                            </div>
                        </div>
                    </div>

            <!-- Trip Grid -->
            <?php if (!empty($paged_trips)): ?>
            <div class="yatra-trip-grid" id="trip-grid">
                <?php foreach ($paged_trips as $trip): ?>
                    <?php 
                    // Convert stdClass to Trip model instance if needed for consistent data access
                    if (!($trip instanceof \Yatra\Models\Trip)) {
                        $trip = \Yatra\Models\Trip::fromStdClass($trip);
                    }
                    ?>
                    <?php include(dirname(__FILE__) . '/trip-listing-card.php'); ?>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="yatra-no-trips-found">
                <div class="yatra-no-trips-icon">
                    <svg width="32" height="32" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 011.447-.894L9 7m0 13l6-3m-6 3V7m6 10l4.553 2.276A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 0L9 7"/>
                    </svg>
                </div>
                <h3><?php echo esc_html__('No trips found', 'yatra'); ?></h3>
                <p><?php
                    /* translators: %s: taxonomy term name (destination, activity, or category). */
                    echo sprintf(esc_html__('There are no trips available for %s at the moment. Please check back later or explore other options.', 'yatra'), esc_html($taxonomy_data->name));
                ?></p>
                <a href="<?php echo esc_url(home_url('/' . \Yatra\Services\SettingsService::getTripBase() . '/')); ?>" class="yatra-btn yatra-btn-primary yatra-archive-card-cta">
                    <?php echo yatra_svg_icon('globe', 'yatra-btn-icon'); ?>
                    <span><?php echo esc_html__('Browse All Trips', 'yatra'); ?></span>
                </a>
            </div>
            <?php endif; ?>

            <?php if ($total_pages > 1): ?>
                <div class="yatra-listing-pagination">
                    <?php
                    $prev_page = max(1, $current_page - 1);
                    $next_page = min($total_pages, $current_page + 1);
                    ?>

                    <?php if ($current_page <= 1): ?>
                        <span class="yatra-pagination-btn disabled" aria-disabled="true">
                            <?php echo yatra_svg_icon('chevron-left', 'yatra-btn-icon'); ?>
                            <span><?php echo esc_html__('Previous', 'yatra'); ?></span>
                        </span>
                    <?php else: ?>
                        <a class="yatra-pagination-btn" href="<?php echo esc_url(yatra_build_current_request_paged_url($prev_page)); ?>">
                            <?php echo yatra_svg_icon('chevron-left', 'yatra-btn-icon'); ?>
                            <span><?php echo esc_html__('Previous', 'yatra'); ?></span>
                        </a>
                    <?php endif; ?>

                    <?php
                    $range = 2;
                    for ($i = 1; $i <= $total_pages; $i++) :
                        if ($i == 1 || $i == $total_pages || ($i >= $current_page - $range && $i <= $current_page + $range)) :
                            if ($i === $current_page) :
                                ?>
                                <span class="yatra-pagination-btn active"><?php echo esc_html((string) $i); ?></span>
                                <?php
                            else :
                                ?>
                                <a class="yatra-pagination-btn" href="<?php echo esc_url(yatra_build_current_request_paged_url($i)); ?>"><?php echo esc_html((string) $i); ?></a>
                                <?php
                            endif;
                        elseif ($i == $current_page - $range - 1 || $i == $current_page + $range + 1) :
                            ?>
                            <span class="yatra-pagination-ellipsis">...</span>
                            <?php
                        endif;
                    endfor;
                    ?>

                    <?php if ($current_page >= $total_pages): ?>
                        <span class="yatra-pagination-btn disabled" aria-disabled="true">
                            <span><?php echo esc_html__('Next', 'yatra'); ?></span>
                            <?php echo yatra_svg_icon('chevron-right', 'yatra-btn-icon'); ?>
                        </span>
                    <?php else: ?>
                        <a class="yatra-pagination-btn" href="<?php echo esc_url(yatra_build_current_request_paged_url($next_page)); ?>">
                            <span><?php echo esc_html__('Next', 'yatra'); ?></span>
                            <?php echo yatra_svg_icon('chevron-right', 'yatra-btn-icon'); ?>
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Grid/list view: handled by assets/js/listing.js (per-page localStorage via grid id)

    // Sort: server-side (#yatra-sort-filter + listing-filters.js).

    // Make trip image area clickable via JS (preserve markup/design)
    const imageWrappers = document.querySelectorAll('.yatra-trip-card .yatra-trip-image[data-permalink]');
    imageWrappers.forEach(function(wrapper) {
        wrapper.addEventListener('click', function (event) {
            // Do not navigate when clicking the favorite button inside the image area
            var target = event.target;
            if (target instanceof Element && target.closest('.yatra-favorite-btn')) {
                return;
            }

            var url = wrapper.getAttribute('data-permalink');
            if (url) {
                window.location.href = url;
            }
        });
    });
});
</script>

<?php
yatra_get_footer();
?>



