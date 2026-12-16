<?php
/**
 * Small capped logs of what was stopped.
 *
 * @package SafeCloneKit
 */

namespace SafeCloneKit;

defined( 'ABSPATH' ) || exit;

/**
 * Logger. Logs are stored in non-autoloaded options and capped.
 */
class Logger {

	const MAIL_OPTION = 'safe_clone_kit_mail_log';
	const HTTP_OPTION = 'safe_clone_kit_http_log';
	const MAX         = 50;

	/**
	 * Log a mail decision.
	 *
	 * @param string[] $recipients Recipients.
	 * @param string   $subject    Subject.
	 * @param string   $outcome    Outcome code: blocked, redirected, allowed, stopped.
	 * @param string   $detail     Optional detail.
	 */
	public static function mail( array $recipients, $subject, $outcome, $detail = '' ) {
		$log = get_option( self::MAIL_OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				'time'    => time(),
				'to'      => implode( ', ', array_slice( $recipients, 0, 5 ) ) . ( count( $recipients ) > 5 ? ' (+' . ( count( $recipients ) - 5 ) . ')' : '' ),
				'subject' => mb_substr( wp_strip_all_tags( (string) $subject ), 0, 150 ),
				'outcome' => sanitize_key( $outcome ),
				'detail'  => mb_substr( (string) $detail, 0, 150 ),
			)
		);
		update_option( self::MAIL_OPTION, array_slice( $log, 0, self::MAX ), false );
	}

	/**
	 * Log a blocked outbound request.
	 *
	 * @param string $host Host.
	 */
	public static function http( $host ) {
		$log  = get_option( self::HTTP_OPTION, array() );
		$log  = is_array( $log ) ? $log : array();
		$host = substr( strtolower( (string) $host ), 0, 255 );
		if ( ! isset( $log[ $host ] ) ) {
			$log[ $host ] = array(
				'count' => 0,
				'last'  => 0,
			);
		}
		++$log[ $host ]['count'];
		$log[ $host ]['last'] = time();
		uasort(
			$log,
			static function ( $a, $b ) {
				return $b['last'] - $a['last'];
			}
		);
		update_option( self::HTTP_OPTION, array_slice( $log, 0, self::MAX, true ), false );
	}

	/**
	 * Clear both logs.
	 */
	public static function clear() {
		delete_option( self::MAIL_OPTION );
		delete_option( self::HTTP_OPTION );
	}
}
