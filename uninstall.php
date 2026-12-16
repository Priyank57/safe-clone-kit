<?php
/**
 * Removes the plugin's options and its must-use loader.
 *
 * @package SafeCloneKit
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'safe_clone_kit_settings', 'safe_clone_kit_origin', 'safe_clone_kit_copy_flag', 'safe_clone_kit_mail_log', 'safe_clone_kit_http_log' ) as $safe_clone_kit_option ) {
	delete_option( $safe_clone_kit_option );
}

$safe_clone_kit_loader = trailingslashit( WPMU_PLUGIN_DIR ) . 'safe-clone-kit-loader.php';
if ( file_exists( $safe_clone_kit_loader ) && false !== strpos( (string) file_get_contents( $safe_clone_kit_loader ), 'Safe Clone Kit must-use loader' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file check.
	wp_delete_file( $safe_clone_kit_loader );
}
