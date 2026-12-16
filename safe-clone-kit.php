<?php
/**
 * Plugin Name:       Safe Clone Kit
 * Plugin URI:        https://wordpress.org/plugins/safe-clone-kit/
 * Description:       Makes copies of a live site safe to work on. On a clone it stops real emails, scheduled jobs, online payments, webhooks and outbound API calls, and it can anonymise customer data.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Pharmacy Mentor
 * Author URI:        https://profiles.wordpress.org/priyank57/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       safe-clone-kit
 *
 * @package SafeCloneKit
 */

defined( 'ABSPATH' ) || exit;

// The must-use loader and the normal plugin loader can both include this file.
if ( defined( 'SAFE_CLONE_KIT_VERSION' ) ) {
	return;
}

define( 'SAFE_CLONE_KIT_VERSION', '1.0.0' );
define( 'SAFE_CLONE_KIT_FILE', __FILE__ );
define( 'SAFE_CLONE_KIT_DIR', plugin_dir_path( __FILE__ ) );
define( 'SAFE_CLONE_KIT_URL', plugin_dir_url( __FILE__ ) );

require_once SAFE_CLONE_KIT_DIR . 'includes/class-environment.php';
require_once SAFE_CLONE_KIT_DIR . 'includes/class-settings.php';
require_once SAFE_CLONE_KIT_DIR . 'includes/class-logger.php';
require_once SAFE_CLONE_KIT_DIR . 'includes/class-guards.php';
require_once SAFE_CLONE_KIT_DIR . 'includes/class-anonymizer.php';
require_once SAFE_CLONE_KIT_DIR . 'includes/class-secrets.php';
require_once SAFE_CLONE_KIT_DIR . 'includes/class-mu-loader.php';

// Sanitize settings however they are saved (admin form, code or WP-CLI).
add_filter( 'sanitize_option_' . SafeCloneKit\Settings::OPTION, array( 'SafeCloneKit\\Settings', 'sanitize' ) );

/*
 * Guards are registered as soon as the file loads, before other plugins run,
 * so nothing can send mail or call out during their own start-up.
 */
( new SafeCloneKit\Guards() )->register();

if ( is_admin() ) {
	require_once SAFE_CLONE_KIT_DIR . 'includes/class-admin.php';
	( new SafeCloneKit\Admin() )->register();
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once SAFE_CLONE_KIT_DIR . 'includes/class-cli.php';
	WP_CLI::add_command( 'safe-clone', 'SafeCloneKit\\CLI' );
}

register_activation_hook( __FILE__, array( 'SafeCloneKit\\Environment', 'on_activation' ) );
