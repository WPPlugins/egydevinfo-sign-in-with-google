<?php
/**
 * Guided setup wizard: shown right after activation, and reachable any time
 * from the settings page. Registered as a hidden Dashboard sub-page (the
 * standard WordPress pattern for setup wizards, e.g. WooCommerce's own) so it
 * renders inside the normal wp-admin chrome but never appears in the menu.
 *
 * @package EgyDevInfo\SignInWithGoogle
 */

namespace EgyDevInfo\SignInWithGoogle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Setup wizard.
 */
class Wizard {

	const STEPS = array( 'start', 'branding', 'audience', 'client', 'credentials', 'test', 'done' );

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register' ), 9 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'hide_from_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_redirect_after_activation' ) );
		add_action( 'admin_post_egydevinfo_siwg_wizard_save_credentials', array( __CLASS__, 'handle_save_credentials' ) );
	}

	/**
	 * Register the page (parented under Dashboard so it gets a real, capability-
	 * checked wp-admin screen without register_setting/menu machinery). Both the
	 * page title AND the menu title are real, non-empty strings — WordPress's own
	 * get_admin_page_title() needs a genuine $submenu entry to resolve the page
	 * title from, and hide_from_menu() below hides the resulting link with CSS
	 * rather than deleting the $submenu entry (see hide_from_menu()'s docblock
	 * for why that matters).
	 */
	public static function register() {
		add_dashboard_page(
			__( 'Sign In with Google — Setup', 'egydevinfo-sign-in-with-google' ),
			__( 'Sign In with Google — Setup', 'egydevinfo-sign-in-with-google' ),
			'manage_options',
			Settings::WIZARD_SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Hide the wizard's Dashboard submenu entry on every wp-admin screen, via a
	 * real enqueued stylesheet rather than remove_submenu_page().
	 *
	 * remove_submenu_page() deletes the $submenu['index.php'] entry outright,
	 * which breaks WordPress core's own get_admin_page_title() lookup for this
	 * page (it scans $submenu for a matching entry to resolve the page title).
	 * With the entry gone, core is left with a null page title on the very next
	 * request for this page, which trips a "Passing null to parameter #1
	 * ($string) of type string" strip_tags() deprecation notice in
	 * wp-admin/admin-header.php on PHP 8.1+ — a real, confirmed bug reported
	 * from a live site. Hiding the link with CSS instead keeps the $submenu
	 * entry (and the title lookup) intact.
	 */
	public static function hide_from_menu() {
		wp_register_style( 'egydevinfo-siwg-wizard-menu-hide', EGYDEVINFO_SIWG_URL . 'assets/wizard-menu-hide.css', array(), EGYDEVINFO_SIWG_VERSION );
		wp_enqueue_style( 'egydevinfo-siwg-wizard-menu-hide' );
	}

	/**
	 * A wizard URL, optionally at a given step.
	 *
	 * @param string $step One of self::STEPS, or '' for the first step.
	 * @return string
	 */
	public static function url( $step = '' ) {
		$args = array( 'page' => Settings::WIZARD_SLUG );
		if ( in_array( $step, self::STEPS, true ) ) {
			$args['step'] = $step;
		}
		return add_query_arg( $args, admin_url( 'index.php' ) );
	}

	/**
	 * The step requested in the URL, defaulting to the first one.
	 *
	 * @return string
	 */
	private static function current_step() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only: only ever selects which static step content to print.
		$step = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '';
		return in_array( $step, self::STEPS, true ) ? $step : 'start';
	}

	/**
	 * Redirect to the wizard once, right after a fresh single-plugin activation,
	 * unless the site is already connected.
	 */
	public static function maybe_redirect_after_activation() {
		if ( ! get_transient( Settings::ACTIVATION_FLAG ) ) {
			return;
		}
		delete_transient( Settings::ACTIVATION_FLAG ); // One-time, whatever happens next.

		if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || is_network_admin() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence-only check (the value itself is never read or used); this only decides whether to skip the one-time activation redirect on a bulk activation.
		if ( isset( $_GET['activate-multi'] ) ) { // Bulk-activated: no single plugin to send the admin to.
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || Settings::is_configured() ) {
			return;
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Assets (this page only).
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( 'dashboard_page_' . Settings::WIZARD_SLUG !== $hook ) {
			return;
		}
		Admin::enqueue_shared_assets();
	}

	/**
	 * admin-post.php?action=egydevinfo_siwg_wizard_save_credentials
	 */
	public static function handle_save_credentials() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'egydevinfo-sign-in-with-google' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'egydevinfo_siwg_wizard_credentials' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce just verified above via check_admin_referer(); Settings::save_credentials() cleans this value (a generic sanitizer here could mangle a valid Client ID).
		$client_id = isset( $_POST['client_id'] ) ? wp_unslash( $_POST['client_id'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce just verified above via check_admin_referer(); Settings::save_credentials() cleans this value (a generic sanitizer here could mangle a valid Client Secret, per the guide's password/token exception).
		$client_secret = isset( $_POST['client_secret'] ) ? wp_unslash( $_POST['client_secret'] ) : '';

		Settings::save_credentials( $client_id, $client_secret );

		wp_safe_redirect( add_query_arg( Settings::NOTICE_VAR, 'saved', self::url( 'test' ) ) );
		exit;
	}

	/**
	 * The wizard page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$step = self::current_step();

		echo '<div class="wrap egydevinfo-siwg-admin egydevinfo-siwg-wizard">';
		echo '<h1>' . esc_html__( 'Sign In with Google — Setup', 'egydevinfo-sign-in-with-google' ) . '</h1>';
		self::progress( $step );

		switch ( $step ) {
			case 'branding':
				self::step_branding();
				break;
			case 'audience':
				self::step_audience();
				break;
			case 'client':
				self::step_client();
				break;
			case 'credentials':
				self::step_credentials();
				break;
			case 'test':
				self::step_test();
				break;
			case 'done':
				self::step_done();
				break;
			default:
				self::step_start();
				break;
		}

		echo '</div>';
	}

	/**
	 * Progress indicator (no JavaScript: each step is its own page load).
	 *
	 * @param string $step Current step.
	 */
	private static function progress( $step ) {
		$labels = array(
			'start'       => __( 'Start', 'egydevinfo-sign-in-with-google' ),
			'branding'    => __( 'Branding', 'egydevinfo-sign-in-with-google' ),
			'audience'    => __( 'Publish', 'egydevinfo-sign-in-with-google' ),
			'client'      => __( 'OAuth client', 'egydevinfo-sign-in-with-google' ),
			'credentials' => __( 'Credentials', 'egydevinfo-sign-in-with-google' ),
			'test'        => __( 'Test', 'egydevinfo-sign-in-with-google' ),
			'done'        => __( 'Done', 'egydevinfo-sign-in-with-google' ),
		);
		$seen = true;
		echo '<ol class="egydevinfo-siwg-wizard__progress">';
		foreach ( self::STEPS as $s ) {
			$state = $s === $step ? 'current' : ( $seen ? 'done' : 'todo' );
			if ( $s === $step ) {
				$seen = false;
			}
			echo '<li class="egydevinfo-siwg-wizard__progress-item egydevinfo-siwg-wizard__progress-item--' . esc_attr( $state ) . '">' . esc_html( $labels[ $s ] ) . '</li>';
		}
		echo '</ol>';
	}

	/**
	 * Next/Back buttons.
	 *
	 * @param string $next_step  Step to go to.
	 * @param string $next_label Button label.
	 * @param string $back_step  Step to go back to, or '' for none.
	 */
	private static function nav( $next_step, $next_label, $back_step = '' ) {
		echo '<p class="egydevinfo-siwg-wizard__nav">';
		if ( '' !== $back_step ) {
			echo '<a class="button" href="' . esc_url( self::url( $back_step ) ) . '">' . esc_html__( '← Back', 'egydevinfo-sign-in-with-google' ) . '</a> ';
		}
		echo '<a class="button button-primary button-hero" href="' . esc_url( self::url( $next_step ) ) . '">' . esc_html( $next_label ) . '</a>';
		echo '</p>';
	}

	/**
	 * Step: start.
	 */
	private static function step_start() {
		$https_ok = Settings::redirect_uri_is_https_ok();
		echo '<div class="egydevinfo-siwg-step">';
		echo '<h2>' . esc_html__( 'Let\'s connect Google sign-in', 'egydevinfo-sign-in-with-google' ) . '</h2>';
		echo '<p>' . esc_html__( 'This takes about five minutes. You will need access to a Google account to create a free Google Cloud project (or an existing one for this site).', 'egydevinfo-sign-in-with-google' ) . '</p>';
		Admin::status_row( $https_ok, $https_ok ? __( 'Your site uses HTTPS — good, Google requires it.', 'egydevinfo-sign-in-with-google' ) : __( 'Google requires HTTPS. Install an SSL certificate and switch your Site Address to https:// before continuing.', 'egydevinfo-sign-in-with-google' ) );
		if ( ! $https_ok ) {
			echo '</div>';
			return;
		}
		echo '<p class="egydevinfo-siwg-wizard__fork-question">' . esc_html__( 'Do you already have a Google Cloud project set up for this site?', 'egydevinfo-sign-in-with-google' ) . '</p>';
		echo '<p class="egydevinfo-siwg-wizard__fork">';
		echo '<a class="button button-primary button-hero" href="' . esc_url( self::url( 'client' ) ) . '">' . esc_html__( 'Yes — take me to create the OAuth client', 'egydevinfo-sign-in-with-google' ) . '</a> ';
		echo '<a class="button button-hero" href="' . esc_url( self::url( 'branding' ) ) . '">' . esc_html__( 'No — start from scratch', 'egydevinfo-sign-in-with-google' ) . '</a>';
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'Not sure? Google Cloud always opens whichever project you used last, which is easy to mistake for a fresh account. Check the project name at the top of the Google Cloud page before continuing either way.', 'egydevinfo-sign-in-with-google' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Step: branding.
	 */
	private static function step_branding() {
		echo '<div class="egydevinfo-siwg-step">';
		echo '<h2>' . esc_html__( 'Set up your app\'s branding', 'egydevinfo-sign-in-with-google' ) . '</h2><ol>';
		echo '<li>' . wp_kses_post( Admin::ext( Admin::CONSOLE_BRANDING, __( 'Open Google Auth Platform → Branding', 'egydevinfo-sign-in-with-google' ) ) ) . ' ' . esc_html__( 'and sign in with the Google account that should own this setup. If Google asks, create a new project (any name, e.g. your site name). If it instead opens a project you don\'t recognize, switch projects first using the project switcher at the top of the page.', 'egydevinfo-sign-in-with-google' ) . '</li>';
		echo '<li>' . esc_html__( 'App name: your site or shop name (visitors see it on Google\'s sign-in screen). User support email: your email.', 'egydevinfo-sign-in-with-google' ) . '</li>';
		echo '<li><strong>' . esc_html__( 'Do not upload an app logo.', 'egydevinfo-sign-in-with-google' ) . '</strong> ' . esc_html__( 'A logo makes Google require a brand verification review before your app can go live, which can take days.', 'egydevinfo-sign-in-with-google' ) . '</li>';
		echo '<li>' . esc_html__( 'Under Authorized domains, add:', 'egydevinfo-sign-in-with-google' ) . ' ';
		Admin::copy_field( Settings::authorized_domain(), 'egydevinfo-siwg-domain' );
		echo '<br><span class="description">' . esc_html__( 'If your site is on a subdomain, Google may ask for the main domain instead (for example example.com rather than shop.example.com). Save.', 'egydevinfo-sign-in-with-google' ) . '</span></li>';
		echo '</ol></div>';
		self::nav( 'audience', __( 'Next: publish the app', 'egydevinfo-sign-in-with-google' ), 'start' );
	}

	/**
	 * Step: audience.
	 */
	private static function step_audience() {
		echo '<div class="egydevinfo-siwg-step">';
		echo '<h2>' . esc_html__( 'Make the app public — the most-missed step', 'egydevinfo-sign-in-with-google' ) . '</h2><ol>';
		echo '<li>' . wp_kses_post( Admin::ext( Admin::CONSOLE_AUDIENCE, __( 'Open Google Auth Platform → Audience', 'egydevinfo-sign-in-with-google' ) ) ) . ' ' . esc_html__( 'for the same project.', 'egydevinfo-sign-in-with-google' ) . '</li>';
		echo '<li>' . esc_html__( 'User type: External.', 'egydevinfo-sign-in-with-google' ) . '</li>';
		echo '<li>' . esc_html__( 'Publishing status: click "Publish app" so it says "In production".', 'egydevinfo-sign-in-with-google' ) . ' <strong>' . esc_html__( 'While it says "Testing", only the test users you list there can sign in — everyone else sees "Access blocked".', 'egydevinfo-sign-in-with-google' ) . '</strong></li>';
		echo '<li>' . esc_html__( 'This plugin only asks for your visitors\' basic profile and email (openid, email, profile), which normally does not need a Google review.', 'egydevinfo-sign-in-with-google' ) . '</li>';
		echo '</ol></div>';
		self::nav( 'client', __( 'Next: create the OAuth client', 'egydevinfo-sign-in-with-google' ), 'branding' );
	}

	/**
	 * Step: client. The two values are shown in the same order Google's own
	 * form shows them, since pasting the redirect URI into the first (origins)
	 * box is the single most common mistake here.
	 */
	private static function step_client() {
		echo '<div class="egydevinfo-siwg-step">';
		echo '<h2>' . esc_html__( 'Create the OAuth client', 'egydevinfo-sign-in-with-google' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Already had a project? Make sure it has been published (Audience → Publish app) before continuing — otherwise sign-in will show "Access blocked" for everyone but you.', 'egydevinfo-sign-in-with-google' ) . '</p>';
		echo '<ol>';
		echo '<li>' . wp_kses_post( Admin::ext( Admin::CONSOLE_CREATE, __( 'Open Google Auth Platform → Clients → Create client', 'egydevinfo-sign-in-with-google' ) ) ) . '</li>';
		echo '<li>' . esc_html__( 'Application type: Web application. Name: anything (e.g. "Website login").', 'egydevinfo-sign-in-with-google' ) . '</li>';
		echo '<li>' . esc_html__( 'Google\'s form shows two boxes, in this order — fill them in the same order:', 'egydevinfo-sign-in-with-google' ) . '</li>';
		echo '</ol>';
		echo '<table class="egydevinfo-siwg-wizard__uri-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( '1. Authorized JavaScript origins', 'egydevinfo-sign-in-with-google' ) . '<br><span class="description">' . esc_html__( 'Optional — safe to add.', 'egydevinfo-sign-in-with-google' ) . '</span></th><td>';
		Admin::copy_field( untrailingslashit( home_url( '/' ) ), 'egydevinfo-siwg-origin' );
		echo '<p class="description">' . esc_html__( 'The site address only — no path, no trailing slash. If you paste the redirect URI below into this box instead, Google will reject it with "Invalid Origin".', 'egydevinfo-sign-in-with-google' ) . '</p>';
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( '2. Authorized redirect URIs', 'egydevinfo-sign-in-with-google' ) . '<br><span class="description"><strong>' . esc_html__( 'Required.', 'egydevinfo-sign-in-with-google' ) . '</strong></span></th><td>';
		Admin::copy_field( Settings::redirect_uri(), 'egydevinfo-siwg-redirect' );
		echo '<p class="description">' . esc_html__( 'Click "Add URI" under this second box and paste this value exactly. If you later move the site (staging, new domain, www change), this URI changes and the plugin will warn you.', 'egydevinfo-sign-in-with-google' ) . '</p>';
		echo '</td></tr>';
		echo '</tbody></table>';
		echo '<p>' . esc_html__( 'Click Create. Google shows a Client ID and a Client Secret — keep that window open for the next step. (Google only shows the secret in full once; if you lose it, add a new secret on the client\'s page.)', 'egydevinfo-sign-in-with-google' ) . '</p>';
		echo '</div>';
		self::nav( 'credentials', __( 'Next: paste your credentials', 'egydevinfo-sign-in-with-google' ), 'audience' );
	}

	/**
	 * Step: credentials.
	 */
	private static function step_credentials() {
		$s      = Settings::all();
		$notice = isset( $_GET[ Settings::NOTICE_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ Settings::NOTICE_VAR ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only.
		echo '<div class="egydevinfo-siwg-step">';
		echo '<h2>' . esc_html__( 'Paste your credentials', 'egydevinfo-sign-in-with-google' ) . '</h2>';
		if ( 'saved' === $notice ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Saved.', 'egydevinfo-sign-in-with-google' ) . '</p></div>';
		}
		if ( Settings::uses_constants() ) {
			echo '<p class="description">' . esc_html__( 'Credentials are currently defined in wp-config.php (EGYDEVINFO_SIWG_CLIENT_ID / EGYDEVINFO_SIWG_CLIENT_SECRET) and override whatever is saved here.', 'egydevinfo-sign-in-with-google' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'egydevinfo_siwg_wizard_credentials' );
		echo '<input type="hidden" name="action" value="egydevinfo_siwg_wizard_save_credentials">';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="egydevinfo-siwg-w-client-id">' . esc_html__( 'Client ID', 'egydevinfo-sign-in-with-google' ) . '</label></th><td>';
		// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- False positive: "apps.googleusercontent.com" here is example placeholder text shown to the admin, not a loaded/offloaded remote resource.
		echo '<input type="text" class="large-text code" id="egydevinfo-siwg-w-client-id" name="client_id" value="' . esc_attr( $s['client_id'] ) . '" placeholder="1234567890-abc123.apps.googleusercontent.com" autocomplete="off">';
		// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- False positive: this is a string comparison validating the format of an already-saved Client ID, not a request to any remote host.
		if ( '' !== $s['client_id'] && '.apps.googleusercontent.com' !== substr( $s['client_id'], -27 ) ) {
			// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- False positive: plain instructional text for the admin, no remote resource is fetched or embedded.
			echo '<p class="egydevinfo-siwg-warn">' . esc_html__( 'This does not look like a Google Client ID — it should end in .apps.googleusercontent.com.', 'egydevinfo-sign-in-with-google' ) . '</p>';
		}
		echo '</td></tr>';
		echo '<tr><th scope="row"><label for="egydevinfo-siwg-w-client-secret">' . esc_html__( 'Client Secret', 'egydevinfo-sign-in-with-google' ) . '</label></th><td>';
		echo '<input type="password" class="large-text code" id="egydevinfo-siwg-w-client-secret" name="client_secret" value="" autocomplete="new-password" placeholder="' . esc_attr( '' !== $s['client_secret'] ? __( 'Saved — leave empty to keep it', 'egydevinfo-sign-in-with-google' ) : 'GOCSPX-…' ) . '">';
		echo '<p class="description">' . esc_html__( 'Stored in your database and only ever sent to Google. It is never shown again on this page.', 'egydevinfo-sign-in-with-google' ) . '</p>';
		echo '</td></tr></table>';
		echo '<p class="egydevinfo-siwg-wizard__nav">';
		echo '<a class="button" href="' . esc_url( self::url( 'client' ) ) . '">' . esc_html__( '← Back', 'egydevinfo-sign-in-with-google' ) . '</a> ';
		submit_button( __( 'Save and continue', 'egydevinfo-sign-in-with-google' ), 'primary hero', 'submit', false );
		echo '</p>';
		echo '</form></div>';
	}

	/**
	 * Step: test.
	 */
	private static function step_test() {
		$configured = Settings::is_configured();
		$https_ok   = Settings::redirect_uri_is_https_ok();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only; values are matched against fixed whitelists.
		$notice = isset( $_GET[ Settings::NOTICE_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ Settings::NOTICE_VAR ] ) ) : '';
		$error  = isset( $_GET[ Settings::ERROR_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ Settings::ERROR_VAR ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		echo '<div class="egydevinfo-siwg-step">';
		echo '<h2>' . esc_html__( 'Test it', 'egydevinfo-sign-in-with-google' ) . '</h2>';
		echo wp_kses_post( Admin::test_result_notice( $notice, $error ) );

		if ( ! $configured ) {
			echo '<p class="description">' . esc_html__( 'Save your Client ID and Client Secret first.', 'egydevinfo-sign-in-with-google' ) . '</p></div>';
			self::nav( 'credentials', __( '← Back to credentials', 'egydevinfo-sign-in-with-google' ) );
			return;
		}
		if ( ! $https_ok ) {
			echo '<p class="description">' . esc_html__( 'Available once your site uses HTTPS.', 'egydevinfo-sign-in-with-google' ) . '</p></div>';
			return;
		}

		echo '<p>' . esc_html__( 'This runs the real Google sign-in without logging you in or changing any account.', 'egydevinfo-sign-in-with-google' ) . '</p>';
		echo '<p><a class="button button-secondary" href="' . esc_url( OAuth::start_url( array( 'mode' => 'test', 'from' => self::url( 'test' ) ) ) ) . '">' . esc_html__( 'Run test sign-in', 'egydevinfo-sign-in-with-google' ) . '</a></p>'; // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned
		echo '<p class="description">' . esc_html__( 'If Google shows "Error 400: redirect_uri_mismatch", the redirect URI is missing or different in Google. If it shows "Access blocked", the app is still in Testing mode — go back and publish it.', 'egydevinfo-sign-in-with-google' ) . '</p>';
		echo '</div>';

		$tested = 'test_ok' === $notice;
		self::nav( 'done', $tested ? __( 'Continue', 'egydevinfo-sign-in-with-google' ) : __( 'Skip for now', 'egydevinfo-sign-in-with-google' ), 'credentials' );
	}

	/**
	 * Step: done.
	 */
	private static function step_done() {
		echo '<div class="egydevinfo-siwg-step">';
		echo '<h2>' . esc_html__( 'You\'re set', 'egydevinfo-sign-in-with-google' ) . '</h2>';
		echo '<p>' . esc_html__( 'The button is already switched on in the usual places:', 'egydevinfo-sign-in-with-google' ) . '</p>';
		echo '<ul class="ul-disc">';
		echo '<li>' . esc_html__( 'The WordPress login and registration pages', 'egydevinfo-sign-in-with-google' ) . '</li>';
		if ( Settings::woo_active() ) {
			echo '<li>' . esc_html__( 'WooCommerce My Account (login and registration) and the checkout for guests', 'egydevinfo-sign-in-with-google' ) . '</li>';
		}
		echo '</ul>';
		echo '<p>' . wp_kses_post(
			sprintf(
				/* translators: %s: shortcode. */
				__( 'Anywhere else, use the shortcode %s.', 'egydevinfo-sign-in-with-google' ),
				'<code>[egydevinfo_siwg_button]</code>'
			)
		) . '</p>';
		echo '<p>' . esc_html__( 'From Settings you can change where the button appears, who can sign up, and how the button looks.', 'egydevinfo-sign-in-with-google' ) . '</p>';
		echo '<p><a class="button button-primary button-hero" href="' . esc_url( OAuth::settings_url() ) . '">' . esc_html__( 'Go to Settings', 'egydevinfo-sign-in-with-google' ) . '</a></p>';
		echo '</div>';
	}
}
