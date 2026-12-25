<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/* Loads WordPress from the folder that `bootstrap.php` made. Needs `$content`, that folder. */

// PHPUnit loads this file inside a function, and WordPress expects these to be global.
global $wpdb, $wp_rewrite, $wp, $wp_query, $wp_the_query, $wp_locale, $table_prefix, $wp_version, $shortcode_tags, $wp_theme_directories, $woocommerce;

/** @var string $content */
define('ABSPATH', dirname(__DIR__) . '/vendor/wordpress/core/');
define('DB_PATH', $content . '/wp.sqlite'); // not in memory: two processes use it
const DB_NAME = 'wp';
const DB_USER = '';
const DB_PASSWORD = '';
const DB_HOST = '';
const DISABLE_WP_CRON = true;
const WP_HTTP_BLOCK_EXTERNAL = true;
define('WP_CONTENT_DIR', $content);
const WP_CONTENT_URL = 'https://example.com/wp-content';
$table_prefix = 'wp_';
$_SERVER += ['HTTP_HOST' => 'example.com', 'SERVER_NAME' => 'example.com', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'REMOTE_ADDR' => '127.0.0.1'];

require ABSPATH . 'wp-settings.php';
