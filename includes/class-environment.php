<?php
/**
 * Works out whether this site is the live site or a copy of it.
 *
 * @package SafeCloneKit
 */

namespace SafeCloneKit;

defined( 'ABSPATH' ) || exit;

/**
 * Clone detection.
 *
 * The live address is stored only as a hash. A search and replace run during
 * a migration therefore cannot rewrite it, so a copy at a new address always
 * sees a mismatch and switches itself into clone mode.
 */
class Environment {

	const OPTION_ORIGIN    = 'safe_clone_kit_origin';
	const OPTION_COPY_FLAG = 'safe_clone_kit_copy_flag';

	/**
	 * Cached status for this request.
	 *
	 * @var array|null
	 */
	private static $status = null;

	/**
	 * Normalise a URL to host, port and path, without scheme or a leading www.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function normalize_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( empty( $parts['host'] ) ) {
			return '';
		}
		$host = self::normalize_host( $parts['host'] );
		$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$path = isset( $parts['path'] ) ? untrailingslashit( strtolower( $parts['path'] ) ) : '';
		return $host . $port . $path;
	}

	/**
	 * Normalise a host name.
	 *
	 * @param string $host Host.
	 * @return string
	 */
	public static function normalize_host( $host ) {
		$host = strtolower( trim( (string) $host, " \t\n\r\0\x0B[]" ) );
		return (string) preg_replace( '/^www\./', '', $host );
	}

	/**
	 * Hash a normalised value.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function fingerprint( $value ) {
		return hash( 'sha256', 'safe-clone-kit|' . $value );
	}

	/**
	 * Hash of the current home URL.
	 *
	 * @return string
	 */
	public static function current_url_hash() {
		return self::fingerprint( self::normalize_url( home_url() ) );
	}

	/**
	 * Host of the current home URL.
	 *
	 * @return string
	 */
	public static function current_host() {
		return self::normalize_host( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Stored origin record, or null when none has been recorded.
	 *
	 * @return array|null
	 */
	public static function get_origin() {
		$origin = get_option( self::OPTION_ORIGIN );
		return ( is_array( $origin ) && ! empty( $origin['url'] ) ) ? $origin : null;
	}

	/**
	 * Record the current address as the live site.
	 */
	public static function record_origin() {
		update_option(
			self::OPTION_ORIGIN,
			array(
				'url'      => self::current_url_hash(),
				'host'     => self::fingerprint( self::current_host() ),
				'recorded' => time(),
			),
			false
		);
		delete_option( self::OPTION_COPY_FLAG );
		self::$status = null;
	}

	/**
	 * Mark the current address as a copy. The flag only applies at this address.
	 */
	public static function mark_copy() {
		update_option( self::OPTION_COPY_FLAG, self::current_url_hash(), false );
		self::$status = null;
	}

	/**
	 * Activation: record the live address unless the site already looks like a copy.
	 */
	public static function on_activation() {
		if ( null === self::get_origin() && ! self::env_says_clone() ) {
			self::record_origin();
		}
	}

	/**
	 * Whether WP_ENVIRONMENT_TYPE marks this as a non-production site.
	 *
	 * @return bool
	 */
	public static function env_says_clone() {
		return in_array( wp_get_environment_type(), array( 'local', 'development', 'staging' ), true );
	}

	/**
	 * Whether WP_ENVIRONMENT_TYPE is explicitly set to production.
	 *
	 * @return bool
	 */
	public static function explicitly_production() {
		return defined( 'WP_ENVIRONMENT_TYPE' ) && 'production' === WP_ENVIRONMENT_TYPE;
	}

	/**
	 * Whether a host is the recorded live host.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function is_origin_host( $host ) {
		$origin = self::get_origin();
		if ( null === $origin || empty( $origin['host'] ) ) {
			return false;
		}
		$host = self::normalize_host( $host );
		if ( $host === self::current_host() ) {
			return false;
		}
		return hash_equals( (string) $origin['host'], self::fingerprint( $host ) );
	}

	/**
	 * Full status: clone flag plus a reason code.
	 *
	 * @return array{clone: bool, reason: string}
	 */
	public static function status() {
		if ( null !== self::$status ) {
			return self::$status;
		}

		$clone  = false;
		$reason = 'live';

		if ( defined( 'SAFE_CLONE_KIT_DISABLE' ) && SAFE_CLONE_KIT_DISABLE ) {
			$reason = 'disabled';
		} elseif ( defined( 'SAFE_CLONE_KIT_MODE' ) && 'clone' === SAFE_CLONE_KIT_MODE ) {
			$clone  = true;
			$reason = 'constant_clone';
		} elseif ( defined( 'SAFE_CLONE_KIT_MODE' ) && 'production' === SAFE_CLONE_KIT_MODE ) {
			$reason = 'constant_production';
		} elseif ( hash_equals( self::current_url_hash(), (string) get_option( self::OPTION_COPY_FLAG, '' ) ) ) {
			$clone  = true;
			$reason = 'marked_copy';
		} elseif ( self::env_says_clone() ) {
			$clone  = true;
			$reason = 'environment';
		} else {
			$origin = self::get_origin();
			if ( null === $origin ) {
				$reason = 'no_origin';
			} elseif ( ! hash_equals( (string) $origin['url'], self::current_url_hash() ) ) {
				$clone  = true;
				$reason = 'address_changed';
			}
		}

		self::$status = array(
			'clone'  => $clone,
			'reason' => $reason,
		);
		return self::$status;
	}

	/**
	 * Whether clone mode is on.
	 *
	 * @return bool
	 */
	public static function is_clone() {
		$status = self::status();
		return $status['clone'];
	}

	/**
	 * Human readable explanation for a reason code.
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function reason_label( $reason ) {
		switch ( $reason ) {
			case 'disabled':
				return __( 'All protection is switched off by the SAFE_CLONE_KIT_DISABLE constant.', 'safe-clone-kit' );
			case 'constant_clone':
				return __( 'Clone mode is forced on by the SAFE_CLONE_KIT_MODE constant.', 'safe-clone-kit' );
			case 'constant_production':
				return __( 'Clone mode is forced off by the SAFE_CLONE_KIT_MODE constant.', 'safe-clone-kit' );
			case 'marked_copy':
				return __( 'This address was marked as a copy.', 'safe-clone-kit' );
			case 'environment':
				/* translators: %s: environment type, for example local. */
				return sprintf( __( 'WP_ENVIRONMENT_TYPE is set to "%s".', 'safe-clone-kit' ), wp_get_environment_type() );
			case 'address_changed':
				return __( 'The site address is different from the recorded live address.', 'safe-clone-kit' );
			case 'no_origin':
				return __( 'No live address has been recorded yet, so this site is treated as live.', 'safe-clone-kit' );
			default:
				return __( 'This is the recorded live address.', 'safe-clone-kit' );
		}
	}
}
