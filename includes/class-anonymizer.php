<?php
/**
 * Replaces personal data on a clone with obviously fake values.
 *
 * @package SafeCloneKit
 */

namespace SafeCloneKit;

defined( 'ABSPATH' ) || exit;

/**
 * Anonymiser.
 *
 * Every update is a single SQL statement with no user input in the SQL text:
 * table and column names come from fixed lists or are checked against the
 * schema, and values are bound through $wpdb->prepare().
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
 * phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
 */
class Anonymizer {

	/**
	 * Placeholder ID that never matches, so NOT IN () lists are never empty.
	 */
	const SENTINEL = -1;

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * User IDs to leave untouched, including the sentinel.
	 *
	 * @var int[]
	 */
	private $keep = array();

	/**
	 * Order IDs belonging to kept users, including the sentinel.
	 *
	 * @var int[]
	 */
	private $kept_orders = array();

	/**
	 * Rows changed per step.
	 *
	 * @var array<string,int|string>
	 */
	private $report = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->db = $wpdb;
	}

	/**
	 * Whether anonymising is allowed here.
	 *
	 * @return true|\WP_Error
	 */
	public static function can_run() {
		if ( is_multisite() ) {
			return new \WP_Error( 'safe_clone_kit_multisite', __( 'Anonymising multisite networks is not supported yet.', 'safe-clone-kit' ) );
		}
		if ( ! Environment::is_clone() ) {
			return new \WP_Error( 'safe_clone_kit_not_clone', __( 'Refusing to anonymise: this site is not in clone mode.', 'safe-clone-kit' ) );
		}
		if ( Environment::explicitly_production() ) {
			return new \WP_Error( 'safe_clone_kit_production', __( 'Refusing to anonymise: WP_ENVIRONMENT_TYPE is set to production.', 'safe-clone-kit' ) );
		}
		return true;
	}

	/**
	 * Run every step.
	 *
	 * @param int[] $keep_ids    User IDs whose data stays real (for example the
	 *                           patient you are debugging).
	 * @param bool  $keep_admins Keep administrator accounts so the team can
	 *                           still log in. Default true.
	 * @return array|\WP_Error Rows changed per step.
	 */
	public function run( array $keep_ids, $keep_admins = true ) {
		$allowed = self::can_run();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$keep = array_filter( array_map( 'absint', $keep_ids ) );
		if ( get_current_user_id() ) {
			$keep[] = get_current_user_id();
		}
		if ( $keep_admins ) {
			$keep = array_merge(
				$keep,
				array_map(
					'intval',
					get_users(
						array(
							'role'   => 'administrator',
							'fields' => 'ID',
						)
					)
				)
			);
		}
		$keep[]            = self::SENTINEL;
		$this->keep        = array_values( array_unique( $keep ) );
		$this->kept_orders = $this->find_kept_orders();
		$this->report      = array();

		$this->users();
		$this->usermeta();
		$this->comments();
		$this->order_notes();
		$this->hpos_orders();
		$this->legacy_orders();
		$this->customer_lookup();
		$this->sessions();
		$this->download_permissions();
		$this->download_log();
		$this->custom_rules();
		$this->mail_log();

		wp_cache_flush();

		/**
		 * Fires after anonymising, so other code can clean its own data.
		 *
		 * @param array $report Rows changed per step.
		 * @param int[] $keep   Kept user IDs (includes -1 as a placeholder).
		 */
		do_action( 'safe_clone_kit_after_anonymize', $this->report, $this->keep );

		return $this->report;
	}

	/*
	 * ---- Helpers ----
	 */

	/**
	 * Placeholders for a list of integers.
	 *
	 * @param array $ids IDs.
	 * @return string
	 */
	private function int_placeholders( array $ids ) {
		return implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	}

	/**
	 * Placeholders for a list of strings.
	 *
	 * @param array $values Values.
	 * @return string
	 */
	private function str_placeholders( array $values ) {
		return implode( ',', array_fill( 0, count( $values ), '%s' ) );
	}

	/**
	 * Store a step result.
	 *
	 * @param string    $label  Step label.
	 * @param int|false $result Query result.
	 */
	private function record( $label, $result ) {
		if ( false === $result ) {
			$this->report[ $label ] = 'error: ' . $this->db->last_error;
			return;
		}
		$this->report[ $label ] = ( isset( $this->report[ $label ] ) && is_int( $this->report[ $label ] ) ? $this->report[ $label ] : 0 ) + (int) $result;
	}

	/**
	 * SQL expression producing a fake value.
	 *
	 * Only fixed, internal identifiers are passed in for $id_col and $value_col.
	 *
	 * @param string $type      Field type.
	 * @param string $id_col    Column holding a row ID, or '' for none.
	 * @param string $prefix    Prefix for fake emails.
	 * @param string $value_col Column being replaced, so empty values stay empty.
	 * @return string
	 */
	private function expr( $type, $id_col, $prefix, $value_col ) {
		$id = '' !== $id_col ? $id_col : 'LEFT(MD5(RAND()), 10)';
		switch ( $type ) {
			case 'email':
				$value = "CONCAT('{$prefix}', {$id}, '@example.invalid')";
				break;
			case 'first_name':
				$value = "'Test'";
				break;
			case 'last_name':
				$value = "CONCAT('User ', {$id})";
				break;
			case 'name':
				$value = "CONCAT('Test User ', {$id})";
				break;
			case 'phone':
				// Ofcom reserves 07700 900000 to 900999 for drama and testing.
				$value = "'07700900000'";
				break;
			case 'address':
				$value = "CONCAT({$id}, ' Test Street')";
				break;
			case 'city':
				$value = "'Testville'";
				break;
			case 'postcode':
				$value = "'TE5 7ST'";
				break;
			case 'ip':
				$value = "'127.0.0.1'";
				break;
			case 'date':
				$value = "'1970-01-01'";
				break;
			case 'redact':
				$value = "'[redacted]'";
				break;
			case 'null':
				return 'NULL';
			default:
				return "''";
		}
		return "IF({$value_col} IS NULL OR {$value_col} = '', {$value_col}, {$value})";
	}

	/**
	 * Group a key => type map by type.
	 *
	 * @param array<string,string> $map Map.
	 * @return array<string,string[]>
	 */
	private function group_by_type( array $map ) {
		$groups = array();
		foreach ( $map as $key => $type ) {
			if ( in_array( $type, Settings::field_types(), true ) ) {
				$groups[ $type ][] = (string) $key;
			}
		}
		return $groups;
	}

	/**
	 * Order IDs that belong to kept users (orders, refunds and subscriptions).
	 *
	 * @return int[]
	 */
	private function find_kept_orders() {
		$ids  = array( self::SENTINEL );
		$real = array_values( array_diff( $this->keep, array( self::SENTINEL ) ) );
		if ( empty( $real ) ) {
			return $ids;
		}

		$orders_table = $this->db->prefix . 'wc_orders';
		if ( Settings::table_exists( $orders_table ) ) {
			$sql   = 'SELECT id FROM %i WHERE customer_id IN (' . $this->int_placeholders( $real ) . ')';
			$found = array_map( 'intval', (array) $this->db->get_col( $this->db->prepare( $sql, array_merge( array( $orders_table ), $real ) ) ) );
			if ( $found ) {
				$sql   = 'SELECT id FROM %i WHERE parent_order_id IN (' . $this->int_placeholders( $found ) . ')';
				$found = array_merge( $found, array_map( 'intval', (array) $this->db->get_col( $this->db->prepare( $sql, array_merge( array( $orders_table ), $found ) ) ) ) );
			}
			$ids = array_merge( $ids, $found );
		}

		$strings = array_map( 'strval', $real );
		$sql     = "SELECT post_id FROM %i WHERE meta_key = '_customer_user' AND meta_value IN (" . $this->str_placeholders( $strings ) . ')';
		$found   = array_map( 'intval', (array) $this->db->get_col( $this->db->prepare( $sql, array_merge( array( $this->db->postmeta ), $strings ) ) ) );
		if ( $found ) {
			$sql   = 'SELECT ID FROM %i WHERE post_parent IN (' . $this->int_placeholders( $found ) . ") AND post_type = 'shop_order_refund'";
			$found = array_merge( $found, array_map( 'intval', (array) $this->db->get_col( $this->db->prepare( $sql, array_merge( array( $this->db->posts ), $found ) ) ) ) );
		}

		return array_values( array_unique( array_merge( $ids, $found ) ) );
	}

	/*
	 * ---- Steps ----
	 */

	/**
	 * Users: email, login, names, URL, password and reset keys.
	 */
	private function users() {
		$hash = wp_hash_password( wp_generate_password( 40, true, true ) );
		$sql  = "UPDATE %i SET
				user_email = CONCAT('user', ID, '@example.invalid'),
				user_login = CONCAT('user', ID),
				user_nicename = CONCAT('user-', ID),
				display_name = CONCAT('User ', ID),
				user_url = '',
				user_activation_key = '',
				user_pass = %s
			WHERE ID NOT IN (" . $this->int_placeholders( $this->keep ) . ')';
		$this->record( 'users', $this->db->query( $this->db->prepare( $sql, array_merge( array( $this->db->users, $hash ), $this->keep ) ) ) );
	}

	/**
	 * User meta: names, WooCommerce addresses, extra keys, login sessions.
	 */
	private function usermeta() {
		$map = array(
			'first_name'          => 'first_name',
			'last_name'           => 'last_name',
			'nickname'            => 'name',
			'description'         => 'blank',
			'billing_first_name'  => 'first_name',
			'billing_last_name'   => 'last_name',
			'billing_company'     => 'blank',
			'billing_address_1'   => 'address',
			'billing_address_2'   => 'blank',
			'billing_city'        => 'city',
			'billing_postcode'    => 'postcode',
			'billing_email'       => 'email',
			'billing_phone'       => 'phone',
			'shipping_first_name' => 'first_name',
			'shipping_last_name'  => 'last_name',
			'shipping_company'    => 'blank',
			'shipping_address_1'  => 'address',
			'shipping_address_2'  => 'blank',
			'shipping_city'       => 'city',
			'shipping_postcode'   => 'postcode',
			'shipping_phone'      => 'phone',
		);

		/**
		 * Filter the user meta keys to anonymise, as meta_key => field type.
		 *
		 * @param array $map Map.
		 */
		$map = (array) apply_filters( 'safe_clone_kit_usermeta_rules', array_merge( $map, (array) Settings::get( 'extra_usermeta' ) ) );

		foreach ( $this->group_by_type( $map ) as $type => $keys ) {
			$sql = 'UPDATE %i SET meta_value = ' . $this->expr( $type, 'user_id', 'user', 'meta_value' ) . '
				WHERE meta_key IN (' . $this->str_placeholders( $keys ) . ')
				AND user_id NOT IN (' . $this->int_placeholders( $this->keep ) . ')';
			$this->record( 'usermeta', $this->db->query( $this->db->prepare( $sql, array_merge( array( $this->db->usermeta ), $keys, $this->keep ) ) ) );
		}

		$sql = "DELETE FROM %i WHERE meta_key = 'session_tokens' AND user_id NOT IN (" . $this->int_placeholders( $this->keep ) . ')';
		$this->record( 'login sessions', $this->db->query( $this->db->prepare( $sql, array_merge( array( $this->db->usermeta ), $this->keep ) ) ) );
	}

	/**
	 * Comments and reviews (order notes are handled separately).
	 */
	private function comments() {
		$sql = "UPDATE %i SET
				comment_author = CONCAT('Commenter ', comment_ID),
				comment_author_email = IF(comment_author_email = '', '', CONCAT('commenter', comment_ID, '@example.invalid')),
				comment_author_url = '',
				comment_author_IP = '127.0.0.1',
				comment_agent = ''
			WHERE comment_type <> 'order_note'
			AND user_id NOT IN (" . $this->int_placeholders( $this->keep ) . ')';
		$this->record( 'comments', $this->db->query( $this->db->prepare( $sql, array_merge( array( $this->db->comments ), $this->keep ) ) ) );
	}

	/**
	 * WooCommerce order notes often quote customer details.
	 */
	private function order_notes() {
		$sql = "UPDATE %i SET
				comment_content = '[order note removed by Safe Clone Kit]',
				comment_author_email = '',
				comment_author_IP = '127.0.0.1'
			WHERE comment_type = 'order_note'
			AND comment_post_ID NOT IN (" . $this->int_placeholders( $this->kept_orders ) . ')';
		$this->record( 'order notes', $this->db->query( $this->db->prepare( $sql, array_merge( array( $this->db->comments ), $this->kept_orders ) ) ) );
	}

	/**
	 * Order meta keys to anonymise, shared by HPOS and post storage.
	 *
	 * HPOS keeps order addresses in their own table, but it still writes the
	 * searchable address indexes and refund reasons to its meta table.
	 *
	 * @return array<string,string> Meta key => field type.
	 */
	private function ordermeta_rules() {
		$map = array(
			'_billing_first_name'     => 'first_name',
			'_billing_last_name'      => 'last_name',
			'_billing_company'        => 'blank',
			'_billing_address_1'      => 'address',
			'_billing_address_2'      => 'blank',
			'_billing_city'           => 'city',
			'_billing_postcode'       => 'postcode',
			'_billing_email'          => 'email',
			'_billing_phone'          => 'phone',
			'_billing_address_index'  => 'blank',
			'_shipping_first_name'    => 'first_name',
			'_shipping_last_name'     => 'last_name',
			'_shipping_company'       => 'blank',
			'_shipping_address_1'     => 'address',
			'_shipping_address_2'     => 'blank',
			'_shipping_city'          => 'city',
			'_shipping_postcode'      => 'postcode',
			'_shipping_phone'         => 'phone',
			'_shipping_address_index' => 'blank',
			'_customer_ip_address'    => 'ip',
			'_customer_user_agent'    => 'blank',
			'_refund_reason'          => 'redact',
		);

		/**
		 * Filter the order meta keys to anonymise, as meta_key => field type.
		 *
		 * @param array $map Map.
		 */
		return (array) apply_filters( 'safe_clone_kit_ordermeta_rules', array_merge( $map, (array) Settings::get( 'extra_ordermeta' ) ) );
	}

	/**
	 * WooCommerce HPOS tables.
	 */
	private function hpos_orders() {
		$orders = $this->db->prefix . 'wc_orders';
		if ( ! Settings::table_exists( $orders ) ) {
			return;
		}
		$not_in = $this->int_placeholders( $this->kept_orders );

		$sql = 'UPDATE %i SET
				billing_email = ' . $this->expr( 'email', 'id', 'order', 'billing_email' ) . ',
				ip_address = ' . $this->expr( 'ip', '', '', 'ip_address' ) . ",
				user_agent = '',
				customer_note = ''
			WHERE id NOT IN ({$not_in})";
		$this->record( 'orders (HPOS)', $this->db->query( $this->db->prepare( $sql, array_merge( array( $orders ), $this->kept_orders ) ) ) );

		$addresses = $this->db->prefix . 'wc_order_addresses';
		if ( Settings::table_exists( $addresses ) ) {
			$sql = 'UPDATE %i SET
					first_name = ' . $this->expr( 'first_name', 'order_id', '', 'first_name' ) . ',
					last_name = ' . $this->expr( 'last_name', 'order_id', '', 'last_name' ) . ",
					company = '',
					address_1 = " . $this->expr( 'address', 'order_id', '', 'address_1' ) . ",
					address_2 = '',
					city = " . $this->expr( 'city', 'order_id', '', 'city' ) . ',
					postcode = ' . $this->expr( 'postcode', 'order_id', '', 'postcode' ) . ',
					email = ' . $this->expr( 'email', 'order_id', 'order', 'email' ) . ',
					phone = ' . $this->expr( 'phone', 'order_id', '', 'phone' ) . "
				WHERE order_id NOT IN ({$not_in})";
			$this->record( 'order addresses (HPOS)', $this->db->query( $this->db->prepare( $sql, array_merge( array( $addresses ), $this->kept_orders ) ) ) );
		}

		$meta = $this->db->prefix . 'wc_orders_meta';
		if ( Settings::table_exists( $meta ) ) {
			foreach ( $this->group_by_type( $this->ordermeta_rules() ) as $type => $keys ) {
				$sql = 'UPDATE %i SET meta_value = ' . $this->expr( $type, 'order_id', 'order', 'meta_value' ) . '
					WHERE meta_key IN (' . $this->str_placeholders( $keys ) . ")
					AND order_id NOT IN ({$not_in})";
				$this->record( 'order meta (HPOS)', $this->db->query( $this->db->prepare( $sql, array_merge( array( $meta ), $keys, $this->kept_orders ) ) ) );
			}
		}
	}

	/**
	 * WooCommerce orders stored as posts (legacy storage, or sync copies).
	 */
	private function legacy_orders() {
		$map    = $this->ordermeta_rules();
		$types  = array( 'shop_order', 'shop_order_refund', 'shop_subscription', 'shop_order_placehold' );
		$not_in = $this->int_placeholders( $this->kept_orders );

		foreach ( $this->group_by_type( $map ) as $type => $keys ) {
			$sql  = 'UPDATE %i AS pm INNER JOIN %i AS p ON p.ID = pm.post_id
				SET pm.meta_value = ' . $this->expr( $type, 'pm.post_id', 'order', 'pm.meta_value' ) . '
				WHERE p.post_type IN (' . $this->str_placeholders( $types ) . ')
				AND pm.meta_key IN (' . $this->str_placeholders( $keys ) . ")
				AND pm.post_id NOT IN ({$not_in})";
			$args = array_merge( array( $this->db->postmeta, $this->db->posts ), $types, $keys, $this->kept_orders );
			$this->record( 'orders (posts)', $this->db->query( $this->db->prepare( $sql, $args ) ) );
		}

		$sql = "UPDATE %i SET post_excerpt = '' WHERE post_type IN (" . $this->str_placeholders( $types ) . ") AND post_excerpt <> '' AND ID NOT IN ({$not_in})";
		$this->record( 'order customer notes (posts)', $this->db->query( $this->db->prepare( $sql, array_merge( array( $this->db->posts ), $types, $this->kept_orders ) ) ) );
	}

	/**
	 * WooCommerce analytics customer table.
	 */
	private function customer_lookup() {
		$table = $this->db->prefix . 'wc_customer_lookup';
		if ( ! Settings::table_exists( $table ) ) {
			return;
		}
		$sql = "UPDATE %i SET
				username = IF(username = '', '', CONCAT('user', customer_id)),
				first_name = 'Test',
				last_name = CONCAT('Customer ', customer_id),
				email = " . $this->expr( 'email', 'customer_id', 'customer', 'email' ) . ',
				city = ' . $this->expr( 'city', 'customer_id', '', 'city' ) . ',
				postcode = ' . $this->expr( 'postcode', 'customer_id', '', 'postcode' ) . '
			WHERE user_id IS NULL OR user_id NOT IN (' . $this->int_placeholders( $this->keep ) . ')';
		$this->record( 'customer lookup', $this->db->query( $this->db->prepare( $sql, array_merge( array( $table ), $this->keep ) ) ) );
	}

	/**
	 * WooCommerce sessions hold carts and checkout details.
	 */
	private function sessions() {
		$table = $this->db->prefix . 'woocommerce_sessions';
		if ( ! Settings::table_exists( $table ) ) {
			return;
		}
		$keys = array_map( 'strval', $this->keep );
		$sql  = 'DELETE FROM %i WHERE session_key NOT IN (' . $this->str_placeholders( $keys ) . ')';
		$this->record( 'shop sessions', $this->db->query( $this->db->prepare( $sql, array_merge( array( $table ), $keys ) ) ) );
	}

	/**
	 * WooCommerce download permissions hold the buyer's email. The fake value
	 * matches the one given to the order's billing email.
	 */
	private function download_permissions() {
		$table = $this->db->prefix . 'woocommerce_downloadable_product_permissions';
		if ( ! Settings::table_exists( $table ) ) {
			return;
		}
		$sql = 'UPDATE %i SET user_email = ' . $this->expr( 'email', 'order_id', 'order', 'user_email' ) . '
			WHERE order_id NOT IN (' . $this->int_placeholders( $this->kept_orders ) . ')
			AND (user_id IS NULL OR user_id NOT IN (' . $this->int_placeholders( $this->keep ) . '))';
		$this->record( 'download permissions', $this->db->query( $this->db->prepare( $sql, array_merge( array( $table ), $this->kept_orders, $this->keep ) ) ) );
	}

	/**
	 * This plugin's own mail log holds real recipients and subjects.
	 */
	private function mail_log() {
		$log = get_option( Logger::MAIL_OPTION, array() );
		delete_option( Logger::MAIL_OPTION );
		$this->record( 'mail log', is_array( $log ) ? count( $log ) : 0 );
	}

	/**
	 * WooCommerce download log IP addresses.
	 */
	private function download_log() {
		$table = $this->db->prefix . 'wc_download_log';
		if ( ! Settings::table_exists( $table ) || ! Settings::column_exists( $table, 'user_ip_address' ) ) {
			return;
		}
		$sql = "UPDATE %i SET user_ip_address = '127.0.0.1' WHERE user_ip_address IS NOT NULL AND user_ip_address <> ''";
		$this->record( 'download log', $this->db->query( $this->db->prepare( $sql, $table ) ) );
	}

	/**
	 * Admin-defined table.column rules, re-checked against the schema.
	 */
	private function custom_rules() {
		foreach ( (array) Settings::get( 'custom_rules' ) as $rule ) {
			if ( empty( $rule['table'] ) || empty( $rule['column'] ) || empty( $rule['type'] ) ) {
				continue;
			}
			$table  = (string) $rule['table'];
			$column = (string) $rule['column'];
			$user   = empty( $rule['user_column'] ) ? '' : (string) $rule['user_column'];
			$label  = 'rule ' . $table . '.' . $column;

			if ( ! in_array( $rule['type'], Settings::field_types(), true )
				|| ! Settings::table_exists( $table )
				|| ! Settings::column_exists( $table, $column )
				|| ( '' !== $user && ! Settings::column_exists( $table, $user ) ) ) {
				$this->report[ $label ] = 'skipped: table or column not found';
				continue;
			}

			// Identifiers are now known to exist, so they are safe to quote.
			$col_sql = '`' . str_replace( '`', '', $column ) . '`';
			$sql     = 'UPDATE %i SET %i = ' . $this->expr( $rule['type'], '', 'anon-', $col_sql );
			$args    = array( $table, $column );
			if ( '' !== $user ) {
				$sql .= ' WHERE %i IS NULL OR %i NOT IN (' . $this->int_placeholders( $this->keep ) . ')';
				$args = array_merge( $args, array( $user, $user ), $this->keep );
			}
			$this->record( $label, $this->db->query( $this->db->prepare( $sql, $args ) ) );
		}
	}
}
