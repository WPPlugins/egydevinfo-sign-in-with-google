<?php
/**
 * Server-side OAuth 2.0 / OpenID Connect authorization-code flow.
 *
 * The button is a plain link, so the flow works without JavaScript and is
 * not affected by page caching or JS optimization plugins.
 *
 * @package EgyDevInfo\SignInWithGoogle
 */

namespace EgyDevInfo\SignInWithGoogle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Start and callback endpoints.
 */
class OAuth {

	const AUTH_URL  = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL = 'https://oauth2.googleapis.com/token';
	const STATE_TTL = 600;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_loaded', array( __CLASS__, 'route' ), 5 );
	}

	/**
	 * Dispatch ?egydevinfo-siwg=start|callback.
	 */
	public static function route() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing only; each handler enforces its own CSRF protection (OAuth state + nonces).
		$action = isset( $_GET[ Settings::QUERY_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ Settings::QUERY_VAR ] ) ) : '';
		if ( 'start' === $action ) {
			self::handle_start();
		} elseif ( 'callback' === $action ) {
			self::handle_callback();
		}
	}

	/**
	 * Build a start URL.
	 *
	 * @param array $args redirect_to, from, mode.
	 * @return string
	 */
	public static function start_url( array $args = array() ) {
		$query = array( Settings::QUERY_VAR => 'start' );
		foreach ( array( 'mode', 'redirect_to', 'from' ) as $key ) {
			if ( ! empty( $args[ $key ] ) ) {
				$query[ $key ] = rawurlencode( (string) $args[ $key ] );
			}
		}
		$url  = add_query_arg( $query, home_url( '/' ) );
		$mode = isset( $args['mode'] ) ? (string) $args['mode'] : 'login';
		if ( 'link' === $mode || 'test' === $mode ) {
			$url = wp_nonce_url( $url, 'egydevinfo_siwg_' . $mode );
		}
		return $url;
	}

	/**
	 * Visitor-facing messages for every error code (whitelist).
	 *
	 * @return array
	 */
	public static function messages() {
		return array(
			'not_configured'        => __( 'Sign in with Google is not set up on this site yet. Please use another way to log in.', 'egydevinfo-sign-in-with-google' ),
			'expired'               => __( 'Your Google sign-in session expired or was started in a different browser. Please try again.', 'egydevinfo-sign-in-with-google' ),
			'cancelled'             => __( 'Google sign-in was cancelled.', 'egydevinfo-sign-in-with-google' ),
			'google_error'          => __( 'Google could not complete the sign-in. Please try again.', 'egydevinfo-sign-in-with-google' ),
			'bad_credentials'       => __( 'Sign in with Google is misconfigured on this site (client ID or secret). Please contact the site owner.', 'egydevinfo-sign-in-with-google' ),
			'redirect_mismatch'     => __( 'Sign in with Google is misconfigured on this site (redirect URI). Please contact the site owner.', 'egydevinfo-sign-in-with-google' ),
			'network'               => __( 'Could not reach Google. Please try again in a moment.', 'egydevinfo-sign-in-with-google' ),
			'token_invalid'         => __( 'Google\'s response could not be verified. Please try again.', 'egydevinfo-sign-in-with-google' ),
			'email_unverified'      => __( 'Your Google account email address is not verified.', 'egydevinfo-sign-in-with-google' ),
			'domain_not_allowed'    => __( 'This site only accepts Google accounts from approved email domains.', 'egydevinfo-sign-in-with-google' ),
			'link_required'         => __( 'An account with this email already exists. Log in with your password first, then connect Google from your profile or account page.', 'egydevinfo-sign-in-with-google' ),
			'registration_disabled' => __( 'No account on this site matches your Google account, and new registrations are closed.', 'egydevinfo-sign-in-with-google' ),
			'already_linked'        => __( 'This Google account is already connected to a different user on this site.', 'egydevinfo-sign-in-with-google' ),
			'login_blocked'         => __( 'Your account cannot sign in right now. Please contact the site owner.', 'egydevinfo-sign-in-with-google' ),
			'create_failed'         => __( 'Your account could not be created. Please contact the site owner.', 'egydevinfo-sign-in-with-google' ),
		);
	}

	/**
	 * Message for a code, or '' if unknown.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	public static function message( $code ) {
		$all = self::messages();
		return isset( $all[ $code ] ) ? $all[ $code ] : '';
	}

	/**
	 * Settings page URL.
	 *
	 * @return string
	 */
	public static function settings_url() {
		return admin_url( 'options-general.php?page=' . Settings::PAGE_SLUG );
	}

	/**
	 * Validate a same-site URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function safe_local( $url ) {
		if ( '' === (string) $url ) {
			return '';
		}
		return (string) wp_validate_redirect( $url, '' );
	}

	/**
	 * Send no-cache headers and tell page caches to skip this request.
	 */
	private static function no_cache() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- DONOTCACHEPAGE is a fixed, unprefixed constant name that caching plugins (WP Rocket, LiteSpeed Cache, W3 Total Cache, etc.) look for literally; renaming it would defeat its entire purpose.
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
	}

	/**
	 * Random URL-safe string.
	 *
	 * @param int $bytes Entropy bytes.
	 * @return string
	 */
	private static function random( $bytes ) {
		return Jwt::b64url_encode( random_bytes( $bytes ) );
	}

	/**
	 * Transient key for a state value.
	 *
	 * @param string $state State.
	 * @return string
	 */
	public static function state_key( $state ) {
		return 'egydevinfo_siwg_st_' . substr( hash( 'sha256', (string) $state ), 0, 40 );
	}

	/**
	 * Browser-binding cookie name for a state value (one per flow, so parallel tabs work).
	 *
	 * @param string $state State.
	 * @return string
	 */
	public static function cookie_name( $state ) {
		return 'egydevinfo_siwg_b_' . substr( hash( 'sha256', 'cookie|' . (string) $state ), 0, 16 );
	}

	/**
	 * Set a cookie with SameSite=Lax (the callback is a top-level GET from Google).
	 *
	 * @param string $name    Name.
	 * @param string $value   Value.
	 * @param int    $expires Expiry timestamp.
	 */
	private static function cookie( $name, $value, $expires ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			$name,
			$value,
			array(
				'expires'  => $expires,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Redirect back with an error code and stop.
	 *
	 * @param string $code   Error code.
	 * @param string $target Where to send the visitor.
	 */
	private static function fail( $code, $target ) {
		$target = '' !== (string) $target ? $target : wp_login_url();
		wp_safe_redirect( add_query_arg( Settings::ERROR_VAR, rawurlencode( $code ), $target ) );
		exit;
	}

	/**
	 * Allow redirects to Google's authorization host.
	 *
	 * @param array $hosts Hosts.
	 * @return array
	 */
	public static function allow_google_host( $hosts ) {
		$hosts[] = 'accounts.google.com';
		return $hosts;
	}

	/**
	 * ?egydevinfo-siwg=start
	 */
	public static function handle_start() {
		self::no_cache();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Login mode is protected by the OAuth state + browser-binding cookie; link/test modes verify a nonce below.
		$mode        = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : 'login';
		$from        = isset( $_GET['from'] ) ? self::safe_local( esc_url_raw( wp_unslash( $_GET['from'] ) ) ) : '';
		$redirect_to = isset( $_GET['redirect_to'] ) ? self::safe_local( esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) ) : '';
		$wpnonce     = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $mode, array( 'login', 'link', 'test' ), true ) ) {
			$mode = 'login';
		}
		if ( 'test' === $mode && '' === $from ) {
			// No caller-supplied return page (a bare test link): fall back to Settings.
			$from = self::settings_url();
		}

		$back = $from;

		if ( ! Settings::is_configured() ) {
			self::fail( 'not_configured', $back );
		}

		$user_id = 0;
		if ( 'login' === $mode ) {
			if ( is_user_logged_in() ) {
				wp_safe_redirect( '' !== $redirect_to ? $redirect_to : home_url( '/' ) );
				exit;
			}
		} else {
			if ( ! is_user_logged_in() || ! wp_verify_nonce( $wpnonce, 'egydevinfo_siwg_' . $mode ) ) {
				self::fail( 'expired', $back );
			}
			if ( 'test' === $mode && ! current_user_can( 'manage_options' ) ) {
				self::fail( 'expired', $back );
			}
			$user_id = get_current_user_id();
		}

		$state    = self::random( 32 );
		$nonce    = self::random( 32 );
		$verifier = self::random( 48 );
		$binding  = self::random( 32 );

		set_transient(
			self::state_key( $state ),
			array(
				'mode'        => $mode,
				'nonce'       => $nonce,
				'verifier'    => $verifier,
				'binding'     => hash( 'sha256', $binding ),
				'redirect_to' => $redirect_to,
				'from'        => $from,
				'user_id'     => $user_id,
				'created'     => time(),
			),
			self::STATE_TTL
		);
		self::cookie( self::cookie_name( $state ), $binding, time() + self::STATE_TTL );

		$params = array(
			'client_id'             => Settings::client_id(),
			'redirect_uri'          => Settings::redirect_uri(),
			'response_type'         => 'code',
			'scope'                 => 'openid email profile',
			'state'                 => $state,
			'nonce'                 => $nonce,
			'code_challenge'        => Jwt::b64url_encode( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method' => 'S256',
			'prompt'                => 'select_account',
			'access_type'           => 'online',
		);
		$domains = Settings::allowed_domains();
		if ( 1 === count( $domains ) && 'gmail.com' !== $domains[0] ) {
			$params['hd'] = $domains[0];
		}

		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_google_host' ) );
		wp_safe_redirect( self::AUTH_URL . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ) );
		exit;
	}

	/**
	 * ?egydevinfo-siwg=callback
	 */
	public static function handle_callback() {
		self::no_cache();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth callback: CSRF protection is the one-time state value bound to a browser cookie, checked below.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' === $state ) {
			self::fail( 'expired', '' );
		}

		$key  = self::state_key( $state );
		$data = get_transient( $key );
		delete_transient( $key ); // One-time use.

		$cookie_name = self::cookie_name( $state );
		$binding     = isset( $_COOKIE[ $cookie_name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $cookie_name ] ) ) : '';
		self::cookie( $cookie_name, '', time() - YEAR_IN_SECONDS );

		if ( ! is_array( $data ) || empty( $data['mode'] ) ) {
			self::fail( 'expired', '' );
		}

		$back = self::error_target( $data );

		if ( '' === $binding || ! hash_equals( (string) $data['binding'], hash( 'sha256', $binding ) ) ) {
			self::fail( 'expired', $back );
		}
		if ( '' !== $error ) {
			self::fail( 'access_denied' === $error ? 'cancelled' : 'google_error', $back );
		}
		if ( '' === $code ) {
			self::fail( 'google_error', $back );
		}

		$claims = self::exchange( $code, $data );
		if ( is_wp_error( $claims ) ) {
			self::fail( $claims->get_error_code(), $back );
		}

		if ( 'test' === $data['mode'] ) {
			self::finish_test( $claims, $data );
		} elseif ( 'link' === $data['mode'] ) {
			self::finish_link( $claims, $data, $back );
		} else {
			self::finish_login( $claims, $data, $back );
		}
	}

	/**
	 * Where errors should land for a flow.
	 *
	 * @param array $data Flow data.
	 * @return string
	 */
	private static function error_target( array $data ) {
		if ( 'test' === $data['mode'] ) {
			return ! empty( $data['from'] ) ? (string) $data['from'] : self::settings_url();
		}
		if ( ! empty( $data['from'] ) ) {
			return (string) $data['from'];
		}
		return 'link' === $data['mode'] ? admin_url( 'profile.php' ) : wp_login_url();
	}

	/**
	 * Exchange the authorization code and verify the ID token.
	 *
	 * @param string $code Authorization code.
	 * @param array  $data Flow data.
	 * @return array|\WP_Error Claims.
	 */
	public static function exchange( $code, array $data ) {
		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 15,
				'body'    => array(
					'code'          => $code,
					'client_id'     => Settings::client_id(),
					'client_secret' => Settings::client_secret(),
					'redirect_uri'  => Settings::redirect_uri(),
					'grant_type'    => 'authorization_code',
					'code_verifier' => (string) $data['verifier'],
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'network' );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : array();

		if ( 200 !== $status ) {
			$err = isset( $body['error'] ) ? (string) $body['error'] : '';
			$map = array(
				'invalid_client'        => 'bad_credentials',
				'unauthorized_client'   => 'bad_credentials',
				'deleted_client'        => 'bad_credentials',
				'redirect_uri_mismatch' => 'redirect_mismatch',
				'invalid_grant'         => 'expired',
			);
			return new \WP_Error( isset( $map[ $err ] ) ? $map[ $err ] : 'google_error' );
		}
		if ( empty( $body['id_token'] ) || ! is_string( $body['id_token'] ) ) {
			return new \WP_Error( 'google_error' );
		}

		$claims = Jwt::verify( $body['id_token'], Settings::client_id(), (string) $data['nonce'], true );
		if ( is_wp_error( $claims ) ) {
			return new \WP_Error( 'token_invalid' );
		}
		return $claims;
	}

	/**
	 * Test mode: record success, never log in or link.
	 *
	 * @param array $claims Claims.
	 * @param array $data   Flow data.
	 */
	private static function finish_test( array $claims, array $data ) {
		if ( (int) $data['user_id'] !== get_current_user_id() || ! current_user_can( 'manage_options' ) ) {
			self::fail( 'expired', self::settings_url() );
		}
		$id = Accounts::identity( $claims );
		\update_option(
			Settings::OPTION_TEST,
			array(
				'email' => $id['email'],
				'time'  => time(),
			),
			false
		);
		\update_option( Settings::OPTION_URI, Settings::redirect_uri(), false );
		$back = ! empty( $data['from'] ) ? (string) $data['from'] : self::settings_url();
		wp_safe_redirect( add_query_arg( Settings::NOTICE_VAR, 'test_ok', $back ) );
		exit;
	}

	/**
	 * Link mode: attach Google to the signed-in user.
	 *
	 * @param array  $claims Claims.
	 * @param array  $data   Flow data.
	 * @param string $back   Return URL.
	 */
	private static function finish_link( array $claims, array $data, $back ) {
		if ( (int) $data['user_id'] !== get_current_user_id() || ! get_current_user_id() ) {
			self::fail( 'expired', $back );
		}
		$result = Accounts::link_to_user( get_current_user_id(), $claims );
		if ( is_wp_error( $result ) ) {
			self::fail( $result->get_error_code(), $back );
		}
		wp_safe_redirect( add_query_arg( Settings::NOTICE_VAR, 'linked', $back ) );
		exit;
	}

	/**
	 * Login mode: resolve the user and sign in.
	 *
	 * @param array  $claims Claims.
	 * @param array  $data   Flow data.
	 * @param string $back   Return URL for errors.
	 */
	private static function finish_login( array $claims, array $data, $back ) {
		$user = Accounts::resolve( $claims );
		if ( is_wp_error( $user ) ) {
			self::fail( $user->get_error_code(), $back );
		}

		// Respect account-approval / blocking plugins that use core's hook.
		$checked = apply_filters( 'wp_authenticate_user', $user, '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, applied intentionally.
		if ( ! ( $checked instanceof \WP_User ) ) {
			self::fail( 'login_blocked', $back );
		}

		/**
		 * Filters whether a resolved user may sign in with Google.
		 *
		 * @param bool     $allow  Allow.
		 * @param \WP_User $user   User.
		 * @param array    $claims Verified Google claims.
		 */
		if ( ! apply_filters( 'egydevinfo_siwg_allow_login', true, $user, $claims ) ) {
			self::fail( 'login_blocked', $back );
		}

		/**
		 * Filters whether the login cookie is persistent ("remember me").
		 *
		 * @param bool     $remember Remember.
		 * @param \WP_User $user     User.
		 */
		$remember = (bool) apply_filters( 'egydevinfo_siwg_remember', true, $user );

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, $remember, is_ssl() );
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired like wp_signon() does.

		$requested = ! empty( $data['redirect_to'] ) ? (string) $data['redirect_to'] : '';
		$redirect  = '' !== $requested ? $requested : home_url( '/' );
		$redirect  = apply_filters( 'login_redirect', $redirect, $requested, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, applied like wp-login.php does.

		wp_safe_redirect( '' !== (string) $redirect ? $redirect : home_url( '/' ) );
		exit;
	}
}
