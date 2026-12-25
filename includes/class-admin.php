<?php
/**
 * Settings page with the guided Google Cloud setup.
 *
 * @package EgyDevInfo\SignInWithGoogle
 */

namespace EgyDevInfo\SignInWithGoogle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin UI.
 */
class Admin {

	const CONSOLE_BRANDING = 'https://console.cloud.google.com/auth/branding';
	const CONSOLE_AUDIENCE = 'https://console.cloud.google.com/auth/audience';
	const CONSOLE_CLIENTS  = 'https://console.cloud.google.com/auth/clients';
	const CONSOLE_CREATE   = 'https://console.cloud.google.com/auth/clients/create';

	/**
	 * Admin-facing hints for a test-sign-in failure code. Shared with the wizard
	 * so the two never drift (see the guide's rule against duplicated tables).
	 *
	 * @return array<string,string>
	 */
	public static function error_hints() {
		return array(
			'bad_credentials'   => __( 'Google rejected the Client ID or Client Secret. Copy both again from Google Cloud (Clients page) and make sure there are no extra spaces.', 'egydevinfo-sign-in-with-google' ),
			'redirect_mismatch' => __( 'The redirect URI in Google does not match this site. Copy the redirect URI again and paste it into your OAuth client exactly.', 'egydevinfo-sign-in-with-google' ),
			'expired'           => __( 'The test took too long or cookies are blocked. Try again in the same browser tab.', 'egydevinfo-sign-in-with-google' ),
			'network'           => __( 'Your server could not reach Google. Ask your host whether outgoing HTTPS requests to oauth2.googleapis.com are allowed.', 'egydevinfo-sign-in-with-google' ),
			'cancelled'         => __( 'You cancelled on Google\'s screen. Run the test again and choose an account.', 'egydevinfo-sign-in-with-google' ),
		);
	}

	/**
	 * Shared success/error banner for a test sign-in, read from the current request's
	 * ?egydevinfo-siwg-notice / ?egydevinfo-siwg-error. Used on both the settings page
	 * and the wizard's test step so the two never show different wording.
	 *
	 * @param string $notice Notice code.
	 * @param string $error  Error code.
	 * @return string HTML, or '' when there is nothing to show.
	 */
	public static function test_result_notice( $notice, $error ) {
		$last_test = \get_option( Settings::OPTION_TEST, array() );
		$last_test = is_array( $last_test ) ? $last_test : array();
		$hints     = self::error_hints();
		$html      = '';

		if ( 'test_ok' === $notice && ! empty( $last_test['email'] ) ) {
			$html .= '<div class="notice notice-success"><p><strong>' . esc_html__( 'It works!', 'egydevinfo-sign-in-with-google' ) . '</strong> ';
			$html .= sprintf(
				/* translators: %s: email address. */
				esc_html__( 'Google confirmed %s. Your visitors can now sign in with Google.', 'egydevinfo-sign-in-with-google' ),
				'<code>' . esc_html( (string) $last_test['email'] ) . '</code>'
			);
			$html .= '</p></div>';
		}
		if ( '' !== $error && '' !== OAuth::message( $error ) ) {
			$html .= '<div class="notice notice-error"><p><strong>' . esc_html__( 'Test sign-in failed:', 'egydevinfo-sign-in-with-google' ) . '</strong> ';
			$html .= esc_html( isset( $hints[ $error ] ) ? $hints[ $error ] : OAuth::message( $error ) );
			$html .= '</p></div>';
		}
		return $html;
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( EGYDEVINFO_SIWG_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
	}

	/**
	 * Menu entry.
	 */
	public static function menu() {
		add_options_page(
			__( 'Sign In with Google', 'egydevinfo-sign-in-with-google' ),
			__( 'Sign In with Google', 'egydevinfo-sign-in-with-google' ),
			'manage_options',
			Settings::PAGE_SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Register the setting.
	 */
	public static function register() {
		register_setting(
			'egydevinfo_siwg',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'default'           => Settings::defaults(),
			)
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( OAuth::settings_url() ) . '">' . esc_html__( 'Settings', 'egydevinfo-sign-in-with-google' ) . '</a>' );
		return $links;
	}

	/**
	 * Suggested privacy-policy text.
	 */
	public static function privacy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'If you choose to sign in with Google, you are sent to Google to confirm your identity. Google then tells this site your Google account ID, name, and email address. We store your Google account ID and email address with your user account so you can sign in again, and we use your name and email to create your account if you do not have one yet. We do not receive your Google password. Google processes this sign-in under its own privacy policy: https://policies.google.com/privacy', 'egydevinfo-sign-in-with-google' ) . '</p>';
		wp_add_privacy_policy_content( __( 'EgyDevInfo Sign In with Google', 'egydevinfo-sign-in-with-google' ), wp_kses_post( $text ) );
	}

	/**
	 * Admin assets (our page only).
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( 'settings_page_' . Settings::PAGE_SLUG !== $hook ) {
			return;
		}
		self::enqueue_shared_assets();
	}

	/**
	 * Admin CSS/JS shared by the settings page and the setup wizard (one canonical
	 * enqueue so the two pages can never drift out of sync with each other).
	 */
	public static function enqueue_shared_assets() {
		wp_enqueue_style( 'egydevinfo-siwg-admin', EGYDEVINFO_SIWG_URL . 'assets/admin.css', array(), EGYDEVINFO_SIWG_VERSION );
		wp_enqueue_style( 'egydevinfo-siwg-button-preview', EGYDEVINFO_SIWG_URL . 'assets/button.css', array(), EGYDEVINFO_SIWG_VERSION );
		wp_enqueue_script( 'egydevinfo-siwg-admin', EGYDEVINFO_SIWG_URL . 'assets/admin.js', array(), EGYDEVINFO_SIWG_VERSION, true );
		wp_localize_script(
			'egydevinfo-siwg-admin',
			'egydevinfoSiwgAdmin',
			array(
				'copied'     => __( 'Copied!', 'egydevinfo-sign-in-with-google' ),
				'copyFailed' => __( 'Press Ctrl+C / Cmd+C to copy', 'egydevinfo-sign-in-with-google' ),
			)
		);
	}

	/**
	 * Current admin screen id.
	 *
	 * @return string
	 */
	private static function screen_id() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen ? (string) $screen->id : '';
	}

	/**
	 * Notices: only on the Plugins screen and our own settings screen (G11).
	 */
	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = self::screen_id();
		$ours   = 'settings_page_' . Settings::PAGE_SLUG === $screen;
		if ( 'plugins' !== $screen && ! $ours ) {
			return;
		}

		if ( Settings::redirect_uri_changed() ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Sign In with Google: your site address changed.', 'egydevinfo-sign-in-with-google' ) . '</strong> ';
			printf(
				/* translators: %s: redirect URI. */
				esc_html__( 'Google sign-in will fail until you add this redirect URI to your Google OAuth client: %s', 'egydevinfo-sign-in-with-google' ),
				'<code>' . esc_html( Settings::redirect_uri() ) . '</code>'
			);
			echo ' <a href="' . esc_url( Wizard::url( 'client' ) ) . '">' . esc_html__( 'Show me how', 'egydevinfo-sign-in-with-google' ) . '</a></p></div>';
			return;
		}

		if ( 'plugins' === $screen && ! Settings::is_configured() ) {
			echo '<div class="notice notice-info"><p>';
			echo esc_html__( 'Sign In with Google needs a quick one-time setup before the button appears.', 'egydevinfo-sign-in-with-google' ) . ' ';
			echo '<a href="' . esc_url( Wizard::url() ) . '">' . esc_html__( 'Start the guided setup', 'egydevinfo-sign-in-with-google' ) . '</a>';
			echo '</p></div>';
		}
	}

	/**
	 * A read-only value with a copy button.
	 *
	 * @param string $value Value.
	 * @param string $id    Element id.
	 */
	public static function copy_field( $value, $id ) {
		echo '<span class="egydevinfo-siwg-copy">';
		echo '<input type="text" readonly class="regular-text code" id="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '">';
		echo '<button type="button" class="button egydevinfo-siwg-copy__btn" data-target="' . esc_attr( $id ) . '">' . esc_html__( 'Copy', 'egydevinfo-sign-in-with-google' ) . '</button>';
		echo '</span>';
	}

	/**
	 * External link that opens in a new tab.
	 *
	 * @param string $url   URL.
	 * @param string $label Label.
	 * @return string
	 */
	public static function ext( $url, $label ) {
		return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . ' <span aria-hidden="true">&#8599;</span></a>';
	}

	/**
	 * Settings page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s          = Settings::all();
		$configured = Settings::is_configured();
		$https_ok   = Settings::redirect_uri_is_https_ok();
		$last_test  = \get_option( Settings::OPTION_TEST, array() );
		$last_test  = is_array( $last_test ) ? $last_test : array();
		$moved      = Settings::redirect_uri_changed();
		$tested     = ! empty( $last_test['time'] ) && ! $moved;

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only; values are matched against fixed whitelists.
		$notice = isset( $_GET[ Settings::NOTICE_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ Settings::NOTICE_VAR ] ) ) : '';
		$error  = isset( $_GET[ Settings::ERROR_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ Settings::ERROR_VAR ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		echo '<div class="wrap egydevinfo-siwg-admin">';
		echo '<h1>' . esc_html__( 'Sign In with Google', 'egydevinfo-sign-in-with-google' ) . '</h1>';

		echo wp_kses_post( self::test_result_notice( $notice, $error ) );

		// Connection card.
		echo '<div class="egydevinfo-siwg-status">';
		if ( ! $configured ) {
			self::status_row( false, __( 'Not connected to Google yet.', 'egydevinfo-sign-in-with-google' ) );
			echo '<p><a class="button button-primary" href="' . esc_url( Wizard::url() ) . '">' . esc_html__( 'Start setup', 'egydevinfo-sign-in-with-google' ) . '</a></p>';
		} else {
			if ( $moved ) {
				self::status_row( false, __( 'Your site address changed since the last test. Google sign-in will fail until this is fixed.', 'egydevinfo-sign-in-with-google' ) );
				echo '<p><a class="button button-primary" href="' . esc_url( Wizard::url( 'client' ) ) . '">' . esc_html__( 'Fix it now', 'egydevinfo-sign-in-with-google' ) . '</a></p>';
			} elseif ( $tested ) {
				/* translators: 1: email, 2: date. */
				self::status_row( true, sprintf( __( 'Connected. Last successful test: %1$s on %2$s.', 'egydevinfo-sign-in-with-google' ), (string) $last_test['email'], wp_date( \get_option( 'date_format' ) . ' ' . \get_option( 'time_format' ), (int) $last_test['time'] ) ) );
			} else {
				self::status_row( false, __( 'Connected, but never tested. Test it before relying on it.', 'egydevinfo-sign-in-with-google' ) );
			}
			if ( ! $moved ) {
				echo '<p>';
				if ( $https_ok ) {
					echo '<a class="button" href="' . esc_url( OAuth::start_url( array( 'mode' => 'test' ) ) ) . '">' . esc_html( $tested ? __( 'Run test again', 'egydevinfo-sign-in-with-google' ) : __( 'Run test now', 'egydevinfo-sign-in-with-google' ) ) . '</a> ';
				}
				echo '<a class="button" href="' . esc_url( Wizard::url( 'credentials' ) ) . '">' . esc_html__( 'Change credentials', 'egydevinfo-sign-in-with-google' ) . '</a>';
				echo '</p>';
			}
			if ( Settings::uses_constants() ) {
				echo '<p class="description">' . esc_html__( 'Credentials are defined in wp-config.php and override anything saved here.', 'egydevinfo-sign-in-with-google' ) . '</p>';
			}
		}
		echo '</div>';

		echo '<form method="post" action="options.php">';
		settings_fields( 'egydevinfo_siwg' );

		// Placement.
		$woo = Settings::woo_active();
		echo '<div class="egydevinfo-siwg-step"><h2>' . esc_html__( 'Where the button appears', 'egydevinfo-sign-in-with-google' ) . '</h2><table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Show on', 'egydevinfo-sign-in-with-google' ) . '</th><td><fieldset>';
		self::checkbox( 'show_wp_login', $s, __( 'WordPress login page (wp-login.php)', 'egydevinfo-sign-in-with-google' ) );
		self::checkbox( 'show_wp_register', $s, __( 'WordPress registration page (only when registration is allowed)', 'egydevinfo-sign-in-with-google' ) );
		self::checkbox( 'show_wc_login', $s, __( 'WooCommerce My Account login form', 'egydevinfo-sign-in-with-google' ), ! $woo );
		self::checkbox( 'show_wc_register', $s, __( 'WooCommerce My Account registration form', 'egydevinfo-sign-in-with-google' ), ! $woo );
		self::checkbox( 'show_wc_checkout', $s, __( 'WooCommerce checkout, for guests (classic and block checkout)', 'egydevinfo-sign-in-with-google' ), ! $woo );
		echo '<p class="description">' . wp_kses_post(
			sprintf(
				/* translators: %s: shortcode. */
				__( 'Anywhere else: use the shortcode %s (options: text="signin|continue|signup", redirect="/page/").', 'egydevinfo-sign-in-with-google' ),
				'<code>[egydevinfo_siwg_button]</code>'
			)
		) . '</p>';
		echo '</fieldset></td></tr></table></div>';

		// Accounts.
		echo '<div class="egydevinfo-siwg-step"><h2>' . esc_html__( 'Accounts', 'egydevinfo-sign-in-with-google' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="egydevinfo-siwg-registration">' . esc_html__( 'New accounts', 'egydevinfo-sign-in-with-google' ) . '</label></th><td>';
		self::select(
			'registration',
			$s,
			array(
				'auto'   => __( 'Follow my site\'s registration settings (recommended)', 'egydevinfo-sign-in-with-google' ),
				'always' => __( 'Always create an account for new Google users', 'egydevinfo-sign-in-with-google' ),
				'never'  => __( 'Never — only existing users can sign in with Google', 'egydevinfo-sign-in-with-google' ),
			),
			'egydevinfo-siwg-registration'
		);
		echo '<p class="description">' . esc_html( Settings::registration_allowed() ? __( 'Right now: new Google users get an account.', 'egydevinfo-sign-in-with-google' ) : __( 'Right now: new Google users are turned away.', 'egydevinfo-sign-in-with-google' ) ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="egydevinfo-siwg-role">' . esc_html__( 'Role for new accounts', 'egydevinfo-sign-in-with-google' ) . '</label></th><td>';
		$roles = array( '' => __( 'Automatic (Customer with WooCommerce, otherwise the site default)', 'egydevinfo-sign-in-with-google' ) );
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			if ( Settings::role_is_safe( $slug ) ) {
				$roles[ $slug ] = translate_user_role( $name );
			}
		}
		self::select( 'new_user_role', $s, $roles, 'egydevinfo-siwg-role' );
		echo '<p class="description">' . esc_html__( 'Only roles without back-end editing powers are offered, for safety.', 'egydevinfo-sign-in-with-google' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="egydevinfo-siwg-domains">' . esc_html__( 'Allowed email domains', 'egydevinfo-sign-in-with-google' ) . '</label></th><td>';
		echo '<input type="text" class="regular-text" id="egydevinfo-siwg-domains" name="' . esc_attr( Settings::OPTION ) . '[allowed_domains]" value="' . esc_attr( $s['allowed_domains'] ) . '" placeholder="example.com">';
		echo '<p class="description">' . esc_html__( 'Optional. Leave empty to allow any Google account. For a company domain, only Google Workspace accounts on that domain are accepted.', 'egydevinfo-sign-in-with-google' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Staff accounts', 'egydevinfo-sign-in-with-google' ) . '</th><td>';
		self::checkbox( 'allow_admin_autolink', $s, __( 'Allow automatic linking for administrators, editors and shop managers (not recommended)', 'egydevinfo-sign-in-with-google' ) );
		echo '<p class="description">' . esc_html__( 'By default, staff must log in with their password once and click "Connect Google account" on their profile. Customers with a Gmail or Google Workspace address are linked automatically.', 'egydevinfo-sign-in-with-google' ) . '</p></td></tr>';
		echo '</table></div>';

		// Appearance.
		echo '<div class="egydevinfo-siwg-step"><h2>' . esc_html__( 'Button style', 'egydevinfo-sign-in-with-google' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="egydevinfo-siwg-text">' . esc_html__( 'Text', 'egydevinfo-sign-in-with-google' ) . '</label></th><td>';
		self::select(
			'button_text',
			$s,
			array(
				'continue' => Buttons::label( 'continue' ),
				'signin'   => Buttons::label( 'signin' ),
				'signup'   => Buttons::label( 'signup' ),
			),
			'egydevinfo-siwg-text'
		);
		echo '</td></tr><tr><th scope="row"><label for="egydevinfo-siwg-theme">' . esc_html__( 'Theme', 'egydevinfo-sign-in-with-google' ) . '</label></th><td>';
		self::select(
			'button_theme',
			$s,
			array(
				'light'   => __( 'Light', 'egydevinfo-sign-in-with-google' ),
				'dark'    => __( 'Dark', 'egydevinfo-sign-in-with-google' ),
				'neutral' => __( 'Neutral', 'egydevinfo-sign-in-with-google' ),
			),
			'egydevinfo-siwg-theme'
		);
		echo '</td></tr><tr><th scope="row"><label for="egydevinfo-siwg-shape">' . esc_html__( 'Shape', 'egydevinfo-sign-in-with-google' ) . '</label></th><td>';
		self::select(
			'button_shape',
			$s,
			array(
				'rect' => __( 'Rectangular', 'egydevinfo-sign-in-with-google' ),
				'pill' => __( 'Pill', 'egydevinfo-sign-in-with-google' ),
			),
			'egydevinfo-siwg-shape'
		);
		echo '</td></tr><tr><th scope="row"><label for="egydevinfo-siwg-width">' . esc_html__( 'Width', 'egydevinfo-sign-in-with-google' ) . '</label></th><td>';
		self::select(
			'button_width',
			$s,
			array(
				'full' => __( 'Full width of the form', 'egydevinfo-sign-in-with-google' ),
				'auto' => __( 'Fit the text', 'egydevinfo-sign-in-with-google' ),
			),
			'egydevinfo-siwg-width'
		);
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'Divider', 'egydevinfo-sign-in-with-google' ) . '</th><td>';
		self::checkbox( 'separator', $s, __( 'Show an "or" divider next to the button', 'egydevinfo-sign-in-with-google' ) );
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'Preview', 'egydevinfo-sign-in-with-google' ) . '</th><td>';
		echo '<span class="egydevinfo-siwg__button egydevinfo-siwg__button--' . esc_attr( $s['button_theme'] ) . ' egydevinfo-siwg__button--' . esc_attr( $s['button_shape'] ) . ' egydevinfo-siwg__button--auto"><span class="egydevinfo-siwg__logo" aria-hidden="true"></span><span class="egydevinfo-siwg__label">' . esc_html( Buttons::label( $s['button_text'] ) ) . '</span></span>';
		echo '<p class="description">' . esc_html__( 'Colors and wording follow Google\'s sign-in button guidelines. Save to update the preview.', 'egydevinfo-sign-in-with-google' ) . '</p>';
		echo '</td></tr></table></div>';

		submit_button();
		echo '</form></div>';
	}

	/**
	 * Status row.
	 *
	 * @param bool   $ok   OK.
	 * @param string $text Text.
	 */
	public static function status_row( $ok, $text ) {
		echo '<p class="egydevinfo-siwg-status__row egydevinfo-siwg-status__row--' . ( $ok ? 'ok' : 'todo' ) . '"><span class="dashicons ' . ( $ok ? 'dashicons-yes-alt' : 'dashicons-warning' ) . '" aria-hidden="true"></span> ' . esc_html( $text ) . '</p>';
	}

	/**
	 * Checkbox.
	 *
	 * @param string $key      Key.
	 * @param array  $s        Settings.
	 * @param string $label    Label.
	 * @param bool   $disabled Show as unavailable (value is still kept).
	 */
	private static function checkbox( $key, array $s, $label, $disabled = false ) {
		$name = Settings::OPTION . '[' . $key . ']';
		if ( $disabled ) {
			// Keep the saved value when WooCommerce is inactive.
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $s[ $key ] ? '1' : '0' ) . '">';
		}
		echo '<label class="egydevinfo-siwg-check"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" ' . checked( (bool) $s[ $key ], true, false ) . disabled( $disabled, true, false ) . '> ' . esc_html( $label );
		if ( $disabled ) {
			echo ' <em>(' . esc_html__( 'WooCommerce not active', 'egydevinfo-sign-in-with-google' ) . ')</em>';
		}
		echo '</label>';
	}

	/**
	 * Select.
	 *
	 * @param string $key     Key.
	 * @param array  $s       Settings.
	 * @param array  $options Options.
	 * @param string $id      Id.
	 */
	private static function select( $key, array $s, array $options, $id ) {
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( Settings::OPTION . '[' . $key . ']' ) . '">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( (string) $s[ $key ], (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}
}
