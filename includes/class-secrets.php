<?php
/**
 * Finds API keys, tokens and passwords stored in options and WooCommerce tables.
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
	 * Names that mention a secret but describe a setting about it, such as
	 * woocommerce_myaccount_lost_password_endpoint. Kept short on purpose:
	 * missing a real secret is worse than listing a harmless setting.
	 */
	const NOT_SECRET = '/[_-]?(endpoint|page|page[_-]?id|(min|max)?[_-]?length|strength|expiry|expires|expiration|ttl|label|title|placeholder|enabled|count|limit)$/i';

	/**
	 * Prefix marking a scan result that is a table column, not an option.
	 */
	const TABLE_PREFIX = 'table:';

	/**
	 * WooCommerce columns that hold secrets, as table (no prefix) => column.
	 *
	 * @return array<string,string>
	 */
	private static function table_columns() {
		return array(
			'woocommerce_payment_tokens' => 'token',
			'wc_webhooks'                => 'secret',
		);
	}

	/**
	 * Whether a named value looks like a secret.
	 *
	 * On/off values are never secrets, whatever the setting is called.
	 *
	 * @param string $name  Option name or array key.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	private static function is_secret( $name, $value ) {
		if ( ! is_scalar( $value ) || is_bool( $value ) ) {
			return false;
		}
		if ( in_array( strtolower( trim( (string) $value ) ), array( '', '0', '1', 'yes', 'no', 'on', 'off', 'true', 'false' ), true ) ) {
			return false;
		}
		return preg_match( self::PATTERN, $name ) && ! preg_match( self::NOT_SECRET, $name );
	}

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
	 * Scan options and WooCommerce tables.
	 *
	 * @return array[] Each item: name, size, paths (matching keys).
	 */
	public static function scan() {
		global $wpdb;

		$where = array();
		$args  = array( $wpdb->options );
		foreach ( array( 'key', 'secret', 'token', 'passw', 'api', 'credential', 'bearer' ) as $word ) {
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
			} elseif ( self::is_secret( $row['option_name'], $value ) ) {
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
		return array_merge( $found, self::scan_tables() );
	}

	/**
	 * Scan the WooCommerce tables.
	 *
	 * @return array[] Same shape as scan().
	 */
	private static function scan_tables() {
		global $wpdb;
		$found = array();
		foreach ( self::table_columns() as $name => $column ) {
			$table = $wpdb->prefix . $name;
			if ( ! Settings::table_exists( $table ) || ! Settings::column_exists( $table, $column ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must reflect the live table.
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS total, SUM(LENGTH(%i)) AS size FROM %i WHERE %i <> ''", $column, $table, $column ), ARRAY_A );
			if ( empty( $row['total'] ) ) {
				continue;
			}
			$found[] = array(
				'name'  => self::TABLE_PREFIX . $name,
				'size'  => (int) $row['size'],
				/* translators: 1: column name, 2: number of rows. */
				'paths' => array( sprintf( _n( '%1$s (%2$d row)', '%1$s (%2$d rows)', (int) $row['total'], 'safe-clone-kit' ), $column, (int) $row['total'] ) ),
			);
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
			} elseif ( is_string( $key ) && self::is_secret( $key, $item ) ) {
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
			} elseif ( is_string( $key ) && self::is_secret( $key, $item ) ) {
				$data[ $key ] = '';
			}
		}
		return $data;
	}

	/**
	 * Clear secrets in the given scan results. Only items the scanner reports
	 * can be changed, and only in clone mode.
	 *
	 * @param string[] $names Names from scan().
	 * @return int|\WP_Error Number of items changed.
	 */
	public static function clear( array $names ) {
		if ( ! Environment::is_clone() ) {
			return new \WP_Error( 'safe_clone_kit_not_clone', __( 'Secrets can only be cleared in clone mode.', 'safe-clone-kit' ) );
		}
		$allowed = wp_list_pluck( self::scan(), 'name' );
		$changed = 0;
		foreach ( array_intersect( $names, $allowed ) as $name ) {
			if ( 0 === strpos( $name, self::TABLE_PREFIX ) ) {
				$changed += self::clear_table( substr( $name, strlen( self::TABLE_PREFIX ) ) ) ? 1 : 0;
				continue;
			}
			$value = get_option( $name );
			$new   = is_array( $value ) ? self::blank( $value ) : '';
			if ( $new !== $value && update_option( $name, $new ) ) {
				++$changed;
			}
		}
		return $changed;
	}

	/**
	 * Blank the secret column of a known table.
	 *
	 * @param string $name Table name without the database prefix.
	 * @return bool Whether any row changed.
	 */
	private static function clear_table( $name ) {
		global $wpdb;
		$columns = self::table_columns();
		if ( ! isset( $columns[ $name ] ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cache is flushed below.
		$rows = $wpdb->query( $wpdb->prepare( "UPDATE %i SET %i = '' WHERE %i <> ''", $wpdb->prefix . $name, $columns[ $name ], $columns[ $name ] ) );
		// WooCommerce caches token and webhook objects, secrets included.
		wp_cache_flush();
		return (bool) $rows;
	}
}
