<?php
/**
 * Settings storage, defaults and sanitizing.
 *
 * @package EgyDevInfo\SignInWithGoogle
 */

namespace EgyDevInfo\SignInWithGoogle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings helper. Every WordPress option call here is global-qualified on purpose.
 */
class Settings {

	const OPTION          = 'egydevinfo_siwg_settings';
	const OPTION_URI      = 'egydevinfo_siwg_configured_uri';
	const OPTION_TEST     = 'egydevinfo_siwg_last_test';
	const QUERY_VAR       = 'egydevinfo-siwg';
	const ERROR_VAR       = 'egydevinfo-siwg-error';
	const NOTICE_VAR      = 'egydevinfo-siwg-notice';
	const META_SUB        = 'egydevinfo_siwg_sub';
	const META_EMAIL      = 'egydevinfo_siwg_email';
	const META_CREATED    = 'egydevinfo_siwg_created';
	const PAGE_SLUG       = 'egydevinfo-sign-in-with-google';
	const WIZARD_SLUG     = 'egydevinfo-siwg-wizard';
	const ACTIVATION_FLAG = 'egydevinfo_siwg_redirect_to_wizard';

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'client_id'            => '',
			'client_secret'        => '',
			'show_wp_login'        => 1,
			'show_wp_register'     => 1,
			'show_wc_login'        => 1,
			'show_wc_register'     => 1,
			'show_wc_checkout'     => 1,
			'registration'         => 'auto',
			'new_user_role'        => '',
			'allowed_domains'      => '',
			'allow_admin_autolink' => 0,
			'button_text'          => 'continue',
			'button_theme'         => 'light',
			'button_shape'         => 'rect',
			'button_width'         => 'full',
			'separator'            => 1,
		);
	}

	/**
	 * All settings merged over defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$stored = \get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( self::defaults(), $stored );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Client ID (wp-config constant wins).
	 *
	 * @return string
	 */
	public static function client_id() {
		if ( defined( 'EGYDEVINFO_SIWG_CLIENT_ID' ) && '' !== (string) constant( 'EGYDEVINFO_SIWG_CLIENT_ID' ) ) {
			return trim( (string) constant( 'EGYDEVINFO_SIWG_CLIENT_ID' ) );
		}
		return trim( (string) self::get( 'client_id' ) );
	}

	/**
	 * Client secret (wp-config constant wins).
	 *
	 * @return string
	 */
	public static function client_secret() {
		if ( defined( 'EGYDEVINFO_SIWG_CLIENT_SECRET' ) && '' !== (string) constant( 'EGYDEVINFO_SIWG_CLIENT_SECRET' ) ) {
			return trim( (string) constant( 'EGYDEVINFO_SIWG_CLIENT_SECRET' ) );
		}
		return trim( (string) self::get( 'client_secret' ) );
	}

	/**
	 * Whether credentials come from wp-config.php constants.
	 *
	 * @return bool
	 */
	public static function uses_constants() {
		return defined( 'EGYDEVINFO_SIWG_CLIENT_ID' ) || defined( 'EGYDEVINFO_SIWG_CLIENT_SECRET' );
	}

	/**
	 * Whether both credentials are present.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== self::client_id() && '' !== self::client_secret();
	}

	/**
	 * The exact redirect URI to register in Google Cloud.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return \add_query_arg( self::QUERY_VAR, 'callback', \home_url( '/' ) );
	}

	/**
	 * The site's host name (for Google's "Authorized domains").
	 *
	 * @return string
	 */
	public static function site_domain() {
		$host = \wp_parse_url( \home_url( '/' ), PHP_URL_HOST );
		return is_string( $host ) ? strtolower( $host ) : '';
	}

	/**
	 * Best guess at the domain Google wants under "Authorized domains" (drops a leading www.).
	 *
	 * @return string
	 */
	public static function authorized_domain() {
		$host = self::site_domain();
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Whether the redirect URI is acceptable to Google (HTTPS, or localhost).
	 *
	 * @return bool
	 */
	public static function redirect_uri_is_https_ok() {
		$parts = \wp_parse_url( self::redirect_uri() );
		if ( ! is_array( $parts ) ) {
			return false;
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		return 'https' === $scheme || 'localhost' === $host || '127.0.0.1' === $host;
	}

	/**
	 * Whether the redirect URI changed since the last successful test sign-in.
	 *
	 * @return bool
	 */
	public static function redirect_uri_changed() {
		$saved = (string) \get_option( self::OPTION_URI, '' );
		return '' !== $saved && self::redirect_uri() !== $saved;
	}

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public static function woo_active() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Whether a role is safe to hand out automatically (no back-end editing powers).
	 *
	 * @param string $role Role slug.
	 * @return bool
	 */
	public static function role_is_safe( $role ) {
		$role_obj = \get_role( $role );
		if ( ! $role_obj ) {
			return false;
		}
		foreach ( self::privileged_caps() as $cap ) {
			if ( $role_obj->has_cap( $cap ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Capabilities that mark a user/role as privileged.
	 *
	 * @return string[]
	 */
	public static function privileged_caps() {
		return array( 'manage_options', 'edit_users', 'promote_users', 'edit_posts', 'manage_woocommerce' );
	}

	/**
	 * Role for newly created users.
	 *
	 * @return string
	 */
	public static function new_user_role() {
		$role = (string) self::get( 'new_user_role' );
		if ( '' === $role ) {
			$role = self::woo_active() ? 'customer' : (string) \get_option( 'default_role', 'subscriber' );
		}
		if ( ! self::role_is_safe( $role ) ) {
			$role = self::role_is_safe( 'subscriber' ) ? 'subscriber' : '';
		}
		return $role;
	}

	/**
	 * Whether new accounts may be created.
	 *
	 * @return bool
	 */
	public static function registration_allowed() {
		$mode = (string) self::get( 'registration' );
		if ( 'always' === $mode ) {
			return true;
		}
		if ( 'never' === $mode ) {
			return false;
		}
		if ( (bool) \get_option( 'users_can_register' ) ) {
			return true;
		}
		if ( self::woo_active() ) {
			if ( 'yes' === \get_option( 'woocommerce_enable_myaccount_registration' ) || 'yes' === \get_option( 'woocommerce_enable_signup_and_login_from_checkout' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Allowed email domains (lower-case), empty = any.
	 *
	 * @return string[]
	 */
	public static function allowed_domains() {
		$raw = (string) self::get( 'allowed_domains' );
		if ( '' === trim( $raw ) ) {
			return array();
		}
		$list = preg_split( '/[\s,]+/', strtolower( $raw ) );
		return array_values( array_filter( array_map( 'trim', (array) $list ) ) );
	}

	/**
	 * Clean a submitted Client ID.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function clean_client_id( $value ) {
		return preg_replace( '/\s+/', '', sanitize_text_field( (string) $value ) );
	}

	/**
	 * Clean a submitted Client Secret. A blank value means "keep the current one" —
	 * the secret field is never redisplayed, so blank is what a re-save without a
	 * change looks like. Never run a generic text sanitizer over it beyond trimming.
	 *
	 * @param mixed  $value    Raw value.
	 * @param string $fallback Value to keep when $value is blank.
	 * @return string
	 */
	private static function clean_client_secret( $value, $fallback ) {
		$secret = trim( (string) $value );
		if ( '' === $secret ) {
			return (string) $fallback;
		}
		return preg_replace( '/[^A-Za-z0-9_\-\.]/', '', $secret );
	}

	/**
	 * Save the Client ID / Client Secret directly (used by the setup wizard, whose
	 * credentials form is separate from the main settings form and so must never
	 * pass through sanitize() — a partial $input there would reset every checkbox
	 * this form doesn't include back to unchecked).
	 *
	 * @param string $client_id     Raw Client ID.
	 * @param string $client_secret Raw Client Secret ('' keeps the current one).
	 * @return array The saved settings.
	 */
	public static function save_credentials( $client_id, $client_secret ) {
		$current                  = self::all();
		$current['client_id']     = self::clean_client_id( $client_id );
		$current['client_secret'] = self::clean_client_secret( $client_secret, $current['client_secret'] );
		\update_option( self::OPTION, $current, false );
		return $current;
	}

	/**
	 * Sanitize the settings array (register_setting callback).
	 *
	 * Only ever overwrites a key that is actually present in $input, and otherwise
	 * keeps the current value. This matters because the Client ID / Client Secret
	 * fields live only in the setup wizard's own form (see save_credentials()) and
	 * are never part of the settings-page $input this method receives; a naive
	 * "default to blank/unchecked when absent" would silently wipe them, or wipe
	 * any other field, on every settings-page save.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$current  = self::all();
		$defaults = self::defaults();
		$out      = array();

		$out['client_id']     = array_key_exists( 'client_id', $input )
			? self::clean_client_id( $input['client_id'] )
			: $current['client_id'];
		$out['client_secret'] = array_key_exists( 'client_secret', $input )
			? self::clean_client_secret( $input['client_secret'], $current['client_secret'] )
			: $current['client_secret'];

		foreach ( array( 'show_wp_login', 'show_wp_register', 'show_wc_login', 'show_wc_register', 'show_wc_checkout', 'allow_admin_autolink', 'separator' ) as $flag ) {
			$out[ $flag ] = empty( $input[ $flag ] ) ? 0 : 1;
		}

		$choices = array(
			'registration' => array( 'auto', 'always', 'never' ),
			'button_text'  => array( 'signin', 'continue', 'signup' ),
			'button_theme' => array( 'light', 'dark', 'neutral' ),
			'button_shape' => array( 'rect', 'pill' ),
			'button_width' => array( 'full', 'auto' ),
		);
		foreach ( $choices as $key => $allowed ) {
			$value       = isset( $input[ $key ] ) ? sanitize_key( $input[ $key ] ) : '';
			$out[ $key ] = in_array( $value, $allowed, true ) ? $value : $defaults[ $key ];
		}

		$role                 = isset( $input['new_user_role'] ) ? sanitize_key( $input['new_user_role'] ) : '';
		$out['new_user_role'] = ( '' === $role || self::role_is_safe( $role ) ) ? $role : '';

		$domains = isset( $input['allowed_domains'] ) ? strtolower( sanitize_text_field( $input['allowed_domains'] ) ) : '';
		$clean   = array();
		foreach ( (array) preg_split( '/[\s,]+/', $domains ) as $domain ) {
			$domain = ltrim( trim( (string) $domain ), '@' );
			if ( '' !== $domain && preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain ) ) {
				$clean[] = $domain;
			}
		}
		$out['allowed_domains'] = implode( ', ', array_unique( $clean ) );

		return $out;
	}
}
