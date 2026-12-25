<?php
/**
 * Button rendering and placements.
 *
 * @package EgyDevInfo\SignInWithGoogle
 */

namespace EgyDevInfo\SignInWithGoogle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the button as a plain link (no JavaScript, cache-safe: it carries no nonce).
 */
class Buttons {

	const STYLE = 'egydevinfo-siwg-button';

	/**
	 * Whether the error notice was already printed on this request.
	 *
	 * @var bool
	 */
	private static $notice_printed = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'login_enqueue_scripts', array( __CLASS__, 'login_assets' ) );

		add_filter( 'login_message', array( __CLASS__, 'login_message' ) );
		add_filter( 'wp_login_errors', array( __CLASS__, 'login_errors' ) );

		add_action( 'woocommerce_login_form_end', array( __CLASS__, 'wc_login_form' ) );
		add_action( 'woocommerce_register_form_end', array( __CLASS__, 'wc_register_form' ) );
		add_action( 'woocommerce_before_checkout_form', array( __CLASS__, 'wc_checkout_classic' ), 5 );
		add_filter( 'render_block_woocommerce/checkout', array( __CLASS__, 'wc_checkout_block' ), 10, 1 );

		add_shortcode( 'egydevinfo_siwg_button', array( __CLASS__, 'shortcode' ) );
	}

	/**
	 * Register the stylesheet.
	 */
	public static function register_assets() {
		wp_register_style( self::STYLE, EGYDEVINFO_SIWG_URL . 'assets/button.css', array(), EGYDEVINFO_SIWG_VERSION );
	}

	/**
	 * Login page assets.
	 */
	public static function login_assets() {
		self::register_assets();
		if ( Settings::is_configured() ) {
			wp_enqueue_style( self::STYLE );
		}
	}

	/**
	 * Button labels.
	 *
	 * @param string $key Label key.
	 * @return string
	 */
	public static function label( $key ) {
		switch ( $key ) {
			case 'signin':
				return __( 'Sign in with Google', 'egydevinfo-sign-in-with-google' );
			case 'signup':
				return __( 'Sign up with Google', 'egydevinfo-sign-in-with-google' );
			default:
				return __( 'Continue with Google', 'egydevinfo-sign-in-with-google' );
		}
	}

	/**
	 * Current front-end URL (without our own notice parameters).
	 *
	 * @return string
	 */
	public static function current_url() {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		if ( '' === $host ) {
			return home_url( '/' );
		}
		$url = set_url_scheme( 'http://' . $host . $uri );
		$url = remove_query_arg( array( Settings::ERROR_VAR, Settings::NOTICE_VAR ), $url );
		return (string) wp_validate_redirect( $url, home_url( '/' ) );
	}

	/**
	 * Error notice HTML for ?egydevinfo-siwg-error=code (whitelisted codes only), once per page.
	 *
	 * @return string
	 */
	public static function error_notice() {
		if ( self::$notice_printed ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only; the value is matched against a fixed whitelist.
		$code = isset( $_GET[ Settings::ERROR_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ Settings::ERROR_VAR ] ) ) : '';
		$msg  = '' !== $code ? OAuth::message( $code ) : '';
		if ( '' === $msg ) {
			return '';
		}
		self::$notice_printed = true;
		return '<div class="egydevinfo-siwg__notice" role="alert">' . esc_html( $msg ) . '</div>';
	}

	/**
	 * Render a button.
	 *
	 * @param string $context  login|register|wc-login|wc-register|checkout|shortcode.
	 * @param array  $args     redirect_to, from, text, notice (bool), top (bool: button above the divider).
	 * @return string HTML.
	 */
	public static function render( $context, array $args = array() ) {
		if ( is_user_logged_in() || ! Settings::is_configured() ) {
			return '';
		}
		if ( ! wp_style_is( self::STYLE, 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_style( self::STYLE );

		$settings = Settings::all();
		$current  = self::current_url();
		$url      = OAuth::start_url(
			array(
				'redirect_to' => ! empty( $args['redirect_to'] ) ? $args['redirect_to'] : $current,
				'from'        => ! empty( $args['from'] ) ? $args['from'] : $current,
			)
		);
		$label    = self::label( ! empty( $args['text'] ) ? $args['text'] : $settings['button_text'] );
		$on_top   = ! empty( $args['top'] );

		$classes = array(
			'egydevinfo-siwg__button',
			'egydevinfo-siwg__button--' . $settings['button_theme'],
			'egydevinfo-siwg__button--' . $settings['button_shape'],
			'egydevinfo-siwg__button--' . $settings['button_width'],
		);

		$html = '<div class="egydevinfo-siwg egydevinfo-siwg--' . esc_attr( $context ) . '">';
		if ( ! isset( $args['notice'] ) || $args['notice'] ) {
			$html .= self::error_notice();
		}
		$or = '<div class="egydevinfo-siwg__or"><span>' . esc_html__( 'or', 'egydevinfo-sign-in-with-google' ) . '</span></div>';
		if ( $settings['separator'] && ! $on_top && 'shortcode' !== $context ) {
			$html .= $or;
		}
		$html .= '<a class="' . esc_attr( implode( ' ', $classes ) ) . '" href="' . esc_url( $url ) . '" rel="nofollow">';
		$html .= '<span class="egydevinfo-siwg__logo" aria-hidden="true"></span>';
		$html .= '<span class="egydevinfo-siwg__label">' . esc_html( $label ) . '</span>';
		$html .= '</a>';
		if ( $settings['separator'] && $on_top ) {
			$html .= $or;
		}
		$html .= '</div>';
		return $html;
	}

	/**
	 * wp-login.php: show the button above the login / registration form.
	 *
	 * The login_form action fires between the password field and the
	 * "Log In" button, which splits the form; login_message sits above it.
	 *
	 * @param string $message Existing message HTML.
	 * @return string
	 */
	public static function login_message( $message ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only, mirrors wp-login.php's own action / redirect_to handling.
		$action  = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : 'login';
		$interim = isset( $_REQUEST['interim-login'] );
		$request = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $interim ) {
			return $message;
		}
		if ( 'login' === $action && Settings::get( 'show_wp_login' ) ) {
			$redirect = (string) wp_validate_redirect( $request, admin_url() );
			$html     = self::render(
				'login',
				array(
					'redirect_to' => $redirect,
					'from'        => wp_login_url( $redirect ),
					'notice'      => false,
					'top'         => true,
				)
			);
		} elseif ( 'register' === $action && Settings::get( 'show_wp_register' ) && Settings::registration_allowed() ) {
			$html = self::render(
				'register',
				array(
					'redirect_to' => admin_url( 'profile.php' ),
					'from'        => wp_registration_url(),
					'notice'      => false,
					'top'         => true,
					'text'        => 'signup',
				)
			);
		} else {
			return $message;
		}
		return $message . wp_kses_post( $html );
	}

	/**
	 * Show our error on wp-login.php through core's own error box.
	 *
	 * @param \WP_Error $errors Errors.
	 * @return \WP_Error
	 */
	public static function login_errors( $errors ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only; the value is matched against a fixed whitelist.
		$code = isset( $_GET[ Settings::ERROR_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ Settings::ERROR_VAR ] ) ) : '';
		$msg  = '' !== $code ? OAuth::message( $code ) : '';
		if ( '' !== $msg && $errors instanceof \WP_Error ) {
			$errors->add( 'egydevinfo_siwg', esc_html( $msg ) );
		}
		return $errors;
	}

	/**
	 * WooCommerce login form (My Account, and the checkout's collapsible login).
	 */
	public static function wc_login_form() {
		if ( ! Settings::get( 'show_wc_login' ) ) {
			return;
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() && Settings::get( 'show_wc_checkout' ) ) {
			return; // The checkout already shows the button at the top.
		}
		echo wp_kses_post( self::render( 'wc-login' ) );
	}

	/**
	 * WooCommerce registration form.
	 */
	public static function wc_register_form() {
		if ( ! Settings::get( 'show_wc_register' ) || ! Settings::registration_allowed() ) {
			return;
		}
		echo wp_kses_post( self::render( 'wc-register' ) );
	}

	/**
	 * Classic (shortcode) checkout.
	 */
	public static function wc_checkout_classic() {
		if ( ! Settings::get( 'show_wc_checkout' ) ) {
			return;
		}
		echo wp_kses_post( self::render( 'checkout', array( 'top' => true ) ) );
	}

	/**
	 * Block checkout: prepend the button (classic checkout hooks never fire there).
	 *
	 * @param string $content Rendered block.
	 * @return string
	 */
	public static function wc_checkout_block( $content ) {
		if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! Settings::get( 'show_wc_checkout' ) ) {
			return $content;
		}
		return wp_kses_post( self::render( 'checkout', array( 'top' => true ) ) ) . $content;
	}

	/**
	 * [egydevinfo_siwg_button text="signin|continue|signup" redirect="/my-page/"]
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts     = shortcode_atts(
			array(
				'text'     => '',
				'redirect' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'egydevinfo_siwg_button'
		);
		$text     = in_array( $atts['text'], array( 'signin', 'continue', 'signup' ), true ) ? $atts['text'] : '';
		$redirect = '' !== $atts['redirect'] ? (string) wp_validate_redirect( esc_url_raw( $atts['redirect'] ), '' ) : '';
		return self::render(
			'shortcode',
			array(
				'text'        => $text,
				'redirect_to' => $redirect,
			)
		);
	}
}
