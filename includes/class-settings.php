<?php
/**
 * Settings storage and sanitising.
 *
 * @package SafeCloneKit
 */

namespace SafeCloneKit;

defined( 'ABSPATH' ) || exit;

/**
 * Settings. They are saved on the live site too, so every copy inherits them.
 */
class Settings {

	const OPTION = 'safe_clone_kit_settings';

	/**
	 * Field types that the anonymiser understands.
	 *
	 * @return string[]
	 */
	public static function field_types() {
		return array( 'email', 'name', 'first_name', 'last_name', 'phone', 'address', 'city', 'postcode', 'ip', 'date', 'redact', 'blank', 'null' );
	}

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'mail_mode'            => 'block',
			'mail_redirect_to'     => '',
			'mail_allowed_domains' => array(),
			'http_mode'            => 'block',
			'http_allowed_hosts'   => array( 'api.wordpress.org', 'downloads.wordpress.org', 'wordpress.org' ),
			'allowed_gateways'     => array( 'bacs', 'cheque', 'cod' ),
			'keep_user_ids'        => array(),
			'extra_usermeta'       => array(),
			'extra_ordermeta'      => array(),
			'custom_rules'         => array(),
		);
	}

	/**
	 * Get all settings or one key.
	 *
	 * @param string|null $key Key.
	 * @return mixed
	 */
	public static function get( $key = null ) {
		$saved    = get_option( self::OPTION, array() );
		$settings = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		if ( null === $key ) {
			return $settings;
		}
		return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
	}

	/**
	 * Split a textarea or comma list into trimmed, non-empty lines.
	 *
	 * @param mixed $value Raw value.
	 * @return string[]
	 */
	public static function split_list( $value ) {
		if ( is_array( $value ) ) {
			$value = implode( "\n", $value );
		}
		$items = preg_split( '/[\r\n,]+/', (string) $value );
		$items = array_map( 'trim', (array) $items );
		return array_values( array_unique( array_filter( $items, 'strlen' ) ) );
	}

	/**
	 * Sanitize callback for register_setting().
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? wp_unslash( $input ) : array();
		$clean = self::defaults();

		$clean['mail_mode'] = ( isset( $input['mail_mode'] ) && 'redirect' === $input['mail_mode'] ) ? 'redirect' : 'block';

		$redirect = isset( $input['mail_redirect_to'] ) ? sanitize_email( $input['mail_redirect_to'] ) : '';
		if ( 'redirect' === $clean['mail_mode'] && ! is_email( $redirect ) ) {
			self::error( 'redirect', __( 'Enter a valid test inbox to redirect mail. Mail stays blocked until you do.', 'safe-clone-kit' ) );
			$clean['mail_mode'] = 'block';
		}
		$clean['mail_redirect_to'] = $redirect;

		$domains = array();
		foreach ( self::split_list( isset( $input['mail_allowed_domains'] ) ? $input['mail_allowed_domains'] : '' ) as $domain ) {
			$domain = strtolower( ltrim( $domain, '@' ) );
			if ( preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain ) ) {
				$domains[] = $domain;
			}
		}
		$clean['mail_allowed_domains'] = array_values( array_unique( $domains ) );

		$clean['http_mode'] = ( isset( $input['http_mode'] ) && 'off' === $input['http_mode'] ) ? 'off' : 'block';

		$hosts = array();
		foreach ( self::split_list( isset( $input['http_allowed_hosts'] ) ? $input['http_allowed_hosts'] : '' ) as $host ) {
			$host = strtolower( $host );
			if ( preg_match( '/^(\*\.)?[a-z0-9.-]+$/', $host ) ) {
				$hosts[] = $host;
			}
		}
		$clean['http_allowed_hosts'] = array_values( array_unique( $hosts ) );

		$clean['allowed_gateways'] = array_values( array_unique( array_filter( array_map( 'sanitize_key', self::split_list( isset( $input['allowed_gateways'] ) ? $input['allowed_gateways'] : '' ) ) ) ) );

		$clean['keep_user_ids'] = self::parse_ids( isset( $input['keep_user_ids'] ) ? $input['keep_user_ids'] : '' );

		$clean['extra_usermeta']  = self::parse_meta_rules( isset( $input['extra_usermeta'] ) ? $input['extra_usermeta'] : '', 'extra_usermeta' );
		$clean['extra_ordermeta'] = self::parse_meta_rules( isset( $input['extra_ordermeta'] ) ? $input['extra_ordermeta'] : '', 'extra_ordermeta' );
		$clean['custom_rules']    = self::parse_custom_rules( isset( $input['custom_rules'] ) ? $input['custom_rules'] : '' );

		return $clean;
	}

	/**
	 * Report a settings problem when the Settings API is loaded (admin only).
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 */
	private static function error( $code, $message ) {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( self::OPTION, $code, $message );
		}
	}

	/**
	 * Parse a list of user IDs.
	 *
	 * @param mixed $value Raw value.
	 * @return int[]
	 */
	public static function parse_ids( $value ) {
		$ids = array_map( 'absint', self::split_list( $value ) );
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Parse "meta_key:type" lines.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $field Field name for error messages.
	 * @return array<string,string>
	 */
	public static function parse_meta_rules( $value, $field ) {
		$rules = array();
		if ( is_array( $value ) && ! isset( $value[0] ) ) {
			$lines = array();
			foreach ( $value as $key => $type ) {
				$lines[] = $key . ':' . $type;
			}
			$value = $lines;
		}
		foreach ( self::split_list( $value ) as $line ) {
			$parts = array_map( 'trim', explode( ':', $line ) );
			$key   = isset( $parts[0] ) ? $parts[0] : '';
			$type  = isset( $parts[1] ) ? strtolower( $parts[1] ) : 'redact';
			if ( ! preg_match( '/^[A-Za-z0-9_\-]{1,255}$/', $key ) || ! in_array( $type, self::field_types(), true ) ) {
				/* translators: %s: the rejected line. */
				self::error( $field . md5( $line ), sprintf( __( 'Ignored meta rule "%s". Use meta_key:type with a supported type.', 'safe-clone-kit' ), $line ) );
				continue;
			}
			$rules[ $key ] = $type;
		}
		return $rules;
	}

	/**
	 * Parse "table.column:type[:user_column]" lines and check they exist.
	 *
	 * @param mixed $value Raw value.
	 * @return array[]
	 */
	public static function parse_custom_rules( $value ) {
		global $wpdb;

		if ( is_array( $value ) && isset( $value[0] ) && is_array( $value[0] ) ) {
			$lines = array();
			foreach ( $value as $rule ) {
				$lines[] = $rule['table'] . '.' . $rule['column'] . ':' . $rule['type'] . ( empty( $rule['user_column'] ) ? '' : ':' . $rule['user_column'] );
			}
			$value = $lines;
		}

		$rules = array();
		foreach ( self::split_list( $value ) as $line ) {
			if ( ! preg_match( '/^([A-Za-z0-9_$]+)\.([A-Za-z0-9_$]+):([a-z_]+)(?::([A-Za-z0-9_$]+))?$/', $line, $m ) ) {
				/* translators: %s: the rejected line. */
				self::error( 'rule' . md5( $line ), sprintf( __( 'Ignored rule "%s". Use table.column:type or table.column:type:user_id_column.', 'safe-clone-kit' ), $line ) );
				continue;
			}
			$table       = $m[1];
			$column      = $m[2];
			$type        = $m[3];
			$user_column = isset( $m[4] ) ? $m[4] : '';

			// Allow the table to be given without the database prefix.
			if ( ! self::table_exists( $table ) && self::table_exists( $wpdb->prefix . $table ) ) {
				$table = $wpdb->prefix . $table;
			}

			$problem = '';
			if ( ! in_array( $type, self::field_types(), true ) ) {
				$problem = __( 'unknown type', 'safe-clone-kit' );
			} elseif ( ! self::table_exists( $table ) ) {
				$problem = __( 'table not found', 'safe-clone-kit' );
			} elseif ( ! self::column_exists( $table, $column ) ) {
				$problem = __( 'column not found', 'safe-clone-kit' );
			} elseif ( '' !== $user_column && ! self::column_exists( $table, $user_column ) ) {
				$problem = __( 'user ID column not found', 'safe-clone-kit' );
			}

			if ( '' !== $problem ) {
				/* translators: 1: the rejected line, 2: reason. */
				self::error( 'rule' . md5( $line ), sprintf( __( 'Ignored rule "%1$s": %2$s.', 'safe-clone-kit' ), $line, $problem ) );
				continue;
			}

			$rules[] = array(
				'table'       => $table,
				'column'      => $column,
				'type'        => $type,
				'user_column' => $user_column,
			);
		}
		return $rules;
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	public static function table_exists( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Whether a column exists in a table.
	 *
	 * @param string $table  Table name.
	 * @param string $column Column name.
	 * @return bool
	 */
	public static function column_exists( $table, $column ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $wpdb->esc_like( $column ) ) );
		return $column === $found;
	}

	/**
	 * Format meta rules for a textarea.
	 *
	 * @param array $rules Rules.
	 * @return string
	 */
	public static function meta_rules_to_text( $rules ) {
		$lines = array();
		foreach ( (array) $rules as $key => $type ) {
			$lines[] = $key . ':' . $type;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Format custom rules for a textarea.
	 *
	 * @param array $rules Rules.
	 * @return string
	 */
	public static function custom_rules_to_text( $rules ) {
		$lines = array();
		foreach ( (array) $rules as $rule ) {
			$lines[] = $rule['table'] . '.' . $rule['column'] . ':' . $rule['type'] . ( empty( $rule['user_column'] ) ? '' : ':' . $rule['user_column'] );
		}
		return implode( "\n", $lines );
	}
}
