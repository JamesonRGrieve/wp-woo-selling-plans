<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/* Run by `bootstrap.php` in a process of its own: WooCommerce wants a WordPress that is installed before it loads. */

const WP_INSTALLING = true;
/** @var list<string> $argv */
$content = $argv[1];
require __DIR__ . '/wordpress.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';

add_filter('pre_wp_mail', '__return_true');
wp_install('Sample Shop', 'morgan', 'morgan@example.com', true, user_password: 'only-for-this-run');
update_option('siteurl', 'https://example.com');
update_option('home', 'https://example.com');
