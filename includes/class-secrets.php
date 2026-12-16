<?php
/**
 * Finds API keys, tokens and passwords stored in options.
 *
 * @package SafeCloneKit
 */

namespace SafeCloneKit;

defined( 'ABSPATH' ) || exit;

/**
 * Secrets scanner.
 *
 * Values are never displayed. Clearing blanks only the matching entries, so
 * the rest of a plugin's settings stay intact.
 */
class Secrets {

	const PATTERN = '/(api[_-]?key|secret|token|passw(or)?d|passwd|private[_-]?key|access[_-]?key|licen[cs]e[_-]?key|signing[_-]?key|webhook[_-]?key|bearer|credential)/i';

	/**
	 * Options never touched.
	 *
	 * @return string[]
	 */
	private static function excluded() {
		global $wpdb;
		return array( 'auth_key', 'auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt', 'secure_auth_key', 'secure_auth_salt', 'recovery_keys', 'cron', 'rewrite_rules', $wpdb->prefix . 'user_roles' );
	}

	/**
	 * Scan options.
	 *
	 * @return array[] Each item: name, size, paths (matching keys).
	 */
	public static function scan() {
		global $wpdb;

		$where = array();
		$args  = array( $wpdb->options );
		foreach ( array( 'key', 'secret', 'token', 'passw', 'api', 'credential' ) as $word ) {
			$like    = '%' . $wpdb->esc_like( $word ) . '%';
			$where[] = 'option_name LIKE %s OR option_value LIKE %s';
			$args[]  = $like;
			$args[]  = $like;
		}
		$args[] = $wpdb->esc_like( '_transient' ) . '%';
		$args[] = $wpdb->esc_like( '_site_transient' ) . '%';
		$args[] = $wpdb->esc_like( 'safe_clone_kit' ) . '%';

		$sql = 'SELECT option_name, option_value FROM %i WHERE (' . implode( ' OR ', $where ) . ') AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY option_name LIMIT 1000';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Placeholders are built above.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		$found = array();
		foreach ( (array) $rows as $row ) {
			if ( in_array( $row['option_name'], self::excluded(), true ) ) {
				continue;
			}
			$value = maybe_unserialize( $row['option_value'] );
			$paths = array();
			if ( is_array( $value ) ) {
				self::walk( $value, '', $paths );
			} elseif ( is_scalar( $value ) && '' !== (string) $value && preg_match( self::PATTERN, $row['option_name'] ) ) {
				$paths[] = '(value)';
			}
			if ( $paths ) {
				$found[] = array(
					'name'  => $row['option_name'],
					'size'  => strlen( (string) $row['option_value'] ),
					'paths' => $paths,
				);
			}
		}
		return $found;
	}

	/**
	 * Collect paths of non-empty scalar entries whose key looks secret.
	 *
	 * @param array  $data   Data.
	 * @param string $prefix Path so far.
	 * @param array  $paths  Collected paths.
	 */
	private static function walk( array $data, $prefix, array &$paths ) {
		foreach ( $data as $key => $item ) {
			$path = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( is_array( $item ) ) {
				self::walk( $item, $path, $paths );
			} elseif ( is_scalar( $item ) && '' !== (string) $item && is_string( $key ) && preg_match( self::PATTERN, $key ) ) {
				$paths[] = $path;
			}
		}
	}

	/**
	 * Blank matching entries.
	 *
	 * @param array $data Data.
	 * @return array
	 */
	private static function blank( array $data ) {
		foreach ( $data as $key => $item ) {
			if ( is_array( $item ) ) {
				$data[ $key ] = self::blank( $item );
			} elseif ( is_scalar( $item ) && is_string( $key ) && preg_match( self::PATTERN, $key ) ) {
				$data[ $key ] = '';
			}
		}
		return $data;
	}

	/**
	 * Clear secrets in the given options. Only options the scanner reports
	 * can be changed, and only in clone mode.
	 *
	 * @param string[] $names Option names.
	 * @return int|\WP_Error Number of options changed.
	 */
	public static function clear( array $names ) {
		if ( ! Environment::is_clone() ) {
			return new \WP_Error( 'safe_clone_kit_not_clone', __( 'Secrets can only be cleared in clone mode.', 'safe-clone-kit' ) );
		}
		$allowed = wp_list_pluck( self::scan(), 'name' );
		$changed = 0;
		foreach ( array_intersect( $names, $allowed ) as $name ) {
			$value = get_option( $name );
			$new   = is_array( $value ) ? self::blank( $value ) : '';
			if ( $new !== $value && update_option( $name, $new ) ) {
				++$changed;
			}
		}
		return $changed;
	}
}
