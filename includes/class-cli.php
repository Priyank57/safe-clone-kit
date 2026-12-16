<?php
/**
 * WP-CLI commands.
 *
 * @package SafeCloneKit
 */

namespace SafeCloneKit;

defined( 'ABSPATH' ) || exit;

/**
 * Make copies of a live site safe to work on.
 *
 * ## EXAMPLES
 *
 *     # After importing a live database locally:
 *     wp safe-clone status
 *     wp safe-clone anonymize --keep=123 --yes
 *     wp safe-clone scan-secrets --clear --yes
 */
class CLI {

	/**
	 * Show whether clone mode is on and why.
	 *
	 * ## EXAMPLES
	 *
	 *     wp safe-clone status
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Named args.
	 */
	public function status( $args, $assoc_args ) {
		$status = Environment::status();
		\WP_CLI::log( 'Clone mode:     ' . ( $status['clone'] ? 'ON' : 'off' ) );
		\WP_CLI::log( 'Reason:         ' . Environment::reason_label( $status['reason'] ) );
		\WP_CLI::log( 'Mail:           ' . Settings::get( 'mail_mode' ) . ( 'redirect' === Settings::get( 'mail_mode' ) ? ' to ' . Settings::get( 'mail_redirect_to' ) : '' ) );
		\WP_CLI::log( 'Outbound HTTP:  ' . Settings::get( 'http_mode' ) );
		\WP_CLI::log( 'Gateways kept:  ' . implode( ', ', (array) Settings::get( 'allowed_gateways' ) ) );
		\WP_CLI::log( 'MU loader:      ' . ( MU_Loader::is_installed() ? 'installed' : 'not installed' ) );
	}

	/**
	 * Replace personal data with fake values. Only runs in clone mode.
	 *
	 * ## OPTIONS
	 *
	 * [--keep=<ids>]
	 * : Comma separated user IDs whose data stays real. Defaults to the list in settings.
	 *
	 * [--include-admins]
	 * : Anonymise administrator accounts too. By default they are kept so the team can log in.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp safe-clone anonymize --keep=123 --yes
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Named args.
	 */
	public function anonymize( $args, $assoc_args ) {
		$can = Anonymizer::can_run();
		if ( is_wp_error( $can ) ) {
			\WP_CLI::error( $can->get_error_message() . ' Set WP_ENVIRONMENT_TYPE to local, or run "wp safe-clone mark-copy" on the copy first.' );
		}
		$keep = isset( $assoc_args['keep'] ) ? Settings::parse_ids( $assoc_args['keep'] ) : (array) Settings::get( 'keep_user_ids' );
		\WP_CLI::log( 'Site: ' . home_url() );
		\WP_CLI::log( 'Keeping user IDs: ' . ( $keep ? implode( ', ', $keep ) : '(none)' ) );
		\WP_CLI::confirm( 'Anonymise personal data in this database? This cannot be undone.', $assoc_args );

		$keep_admins = empty( $assoc_args['include-admins'] );
		\WP_CLI::log( 'Administrators: ' . ( $keep_admins ? 'kept' : 'anonymised' ) );
		$report = ( new Anonymizer() )->run( $keep, $keep_admins );
		if ( is_wp_error( $report ) ) {
			\WP_CLI::error( $report->get_error_message() );
		}
		$items = array();
		foreach ( $report as $step => $rows ) {
			$items[] = array(
				'step' => $step,
				'rows' => $rows,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $items, array( 'step', 'rows' ) );
		\WP_CLI::success( 'Anonymised.' );
	}

	/**
	 * Record the current address as the live site.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * @subcommand mark-live
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Named args.
	 */
	public function mark_live( $args, $assoc_args ) {
		\WP_CLI::confirm( 'Record ' . home_url() . ' as the LIVE site? Protections will switch off here.', $assoc_args );
		Environment::record_origin();
		\WP_CLI::success( 'Recorded as the live site.' );
	}

	/**
	 * Mark the current address as a copy, turning clone mode on.
	 *
	 * @subcommand mark-copy
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Named args.
	 */
	public function mark_copy( $args, $assoc_args ) {
		Environment::mark_copy();
		\WP_CLI::success( 'Marked as a copy. Clone mode is on for ' . home_url() . '.' );
	}

	/**
	 * List options that look like they hold secrets, and optionally clear them.
	 *
	 * ## OPTIONS
	 *
	 * [--clear]
	 * : Blank the matching entries (clone mode only).
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * @subcommand scan-secrets
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Named args.
	 */
	public function scan_secrets( $args, $assoc_args ) {
		$found = Secrets::scan();
		if ( empty( $found ) ) {
			\WP_CLI::success( 'Nothing found.' );
			return;
		}
		$items = array();
		foreach ( $found as $item ) {
			$items[] = array(
				'option'  => $item['name'],
				'entries' => implode( ', ', array_slice( $item['paths'], 0, 6 ) ),
			);
		}
		\WP_CLI\Utils\format_items( 'table', $items, array( 'option', 'entries' ) );

		if ( empty( $assoc_args['clear'] ) ) {
			return;
		}
		\WP_CLI::confirm( 'Blank these entries?', $assoc_args );
		$result = Secrets::clear( wp_list_pluck( $found, 'name' ) );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		\WP_CLI::success( $result . ' option(s) changed.' );
	}

	/**
	 * Show the email log.
	 *
	 * @subcommand mail-log
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Named args.
	 */
	public function mail_log( $args, $assoc_args ) {
		$log   = (array) get_option( Logger::MAIL_OPTION, array() );
		$items = array();
		foreach ( $log as $entry ) {
			$items[] = array(
				'when'    => wp_date( 'Y-m-d H:i:s', (int) $entry['time'] ),
				'outcome' => $entry['outcome'],
				'to'      => $entry['to'],
				'subject' => $entry['subject'],
			);
		}
		\WP_CLI\Utils\format_items( 'table', $items, array( 'when', 'outcome', 'to', 'subject' ) );
	}

	/**
	 * Install the must-use loader so guards run even if the plugin is deactivated.
	 *
	 * @subcommand install-mu
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Named args.
	 */
	public function install_mu( $args, $assoc_args ) {
		$result = MU_Loader::install();
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		\WP_CLI::success( 'Installed ' . MU_Loader::path() );
	}
}
