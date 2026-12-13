<?php
defined('WP_UNINSTALL_PLUGIN') || exit;
$settings=(array)get_option('ff_settings',[]);
if (empty($settings['purge'])) return;
global $wpdb;
$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'financeflow_files');
$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'financeflow');
foreach (['gemini','openai','openrouter','google_client','google_refresh'] as $key) delete_option('ff_secret_' . $key);
foreach (['gemini','openai','openrouter'] as $key) {
    delete_transient('ff_models_' . $key);
    delete_option('ff_catalog_' . $key);
}
delete_transient('ff_google_access');
delete_option('ff_settings');
delete_option('ff_schema');
remove_role('ff_invoice_staff');
$admin=get_role('administrator');
if ($admin) foreach (['ff_submit','ff_view','ff_manage','ff_export','ff_integrations'] as $cap) $admin->remove_cap($cap);
