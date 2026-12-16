<?php
/**
 * Admin screen: Tools > Safe Clone Kit.
 *
 * @package SafeCloneKit
 */

namespace SafeCloneKit;

defined( 'ABSPATH' ) || exit;

/**
 * Admin.
 */
class Admin {

	const SLUG       = 'safe-clone-kit';
	const CAPABILITY = 'manage_options';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'admin_notices', array( $this, 'global_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SAFE_CLONE_KIT_FILE ), array( $this, 'action_links' ) );

		foreach ( array( 'mark_live', 'mark_copy', 'anonymize', 'clear_logs', 'clear_secrets', 'install_mu', 'remove_mu' ) as $action ) {
			add_action( 'admin_post_safe_clone_kit_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * Menu item.
	 */
	public function menu() {
		add_management_page(
			__( 'Safe Clone Kit', 'safe-clone-kit' ),
			__( 'Safe Clone Kit', 'safe-clone-kit' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Settings registration.
	 */
	public function register_setting() {
		register_setting(
			'safe_clone_kit',
			Settings::OPTION,
			array(
				'type'         => 'array',
				'default'      => Settings::defaults(),
				'show_in_rest' => false,
			)
		);
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( $this->url() ) . '">' . esc_html__( 'Status', 'safe-clone-kit' ) . '</a>' );
		return $links;
	}

	/**
	 * Page assets.
	 *
	 * @param string $hook Screen hook.
	 */
	public function assets( $hook ) {
		if ( 'tools_page_' . self::SLUG === $hook ) {
			wp_enqueue_style( 'safe-clone-kit-admin', SAFE_CLONE_KIT_URL . 'assets/admin.css', array(), SAFE_CLONE_KIT_VERSION );
		}
	}

	/**
	 * Page URL.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Extra query args.
	 * @return string
	 */
	private function url( $tab = 'status', array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => $tab ), $args ), admin_url( 'tools.php' ) );
	}

	/**
	 * Notice shown on every admin screen.
	 */
	public function global_notice() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && 'tools_page_' . self::SLUG === $screen->id ) {
			return;
		}
		$status = Environment::status();
		if ( $status['clone'] ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
				esc_html__( 'Clone mode is on.', 'safe-clone-kit' ),
				esc_html__( 'Emails, scheduled jobs, online payments, webhooks and outbound API calls are blocked on this copy.', 'safe-clone-kit' ),
				esc_url( $this->url() ),
				esc_html__( 'Details', 'safe-clone-kit' )
			);
		} elseif ( 'no_origin' === $status['reason'] ) {
			printf(
				'<div class="notice notice-info"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'Safe Clone Kit has not recorded this site\'s live address yet, so copies cannot be detected automatically.', 'safe-clone-kit' ),
				esc_url( $this->url() ),
				esc_html__( 'Set it up', 'safe-clone-kit' )
			);
		}
	}

	/* ------------------------------------------------------------------ */
	/* Rendering                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Render the page.
	 */
	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$tabs = array(
			'status'    => __( 'Status', 'safe-clone-kit' ),
			'settings'  => __( 'Settings', 'safe-clone-kit' ),
			'anonymise' => __( 'Anonymise', 'safe-clone-kit' ),
			'secrets'   => __( 'Secrets', 'safe-clone-kit' ),
			'logs'      => __( 'Logs', 'safe-clone-kit' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab switch.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'status';
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'status';
		}

		echo '<div class="wrap safe-clone-kit">';
		echo '<h1>' . esc_html__( 'Safe Clone Kit', 'safe-clone-kit' ) . '</h1>';
		$this->render_result_notice();
		settings_errors();

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
				esc_url( $this->url( $key ) ),
				$key === $tab ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		call_user_func( array( $this, 'render_' . $tab ) );
		echo '</div>';
	}

	/**
	 * Notice after an action.
	 */
	private function render_result_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display of a result code.
		if ( empty( $_GET['sck_result'] ) ) {
			return;
		}
		$code = sanitize_key( wp_unslash( $_GET['sck_result'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$messages = array(
			'marked_live'    => array( 'success', __( 'This address is now recorded as the live site.', 'safe-clone-kit' ) ),
			'marked_copy'    => array( 'success', __( 'This address is now marked as a copy. Clone mode is on.', 'safe-clone-kit' ) ),
			'anonymized'     => array( 'success', __( 'Anonymising finished.', 'safe-clone-kit' ) ),
			'logs_cleared'   => array( 'success', __( 'Logs cleared.', 'safe-clone-kit' ) ),
			'secrets'        => array( 'success', __( 'Secrets cleared.', 'safe-clone-kit' ) ),
			'mu_installed'   => array( 'success', __( 'Must-use loader installed.', 'safe-clone-kit' ) ),
			'mu_removed'     => array( 'success', __( 'Must-use loader removed.', 'safe-clone-kit' ) ),
			'need_confirm'   => array( 'error', __( 'Nothing was changed: please confirm first.', 'safe-clone-kit' ) ),
			'error'          => array( 'error', __( 'Something went wrong.', 'safe-clone-kit' ) ),
		);
		if ( ! isset( $messages[ $code ] ) ) {
			return;
		}

		$detail = get_transient( 'safe_clone_kit_result_' . get_current_user_id() );
		delete_transient( 'safe_clone_kit_result_' . get_current_user_id() );

		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p>', esc_attr( $messages[ $code ][0] ), esc_html( $messages[ $code ][1] ) );
		if ( is_string( $detail ) && '' !== $detail ) {
			echo '<p>' . esc_html( $detail ) . '</p>';
		} elseif ( is_array( $detail ) && $detail ) {
			echo '<table class="widefat striped safe-clone-kit-report"><tbody>';
			foreach ( $detail as $step => $rows ) {
				echo '<tr><td>' . esc_html( (string) $step ) . '</td><td>' . esc_html( (string) $rows ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	/**
	 * Small helper for an admin-post form.
	 *
	 * @param string $action Action suffix.
	 */
	private function form_open( $action ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( 'safe_clone_kit_' . $action ) . '">';
		wp_nonce_field( 'safe_clone_kit_' . $action );
	}

	/**
	 * Status tab.
	 */
	private function render_status() {
		$status = Environment::status();
		$clone  = $status['clone'];
		$redir  = Settings::get( 'mail_redirect_to' );

		echo '<div class="safe-clone-kit-mode ' . ( $clone ? 'is-clone' : 'is-live' ) . '">';
		echo '<p class="safe-clone-kit-mode-title">' . ( $clone ? esc_html__( 'Clone mode is ON', 'safe-clone-kit' ) : esc_html__( 'Live mode: protections are idle', 'safe-clone-kit' ) ) . '</p>';
		echo '<p>' . esc_html( Environment::reason_label( $status['reason'] ) ) . '</p>';
		echo '</div>';

		$on  = '<span class="safe-clone-kit-pill is-on">' . esc_html__( 'Blocking', 'safe-clone-kit' ) . '</span>';
		$off = '<span class="safe-clone-kit-pill is-off">' . esc_html__( 'Idle', 'safe-clone-kit' ) . '</span>';

		$mail_detail = 'redirect' === Settings::get( 'mail_mode' ) && is_email( $redir )
			/* translators: %s: email address. */
			? sprintf( __( 'Redirected to %s.', 'safe-clone-kit' ), $redir )
			: __( 'Dropped and logged; the sending code is told it succeeded.', 'safe-clone-kit' );

		$rows = array(
			array( __( 'Email', 'safe-clone-kit' ), $clone, $mail_detail ),
			array( __( 'WP-Cron', 'safe-clone-kit' ), $clone, __( 'No events run. They stay scheduled.', 'safe-clone-kit' ) ),
			array( __( 'Action Scheduler', 'safe-clone-kit' ), $clone, __( 'Queue runner stopped (WooCommerce renewals, follow-ups, syncs).', 'safe-clone-kit' ) ),
			array( __( 'Outbound HTTP', 'safe-clone-kit' ), $clone && 'block' === Settings::get( 'http_mode' ), __( 'Calls through the WordPress HTTP API to hosts not on the allow list are refused. Calls to the live site are always refused.', 'safe-clone-kit' ) ),
			array( __( 'Payments', 'safe-clone-kit' ), $clone, __( 'Only these gateways show at checkout: ', 'safe-clone-kit' ) . implode( ', ', (array) Settings::get( 'allowed_gateways' ) ) ),
			array( __( 'WooCommerce webhooks', 'safe-clone-kit' ), $clone, __( 'Not delivered.', 'safe-clone-kit' ) ),
			array( __( 'Search engines', 'safe-clone-kit' ), $clone, __( 'noindex meta tag and X-Robots-Tag header.', 'safe-clone-kit' ) ),
		);

		echo '<h2>' . esc_html__( 'Protections', 'safe-clone-kit' ) . '</h2>';
		echo '<table class="widefat striped"><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><th scope="row">' . esc_html( $row[0] ) . '</th><td>' . ( $row[1] ? $on : $off ) . '</td><td>' . esc_html( $row[2] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $on and $off are escaped above.
		}
		echo '</tbody></table>';

		// Warnings about things the plugin cannot stop.
		$warnings = array();
		if ( function_exists( 'wp_mail' ) ) {
			$reflection = new \ReflectionFunction( 'wp_mail' );
			$file       = wp_normalize_path( (string) $reflection->getFileName() );
			if ( false === strpos( $file, 'wp-includes/pluggable.php' ) ) {
				/* translators: %s: file path. */
				$warnings[] = sprintf( __( 'Another plugin replaces wp_mail() (%s). Mail sent through it may skip the filters; the PHPMailer backstop still applies if it uses PHPMailer.', 'safe-clone-kit' ), $file );
			}
		}
		$warnings[] = __( 'Plugins that call services with their own SDK or raw cURL bypass the WordPress HTTP API. Clear or swap their API keys on the Secrets tab.', 'safe-clone-kit' );
		$warnings[] = __( 'Server cron jobs, and commands such as "wp cron event run", are outside WordPress and are not stopped.', 'safe-clone-kit' );

		echo '<h2>' . esc_html__( 'What this cannot stop', 'safe-clone-kit' ) . '</h2><ul class="ul-disc">';
		foreach ( $warnings as $warning ) {
			echo '<li>' . esc_html( $warning ) . '</li>';
		}
		echo '</ul>';

		echo '<h2>' . esc_html__( 'Site identity', 'safe-clone-kit' ) . '</h2>';
		echo '<div class="safe-clone-kit-actions">';
		if ( ! $clone ) {
			$this->form_open( 'mark_copy' );
			echo '<p>' . esc_html__( 'Use this if this site is a copy that was not detected automatically.', 'safe-clone-kit' ) . '</p>';
			submit_button( __( 'This is a copy: turn clone mode on', 'safe-clone-kit' ), 'primary', 'submit', false );
			echo '</form>';
		}
		$this->form_open( 'mark_live' );
		echo '<p>' . esc_html__( 'Records the current address as the live site. Copies at any other address switch to clone mode.', 'safe-clone-kit' ) . '</p>';
		echo '<label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'I confirm this is the real live site', 'safe-clone-kit' ) . '</label><br>';
		submit_button( __( 'This is the live site', 'safe-clone-kit' ), 'secondary', 'submit', false );
		echo '</form>';
		echo '</div>';

		echo '<h2>' . esc_html__( 'Must-use loader', 'safe-clone-kit' ) . '</h2>';
		echo '<p>' . esc_html__( 'Recommended. Keeps the guards running on a copy even if someone deactivates the plugin there.', 'safe-clone-kit' ) . '</p>';
		if ( MU_Loader::is_installed() ) {
			$this->form_open( 'remove_mu' );
			echo '<p><span class="safe-clone-kit-pill is-on">' . esc_html__( 'Installed', 'safe-clone-kit' ) . '</span></p>';
			submit_button( __( 'Remove loader', 'safe-clone-kit' ), 'secondary', 'submit', false );
		} else {
			$this->form_open( 'install_mu' );
			submit_button( __( 'Install loader', 'safe-clone-kit' ), 'secondary', 'submit', false );
		}
		echo '</form>';
	}

	/**
	 * Settings tab.
	 */
	private function render_settings() {
		$s = Settings::get();
		echo '<form method="post" action="options.php">';
		settings_fields( 'safe_clone_kit' );
		$name = Settings::OPTION;

		echo '<p>' . esc_html__( 'Save these on the live site too. Every copy inherits them.', 'safe-clone-kit' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';

		// Mail.
		echo '<tr><th scope="row">' . esc_html__( 'Email on copies', 'safe-clone-kit' ) . '</th><td>';
		printf( '<label><input type="radio" name="%1$s[mail_mode]" value="block" %2$s> %3$s</label><br>', esc_attr( $name ), checked( 'block', $s['mail_mode'], false ), esc_html__( 'Block and log', 'safe-clone-kit' ) );
		printf( '<label><input type="radio" name="%1$s[mail_mode]" value="redirect" %2$s> %3$s</label><br>', esc_attr( $name ), checked( 'redirect', $s['mail_mode'], false ), esc_html__( 'Send everything to one test inbox:', 'safe-clone-kit' ) );
		printf( '<input type="email" class="regular-text" name="%1$s[mail_redirect_to]" value="%2$s" placeholder="qa@yourcompany.example">', esc_attr( $name ), esc_attr( $s['mail_redirect_to'] ) );
		echo '</td></tr>';

		$this->textarea_row( __( 'Always deliver to these domains', 'safe-clone-kit' ), 'mail_allowed_domains', implode( "\n", $s['mail_allowed_domains'] ), __( 'One per line, for example yourcompany.co.uk. Mail where every recipient is in these domains is delivered with a [CLONE] subject prefix.', 'safe-clone-kit' ) );

		// HTTP.
		echo '<tr><th scope="row">' . esc_html__( 'Outbound HTTP', 'safe-clone-kit' ) . '</th><td><select name="' . esc_attr( $name ) . '[http_mode]">';
		printf( '<option value="block" %1$s>%2$s</option>', selected( 'block', $s['http_mode'], false ), esc_html__( 'Block hosts not on the allow list', 'safe-clone-kit' ) );
		printf( '<option value="off" %1$s>%2$s</option>', selected( 'off', $s['http_mode'], false ), esc_html__( 'Do not block', 'safe-clone-kit' ) );
		echo '</select></td></tr>';
		$this->textarea_row( __( 'Allowed hosts', 'safe-clone-kit' ), 'http_allowed_hosts', implode( "\n", $s['http_allowed_hosts'] ), __( 'One per line. Use *.example.com for subdomains. Add sandbox API hosts here. localhost and .local, .test, .ddev.site and .lndo.site addresses are always allowed.', 'safe-clone-kit' ) );

		// Payments.
		echo '<tr><th scope="row"><label for="sck-gateways">' . esc_html__( 'Gateways allowed on copies', 'safe-clone-kit' ) . '</label></th><td>';
		printf( '<input id="sck-gateways" type="text" class="regular-text" name="%1$s[allowed_gateways]" value="%2$s">', esc_attr( $name ), esc_attr( implode( ', ', $s['allowed_gateways'] ) ) );
		echo '<p class="description">' . esc_html__( 'WooCommerce gateway IDs, comma separated. Default: bacs, cheque, cod.', 'safe-clone-kit' ) . '</p></td></tr>';

		// Anonymiser.
		echo '<tr><th scope="row"><label for="sck-keep">' . esc_html__( 'User IDs to keep real', 'safe-clone-kit' ) . '</label></th><td>';
		printf( '<input id="sck-keep" type="text" class="regular-text" name="%1$s[keep_user_ids]" value="%2$s">', esc_attr( $name ), esc_attr( implode( ', ', $s['keep_user_ids'] ) ) );
		echo '<p class="description">' . esc_html__( 'Default list for the Anonymise tab. The user running it is always kept.', 'safe-clone-kit' ) . '</p></td></tr>';

		$types = implode( ', ', Settings::field_types() );
		/* translators: %s: list of field types. */
		$type_help = sprintf( __( 'Types: %s.', 'safe-clone-kit' ), $types );

		$this->textarea_row( __( 'Extra user meta to anonymise', 'safe-clone-kit' ), 'extra_usermeta', Settings::meta_rules_to_text( $s['extra_usermeta'] ), __( 'One meta_key:type per line, for example nhs_number:redact or date_of_birth:date.', 'safe-clone-kit' ) . ' ' . $type_help );
		$this->textarea_row( __( 'Extra order meta to anonymise', 'safe-clone-kit' ), 'extra_ordermeta', Settings::meta_rules_to_text( $s['extra_ordermeta'] ), __( 'One meta_key:type per line. Applied to both post-based and HPOS order meta.', 'safe-clone-kit' ) . ' ' . $type_help );
		$this->textarea_row( __( 'Custom table rules', 'safe-clone-kit' ), 'custom_rules', Settings::custom_rules_to_text( $s['custom_rules'] ), __( 'One table.column:type per line, optionally followed by :user_id_column so kept users are skipped. The table prefix is optional. Example: gf_entry.ip:ip', 'safe-clone-kit' ) . ' ' . $type_help );

		echo '</tbody></table>';
		submit_button();
		echo '</form>';
	}

	/**
	 * Textarea row.
	 *
	 * @param string $label Label.
	 * @param string $key   Setting key.
	 * @param string $value Value.
	 * @param string $help  Help text.
	 */
	private function textarea_row( $label, $key, $value, $help ) {
		$id = 'sck-' . str_replace( '_', '-', $key );
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><textarea id="%1$s" class="large-text code" rows="4" name="%3$s[%4$s]">%5$s</textarea><p class="description">%6$s</p></td></tr>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( Settings::OPTION ),
			esc_attr( $key ),
			esc_textarea( $value ),
			esc_html( $help )
		);
	}

	/**
	 * Anonymise tab.
	 */
	private function render_anonymise() {
		$can = Anonymizer::can_run();
		echo '<p>' . esc_html__( 'Replaces personal data with obviously fake values: user accounts, user meta, comments, WooCommerce orders (HPOS and post storage), order notes, the analytics customer table, shop sessions and download logs, plus any extra rules from the Settings tab. Passwords of other users are reset and their login sessions removed.', 'safe-clone-kit' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'This cannot be undone. Take a database backup of this copy first.', 'safe-clone-kit' ) . '</strong></p>';

		if ( is_wp_error( $can ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $can->get_error_message() ) . '</p></div>';
			return;
		}

		$keep = array_unique( array_merge( (array) Settings::get( 'keep_user_ids' ), array( get_current_user_id() ) ) );
		$this->form_open( 'anonymize' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="sck-anon-keep">' . esc_html__( 'Keep these user IDs real', 'safe-clone-kit' ) . '</label></th><td>';
		echo '<input id="sck-anon-keep" type="text" class="regular-text" name="keep" value="' . esc_attr( implode( ', ', $keep ) ) . '">';
		echo '<p class="description">' . esc_html__( 'For example the patient whose problem you are reproducing. Their orders, subscriptions and order notes are kept too.', 'safe-clone-kit' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Administrators', 'safe-clone-kit' ) . '</th><td>';
		echo '<label><input type="checkbox" name="include_admins" value="1"> ' . esc_html__( 'Also anonymise other administrator accounts (by default they are kept so your team can still log in)', 'safe-clone-kit' ) . '</label></td></tr>';
		echo '<tr><th scope="row"><label for="sck-anon-confirm">' . esc_html__( 'Type ANONYMISE to confirm', 'safe-clone-kit' ) . '</label></th><td>';
		echo '<input id="sck-anon-confirm" type="text" name="confirm" autocomplete="off" required></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Anonymise this copy', 'safe-clone-kit' ), 'delete' );
		echo '</form>';
	}

	/**
	 * Secrets tab.
	 */
	private function render_secrets() {
		echo '<p>' . esc_html__( 'Options that look like they hold API keys, tokens or passwords. Values are not shown. Clearing blanks only the matching entries and leaves other settings alone.', 'safe-clone-kit' ) . '</p>';
		$found = Secrets::scan();
		if ( empty( $found ) ) {
			echo '<p>' . esc_html__( 'Nothing found.', 'safe-clone-kit' ) . '</p>';
			return;
		}
		$clone = Environment::is_clone();
		$this->form_open( 'clear_secrets' );
		echo '<table class="widefat striped"><thead><tr><td class="check-column"></td><th>' . esc_html__( 'Option', 'safe-clone-kit' ) . '</th><th>' . esc_html__( 'Matching entries', 'safe-clone-kit' ) . '</th></tr></thead><tbody>';
		foreach ( $found as $item ) {
			echo '<tr><th scope="row" class="check-column"><input type="checkbox" name="options[]" value="' . esc_attr( $item['name'] ) . '"' . disabled( ! $clone, true, false ) . '></th>';
			echo '<td><code>' . esc_html( $item['name'] ) . '</code></td><td>' . esc_html( implode( ', ', array_slice( $item['paths'], 0, 8 ) ) ) . ( count( $item['paths'] ) > 8 ? ' ...' : '' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $clone ) {
			submit_button( __( 'Clear secrets in selected options', 'safe-clone-kit' ), 'delete' );
		} else {
			echo '<p>' . esc_html__( 'Secrets can only be cleared in clone mode.', 'safe-clone-kit' ) . '</p>';
		}
		echo '</form>';
	}

	/**
	 * Logs tab.
	 */
	private function render_logs() {
		$mail = get_option( Logger::MAIL_OPTION, array() );
		$http = get_option( Logger::HTTP_OPTION, array() );
		$fmt  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		echo '<h2>' . esc_html__( 'Email', 'safe-clone-kit' ) . '</h2>';
		if ( empty( $mail ) ) {
			echo '<p>' . esc_html__( 'No email has been handled yet.', 'safe-clone-kit' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'When', 'safe-clone-kit' ) . '</th><th>' . esc_html__( 'Outcome', 'safe-clone-kit' ) . '</th><th>' . esc_html__( 'To', 'safe-clone-kit' ) . '</th><th>' . esc_html__( 'Subject', 'safe-clone-kit' ) . '</th></tr></thead><tbody>';
			foreach ( (array) $mail as $entry ) {
				printf(
					'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td></tr>',
					esc_html( wp_date( $fmt, (int) $entry['time'] ) ),
					esc_html( $entry['outcome'] . ( empty( $entry['detail'] ) ? '' : ' (' . $entry['detail'] . ')' ) ),
					esc_html( $entry['to'] ),
					esc_html( $entry['subject'] )
				);
			}
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__( 'Blocked outbound requests', 'safe-clone-kit' ) . '</h2>';
		if ( empty( $http ) ) {
			echo '<p>' . esc_html__( 'Nothing blocked yet.', 'safe-clone-kit' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Host', 'safe-clone-kit' ) . '</th><th>' . esc_html__( 'Times', 'safe-clone-kit' ) . '</th><th>' . esc_html__( 'Last', 'safe-clone-kit' ) . '</th></tr></thead><tbody>';
			foreach ( (array) $http as $host => $entry ) {
				printf( '<tr><td><code>%1$s</code></td><td>%2$d</td><td>%3$s</td></tr>', esc_html( $host ), (int) $entry['count'], esc_html( wp_date( $fmt, (int) $entry['last'] ) ) );
			}
			echo '</tbody></table>';
		}

		$this->form_open( 'clear_logs' );
		submit_button( __( 'Clear logs', 'safe-clone-kit' ), 'secondary' );
		echo '</form>';
	}

	/* ------------------------------------------------------------------ */
	/* Actions                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Check capability and nonce for an action.
	 *
	 * @param string $action Action suffix.
	 */
	private function verify( $action ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'safe-clone-kit' ), 403 );
		}
		check_admin_referer( 'safe_clone_kit_' . $action );
	}

	/**
	 * Redirect back with a result.
	 *
	 * @param string $tab    Tab.
	 * @param string $result Result code.
	 * @param mixed  $detail Detail stored for one display.
	 */
	private function done( $tab, $result, $detail = null ) {
		if ( null !== $detail ) {
			set_transient( 'safe_clone_kit_result_' . get_current_user_id(), $detail, 5 * MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( $this->url( $tab, array( 'sck_result' => $result ) ) );
		exit;
	}

	/**
	 * Mark as live.
	 */
	public function handle_mark_live() {
		$this->verify( 'mark_live' );
		if ( empty( $_POST['confirm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify().
			$this->done( 'status', 'need_confirm' );
		}
		Environment::record_origin();
		$this->done( 'status', 'marked_live' );
	}

	/**
	 * Mark as copy.
	 */
	public function handle_mark_copy() {
		$this->verify( 'mark_copy' );
		Environment::mark_copy();
		$this->done( 'status', 'marked_copy' );
	}

	/**
	 * Anonymise.
	 */
	public function handle_anonymize() {
		$this->verify( 'anonymize' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in verify().
		$confirm = isset( $_POST['confirm'] ) ? strtoupper( trim( sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) ) ) : '';
		$keep    = isset( $_POST['keep'] ) ? Settings::parse_ids( sanitize_text_field( wp_unslash( $_POST['keep'] ) ) ) : array();
		$admins  = empty( $_POST['include_admins'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $confirm, array( 'ANONYMISE', 'ANONYMIZE' ), true ) ) {
			$this->done( 'anonymise', 'need_confirm' );
		}
		$report = ( new Anonymizer() )->run( $keep, $admins );
		if ( is_wp_error( $report ) ) {
			$this->done( 'anonymise', 'error', $report->get_error_message() );
		}
		$this->done( 'anonymise', 'anonymized', $report );
	}

	/**
	 * Clear logs.
	 */
	public function handle_clear_logs() {
		$this->verify( 'clear_logs' );
		Logger::clear();
		$this->done( 'logs', 'logs_cleared' );
	}

	/**
	 * Clear secrets.
	 */
	public function handle_clear_secrets() {
		$this->verify( 'clear_secrets' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify().
		$names  = isset( $_POST['options'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['options'] ) ) : array();
		$result = Secrets::clear( $names );
		if ( is_wp_error( $result ) ) {
			$this->done( 'secrets', 'error', $result->get_error_message() );
		}
		/* translators: %d: number of options. */
		$this->done( 'secrets', 'secrets', sprintf( _n( '%d option changed.', '%d options changed.', $result, 'safe-clone-kit' ), $result ) );
	}

	/**
	 * Install the must-use loader.
	 */
	public function handle_install_mu() {
		$this->verify( 'install_mu' );
		$result = MU_Loader::install();
		if ( is_wp_error( $result ) ) {
			$this->done( 'status', 'error', $result->get_error_message() );
		}
		$this->done( 'status', 'mu_installed' );
	}

	/**
	 * Remove the must-use loader.
	 */
	public function handle_remove_mu() {
		$this->verify( 'remove_mu' );
		if ( ! MU_Loader::uninstall() ) {
			$this->done( 'status', 'error', __( 'Could not remove the loader file.', 'safe-clone-kit' ) );
		}
		$this->done( 'status', 'mu_removed' );
	}
}
