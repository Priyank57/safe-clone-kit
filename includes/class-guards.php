<?php
/**
 * The protections that run on a clone.
 *
 * @package SafeCloneKit
 */

namespace SafeCloneKit;

defined( 'ABSPATH' ) || exit;

/**
 * Guards: mail, scheduled jobs, Action Scheduler, outbound HTTP, WooCommerce
 * payments and webhooks, search engines, and a visible clone badge.
 */
class Guards {

	/**
	 * Decision for the wp_mail() call in progress.
	 *
	 * @var array|null
	 */
	private $mail_decision = null;

	/**
	 * Register guards when clone mode is on.
	 */
	public function register() {
		if ( ! Environment::is_clone() ) {
			return;
		}

		// Mail. The args filter runs last; the short-circuit runs first.
		add_filter( 'wp_mail', array( $this, 'filter_mail_args' ), PHP_INT_MAX );
		add_filter( 'pre_wp_mail', array( $this, 'maybe_block_mail' ), PHP_INT_MIN, 2 );
		add_action( 'phpmailer_init', array( $this, 'phpmailer_backstop' ), PHP_INT_MAX );

		// WP-Cron: report that nothing is due, so no event runs. Events are kept.
		add_filter( 'pre_get_ready_cron_jobs', array( $this, 'no_cron_jobs' ), PHP_INT_MAX );

		// Action Scheduler (WooCommerce and many other plugins).
		add_filter( 'action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX );
		add_filter( 'action_scheduler_queue_runner_concurrent_batches', array( $this, 'zero' ), PHP_INT_MAX );
		add_action( 'init', array( $this, 'unhook_action_scheduler' ), PHP_INT_MAX );

		// Outbound HTTP through the WordPress HTTP API.
		if ( 'block' === Settings::get( 'http_mode' ) ) {
			add_filter( 'pre_http_request', array( $this, 'filter_http' ), PHP_INT_MIN, 3 );
			add_action( 'requests-requests.before_redirect', array( $this, 'check_redirect' ), PHP_INT_MIN );
		}

		// WooCommerce.
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'filter_gateways' ), PHP_INT_MAX );
		add_filter( 'woocommerce_webhook_should_deliver', '__return_false', PHP_INT_MAX );
		add_filter( 'woocommerce_subscriptions_is_duplicate_site', '__return_true', PHP_INT_MAX );
		add_action( 'woocommerce_before_checkout_form', array( $this, 'checkout_notice' ), 5 );
		add_filter( 'render_block_woocommerce/checkout', array( $this, 'block_checkout_notice' ) );

		// Search engines.
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		add_filter( 'pre_option_blog_public', array( $this, 'zero' ) );
		add_action( 'send_headers', array( $this, 'noindex_header' ) );

		// Visible badge.
		add_action( 'admin_bar_menu', array( $this, 'admin_bar_badge' ), 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'badge_style' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'badge_style' ) );
	}

	/**
	 * Return zero.
	 *
	 * @return int
	 */
	public function zero() {
		return 0;
	}

	/**
	 * No cron jobs are ready.
	 *
	 * @return array
	 */
	public function no_cron_jobs() {
		return array();
	}

	/*
	 * ---- Mail ----
	 */

	/**
	 * Decide what happens to a message and rewrite it when redirecting.
	 *
	 * @param array $atts wp_mail() arguments.
	 * @return array
	 */
	public function filter_mail_args( $atts ) {
		$this->mail_decision = null;
		if ( ! is_array( $atts ) ) {
			return $atts;
		}

		$recipients = $this->collect_recipients( $atts );
		$subject    = isset( $atts['subject'] ) ? (string) $atts['subject'] : '';

		if ( ! empty( $recipients ) && $this->all_allowed( $recipients ) ) {
			$atts['subject']     = $this->prefix_subject( $subject );
			$this->mail_decision = array( 'action' => 'allow' );
			Logger::mail( $recipients, $subject, 'allowed' );
			return $atts;
		}

		$redirect = (string) Settings::get( 'mail_redirect_to' );
		if ( 'redirect' === Settings::get( 'mail_mode' ) && is_email( $redirect ) ) {
			$atts['to']          = $redirect;
			$atts['headers']     = $this->strip_cc_bcc( isset( $atts['headers'] ) ? $atts['headers'] : '' );
			$atts['subject']     = $this->prefix_subject( $subject );
			$this->mail_decision = array( 'action' => 'redirect' );
			Logger::mail( $recipients, $subject, 'redirected', $redirect );
			return $atts;
		}

		$this->mail_decision = array(
			'action'     => 'block',
			'recipients' => $recipients,
			'subject'    => $subject,
		);
		return $atts;
	}

	/**
	 * Short-circuit wp_mail() for blocked messages. Returns true so the calling
	 * code carries on as if the mail was sent.
	 *
	 * @param null|bool $short_circuit Existing value.
	 * @param array     $atts          wp_mail() arguments.
	 * @return null|bool
	 */
	public function maybe_block_mail( $short_circuit, $atts ) {
		if ( null !== $short_circuit ) {
			return $short_circuit;
		}

		$decision            = $this->mail_decision;
		$this->mail_decision = null;

		if ( null === $decision ) {
			// The args filter did not run for this message: block it to be safe.
			$atts = is_array( $atts ) ? $atts : array();
			Logger::mail( $this->collect_recipients( $atts ), isset( $atts['subject'] ) ? $atts['subject'] : '', 'blocked' );
			return true;
		}

		if ( 'block' === $decision['action'] ) {
			Logger::mail( $decision['recipients'], $decision['subject'], 'blocked' );
			return true;
		}

		return null;
	}

	/**
	 * Last line of defence: if PHPMailer is about to send to anyone who is not
	 * allowed, remove every recipient so the send fails.
	 *
	 * @param object $phpmailer PHPMailer instance.
	 */
	public function phpmailer_backstop( $phpmailer ) {
		if ( ! is_object( $phpmailer ) || ! method_exists( $phpmailer, 'getToAddresses' ) ) {
			return;
		}
		$pairs  = array_merge( $phpmailer->getToAddresses(), $phpmailer->getCcAddresses(), $phpmailer->getBccAddresses() );
		$emails = array();
		foreach ( $pairs as $pair ) {
			$emails[] = strtolower( (string) $pair[0] );
		}
		foreach ( $emails as $email ) {
			if ( ! $this->is_allowed_address( $email ) ) {
				$phpmailer->clearAllRecipients();
				Logger::mail( $emails, isset( $phpmailer->Subject ) ? $phpmailer->Subject : '', 'stopped' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
				return;
			}
		}
	}

	/**
	 * Collect every recipient from to, cc and bcc.
	 *
	 * @param array $atts wp_mail() arguments.
	 * @return string[]
	 */
	public function collect_recipients( array $atts ) {
		$sources = array();
		if ( isset( $atts['to'] ) ) {
			$sources[] = is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'];
		}
		$headers = isset( $atts['headers'] ) ? $atts['headers'] : array();
		if ( ! is_array( $headers ) ) {
			$headers = preg_split( '/\r\n|\r|\n/', (string) $headers );
		}
		foreach ( (array) $headers as $header ) {
			if ( is_string( $header ) && preg_match( '/^\s*(cc|bcc)\s*:(.*)$/i', $header, $m ) ) {
				$sources[] = $m[2];
			}
		}
		preg_match_all( '/[^\s<>,;"\']+@[^\s<>,;"\']+/', implode( ',', $sources ), $matches );
		return array_values( array_unique( array_map( 'strtolower', $matches[0] ) ) );
	}

	/**
	 * Remove Cc and Bcc headers.
	 *
	 * @param string|array $headers Headers.
	 * @return string|array
	 */
	public function strip_cc_bcc( $headers ) {
		$is_array = is_array( $headers );
		$lines    = $is_array ? $headers : preg_split( '/\r\n|\r|\n/', (string) $headers );
		$kept     = array();
		foreach ( (array) $lines as $key => $line ) {
			if ( is_string( $line ) && preg_match( '/^\s*(cc|bcc)\s*:/i', $line ) ) {
				continue;
			}
			$kept[ $key ] = $line;
		}
		return $is_array ? $kept : implode( "\r\n", $kept );
	}

	/**
	 * Whether every recipient is in an allowed domain.
	 *
	 * @param string[] $recipients Recipients.
	 * @return bool
	 */
	private function all_allowed( array $recipients ) {
		foreach ( $recipients as $email ) {
			if ( ! $this->in_allowed_domain( $email ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether an address may receive mail from the clone.
	 *
	 * @param string $email Email.
	 * @return bool
	 */
	private function is_allowed_address( $email ) {
		if ( $this->in_allowed_domain( $email ) ) {
			return true;
		}
		$redirect = strtolower( (string) Settings::get( 'mail_redirect_to' ) );
		return 'redirect' === Settings::get( 'mail_mode' ) && '' !== $redirect && strtolower( $email ) === $redirect;
	}

	/**
	 * Whether an address is in an allowed domain (or a subdomain of one).
	 *
	 * @param string $email Email.
	 * @return bool
	 */
	private function in_allowed_domain( $email ) {
		$at = strrpos( $email, '@' );
		if ( false === $at ) {
			return false;
		}
		$domain = strtolower( substr( $email, $at + 1 ) );
		foreach ( (array) Settings::get( 'mail_allowed_domains' ) as $allowed ) {
			if ( $domain === $allowed || substr( $domain, -strlen( '.' . $allowed ) ) === '.' . $allowed ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Prefix a subject with [CLONE].
	 *
	 * @param string $subject Subject.
	 * @return string
	 */
	private function prefix_subject( $subject ) {
		return 0 === strpos( $subject, '[CLONE]' ) ? $subject : '[CLONE] ' . $subject;
	}

	/*
	 * ---- Action Scheduler ----
	 */

	/**
	 * Remove the default Action Scheduler queue runner.
	 */
	public function unhook_action_scheduler() {
		if ( class_exists( 'ActionScheduler' ) && method_exists( 'ActionScheduler', 'runner' ) ) {
			$runner = \ActionScheduler::runner();
			if ( $runner ) {
				remove_action( 'action_scheduler_run_queue', array( $runner, 'run' ) );
			}
		}
	}

	/*
	 * ---- Outbound HTTP ----
	 */

	/**
	 * Block requests to hosts that are not allowed.
	 *
	 * @param false|array|\WP_Error $pre  Short-circuit value.
	 * @param array                 $args Request args.
	 * @param string                $url  URL.
	 * @return false|array|\WP_Error
	 */
	public function filter_http( $pre, $args, $url ) {
		if ( false !== $pre ) {
			return $pre;
		}
		$reason = $this->block_reason( $url );
		return '' === $reason ? $pre : new \WP_Error( 'safe_clone_kit_blocked', $reason );
	}

	/**
	 * Apply the same rules to redirects, which WordPress follows without
	 * running pre_http_request again. WP_Http turns the exception into a
	 * WP_Error for the caller.
	 *
	 * @param string $location Absolute URL of the next request.
	 * @throws \WpOrg\Requests\Exception When the target is not allowed.
	 */
	public function check_redirect( $location ) {
		$reason = $this->block_reason( $location );
		if ( '' !== $reason ) {
			throw new \WpOrg\Requests\Exception( esc_html( $reason ), 'safe_clone_kit_blocked' );
		}
	}

	/**
	 * Why a URL may not be requested from this copy. Blocked hosts are logged.
	 *
	 * @param string $url URL.
	 * @return string Reason, or an empty string when the request is allowed.
	 */
	private function block_reason( $url ) {
		$host = wp_parse_url( (string) $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return '';
		}
		$host = strtolower( trim( $host, '[]' ) );

		if ( Environment::is_origin_host( $host ) ) {
			Logger::http( $host );
			/* translators: %s: host name. */
			return sprintf( __( 'Safe Clone Kit blocked a request from this copy to the live site (%s).', 'safe-clone-kit' ), $host );
		}

		if ( $this->host_allowed( $host ) ) {
			return '';
		}

		Logger::http( $host );
		/* translators: %s: host name. */
		return sprintf( __( 'Safe Clone Kit blocked an outbound request to %s because this site is a copy.', 'safe-clone-kit' ), $host );
	}

	/**
	 * Whether a host may be contacted from the clone.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public function host_allowed( $host ) {
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ) {
			return true;
		}
		if ( Environment::normalize_host( $host ) === Environment::current_host() ) {
			return true;
		}
		foreach ( array( '.localhost', '.local', '.test', '.ddev.site', '.lndo.site' ) as $dev_suffix ) {
			if ( substr( $host, -strlen( $dev_suffix ) ) === $dev_suffix ) {
				return true;
			}
		}
		foreach ( (array) Settings::get( 'http_allowed_hosts' ) as $pattern ) {
			if ( 0 === strpos( $pattern, '*.' ) ) {
				$suffix = substr( $pattern, 1 );
				if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
					return true;
				}
			} elseif ( $host === $pattern ) {
				return true;
			}
		}
		return false;
	}

	/*
	 * ---- WooCommerce ----
	 */

	/**
	 * Keep only offline or explicitly allowed gateways at checkout.
	 *
	 * @param array $gateways Gateways keyed by ID.
	 * @return array
	 */
	public function filter_gateways( $gateways ) {
		if ( ! is_array( $gateways ) ) {
			return $gateways;
		}
		$allowed = (array) Settings::get( 'allowed_gateways' );
		foreach ( array_keys( $gateways ) as $id ) {
			if ( ! in_array( (string) $id, $allowed, true ) ) {
				unset( $gateways[ $id ] );
			}
		}
		return $gateways;
	}

	/**
	 * Checkout notice for the shortcode checkout.
	 */
	public function checkout_notice() {
		if ( function_exists( 'wc_print_notice' ) ) {
			wc_print_notice( $this->checkout_message(), 'notice' );
		}
	}

	/**
	 * Checkout notice for the block checkout, which does not run the
	 * shortcode checkout's hooks.
	 *
	 * @param string $content Block HTML.
	 * @return string
	 */
	public function block_checkout_notice( $content ) {
		if ( ! function_exists( 'wc_print_notice' ) ) {
			return $content;
		}
		return wc_print_notice( $this->checkout_message(), 'notice', array(), true ) . $content;
	}

	/**
	 * Checkout notice text.
	 *
	 * @return string
	 */
	private function checkout_message() {
		return esc_html__( 'This is a copy of the live site. Online payments are switched off here, so test with an offline payment method.', 'safe-clone-kit' );
	}

	/*
	 * ---- Search engines and badge ----
	 */

	/**
	 * Send an X-Robots-Tag header.
	 */
	public function noindex_header() {
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow', true );
		}
	}

	/**
	 * Add the clone badge to the admin bar.
	 *
	 * @param \WP_Admin_Bar $bar Admin bar.
	 */
	public function admin_bar_badge( $bar ) {
		if ( ! is_object( $bar ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'safe-clone-kit',
				'title' => esc_html__( 'CLONE MODE', 'safe-clone-kit' ),
				'href'  => current_user_can( 'manage_options' ) ? admin_url( 'tools.php?page=safe-clone-kit' ) : false,
				'meta'  => array(
					'class' => 'safe-clone-kit-badge',
					'title' => esc_attr__( 'Safe Clone Kit: emails, scheduled jobs, online payments, webhooks and outbound calls are blocked on this copy.', 'safe-clone-kit' ),
				),
			)
		);
	}

	/**
	 * Style the badge.
	 */
	public function badge_style() {
		if ( is_admin_bar_showing() ) {
			wp_add_inline_style( 'admin-bar', '#wpadminbar .safe-clone-kit-badge > .ab-item{background:#b32d2e!important;color:#fff!important;font-weight:600}' );
		}
	}
}
