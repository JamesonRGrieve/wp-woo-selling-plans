<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/* This plugin in a real WordPress with a real WooCommerce on a temporary SQLite database: stand-ins for their functions would only repeat what we believe about them. The same file in every companion plugin. */

require __DIR__ . '/../vendor/autoload.php';

$content = sys_get_temp_dir() . '/wp-woo-companion-' . getmypid();
$vendor = (string) realpath(__DIR__ . '/../vendor');
mkdir($content . '/themes', recursive: true);
mkdir($content . '/mu-plugins');
file_put_contents($content . '/db.php', "<?php const DB_ENGINE = 'sqlite'; require '{$vendor}/wordpress/sqlite-database-integration/wp-includes/sqlite/db.php';");
register_shutdown_function(static function () use ($content): void {
    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
    (new WP_Filesystem_Direct(null))->rmdir($content, true);
});

passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/install.php') . ' ' . escapeshellarg($content), $failed);
if ($failed !== 0) {
    throw new RuntimeException('WordPress could not be installed for the tests.');
}
file_put_contents($content . '/mu-plugins/woocommerce.php', "<?php require '{$vendor}/woocommerce/woocommerce/woocommerce.php';");
// What else the plugin needs, then the plugin; WordPress loads these in the order of their names.
foreach (glob($vendor . '/wordpress-plugin/*/*.php') ?: [] as $needed) {
    if (basename($needed, '.php') === basename(dirname($needed))) {
        file_put_contents($content . '/mu-plugins/' . basename($needed), "<?php require '{$needed}';");
    }
}
foreach (glob(dirname(__DIR__) . '/wp-woo-*.php') ?: [] as $plugin) {
    file_put_contents($content . '/mu-plugins/zz-plugin.php', "<?php require '{$plugin}';");
}
if (is_file(__DIR__ . '/prepare.php')) {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/prepare.php') . ' ' . escapeshellarg($content), $failed);
    if ($failed !== 0) {
        throw new RuntimeException('What the plugin needs could not be prepared for the tests.');
    }
}
require __DIR__ . '/wordpress.php';
add_filter('pre_wp_mail', '__return_true');
add_filter('wp_redirect', '__return_false');
add_filter('woocommerce_set_cookie_enabled', '__return_false');
