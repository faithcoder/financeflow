<?php
/**
 * Plugin Name: FinanceFlow Invoice Manager
 * Description: Private invoice capture, transaction register, CSV export, and optional AI and Google sync.
 * Version: 1.0.1
 * Requires at least: 6.4
 * Requires PHP: 8.1
 */
defined('ABSPATH') || exit;
define('FF_FILE', __FILE__);
foreach (['core','integrations','admin'] as $part) {
    require __DIR__ . '/includes/' . $part . '.php';
}
register_activation_hook(__FILE__, 'ff_install');
register_deactivation_hook(__FILE__, static function () { wp_clear_scheduled_hook('ff_process_queue'); });
add_action('plugins_loaded', static function () {
    if (get_option('ff_schema') !== '1') ff_install();
});
add_filter('cron_schedules', static function ($schedules) {
    $schedules['ff_minute'] = ['interval' => 60, 'display' => 'FinanceFlow every minute'];
    return $schedules;
});
add_action('init', static function () {
    if (!wp_next_scheduled('ff_process_queue')) wp_schedule_event(time() + 60, 'ff_minute', 'ff_process_queue');
});
add_action('ff_process_queue', 'ff_queue');
