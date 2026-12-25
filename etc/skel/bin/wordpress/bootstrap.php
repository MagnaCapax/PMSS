<?php
/** Executed as www-data by PHP inside the official WordPress container, before publication. */
if (PHP_SAPI !== 'cli' || !getenv('BLOG_HOST')) exit(1);
$password = trim((string) fgets(STDIN));
if (!preg_match('/^[a-f0-9]{48}$/D', $password)) exit(1);

define('WP_INSTALLING', true);
$_SERVER['REQUEST_URI'] = '/blog/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require '/var/www/html/blog/wp-load.php';
require_once ABSPATH.'wp-admin/includes/upgrade.php';

// The external URL does not exist yet. Keep the first run local and never email a password.
if (!is_blog_installed()) {
    add_filter('pre_wp_mail', '__return_true');
    add_filter('pre_http_request', static function () { return new WP_Error('offline'); });
    wp_install('My blog', 'blogowner', 'owner@example.invalid', true, '', $password);
}

// A WordPress database error can terminate PHP with status zero. Require positive evidence.
$owner = get_user_by('login', 'blogowner');
if (!$owner || !user_can($owner, 'manage_options') || !wp_check_password($password, $owner->user_pass)) exit(1);
// A previous attempt may have stopped after wp_install() created the administrator.
if (get_option('permalink_structure') !== '/%postname%/') {
    $wp_rewrite->set_permalink_structure('/%postname%/');
    flush_rewrite_rules(false);
    if (get_option('permalink_structure') !== '/%postname%/') exit(1);
}
echo "blog-ready\n";
