<?php
/**
 * Installs a small must-use loader so the guards still run on a copy where
 * the plugin was deactivated in the database.
 *
 * @package SafeCloneKit
 */

namespace SafeCloneKit;

defined( 'ABSPATH' ) || exit;

/**
 * Must-use loader management.
 */
class MU_Loader {

	const FILE   = 'safe-clone-kit-loader.php';
	const MARKER = 'Safe Clone Kit must-use loader';

	/**
	 * Full path of the loader.
	 *
	 * @return string
	 */
	public static function path() {
		return trailingslashit( WPMU_PLUGIN_DIR ) . self::FILE;
	}

	/**
	 * Whether the loader is installed.
	 *
	 * @return bool
	 */
	public static function is_installed() {
		return file_exists( self::path() );
	}

	/**
	 * Get a direct filesystem instance.
	 *
	 * @return \WP_Filesystem_Base|null
	 */
	private static function filesystem() {
		global $wp_filesystem;
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			return null;
		}
		return $wp_filesystem;
	}

	/**
	 * Install the loader.
	 *
	 * @return true|\WP_Error
	 */
	public static function install() {
		$fs = self::filesystem();
		if ( null === $fs ) {
			return new \WP_Error( 'safe_clone_kit_fs', __( 'WordPress could not get write access to the must-use plugins folder.', 'safe-clone-kit' ) );
		}
		if ( ! $fs->is_dir( WPMU_PLUGIN_DIR ) && ! $fs->mkdir( WPMU_PLUGIN_DIR, FS_CHMOD_DIR ) ) {
			return new \WP_Error( 'safe_clone_kit_fs', __( 'Could not create the must-use plugins folder.', 'safe-clone-kit' ) );
		}

		$basename = plugin_basename( SAFE_CLONE_KIT_FILE );
		$code     = "<?php\n"
			. "/**\n"
			. ' * Plugin Name: ' . self::MARKER . "\n"
			. " * Description: Loads Safe Clone Kit early, even if the plugin is deactivated. Delete this file to remove it.\n"
			. " */\n\n"
			. "defined( 'ABSPATH' ) || exit;\n\n"
			. '$safe_clone_kit_main = WP_PLUGIN_DIR . ' . var_export( '/' . $basename, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes a quoted PHP string literal.
			. "if ( is_readable( \$safe_clone_kit_main ) ) {\n"
			. "\trequire_once \$safe_clone_kit_main;\n"
			. "}\n"
			. "unset( \$safe_clone_kit_main );\n";

		if ( ! $fs->put_contents( self::path(), $code, FS_CHMOD_FILE ) ) {
			return new \WP_Error( 'safe_clone_kit_fs', __( 'Could not write the must-use loader.', 'safe-clone-kit' ) );
		}
		return true;
	}

	/**
	 * Remove the loader, but only if it is ours.
	 *
	 * @return bool
	 */
	public static function uninstall() {
		$path = self::path();
		if ( ! file_exists( $path ) ) {
			return true;
		}
		$fs = self::filesystem();
		if ( null === $fs ) {
			return false;
		}
		$contents = (string) $fs->get_contents( $path );
		if ( false === strpos( $contents, self::MARKER ) ) {
			return false;
		}
		return (bool) $fs->delete( $path );
	}
}
