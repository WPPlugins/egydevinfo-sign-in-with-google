<?php
/**
 * Matching Google identities to WordPress users.
 *
 * @package EgyDevInfo\SignInWithGoogle
 */

namespace EgyDevInfo\SignInWithGoogle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Account resolution, linking and creation.
 *
 * Rules (from Google's own guidance):
 * - The stable identifier is the "sub" claim, never the email.
 * - An existing account is linked by email only when Google is authoritative
 *   for that address: a verified @gmail.com address, or a verified address on
 *   a Google Workspace account (the "hd" claim is present).
 * - Privileged accounts are never linked automatically unless the admin opts in.
 */
class Accounts {

	/**
	 * Find the user linked to a Google subject id.
	 *
	 * @param string $sub Google subject id.
	 * @return \WP_User|null
	 */
	public static function find_by_sub( $sub ) {
		if ( '' === (string) $sub ) {
			return null;
		}
		$users = get_users(
			array(
				'meta_key'    => Settings::META_SUB, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One indexed lookup per sign-in.
				'meta_value'  => (string) $sub, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One indexed lookup per sign-in.
				'number'      => 1,
				'count_total' => false,
			)
		);
		return ! empty( $users ) ? $users[0] : null;
	}

	/**
	 * Normalised identity from verified claims.
	 *
	 * @param array $claims Claims.
	 * @return array
	 */
	public static function identity( array $claims ) {
		$verified = isset( $claims['email_verified'] ) && ( true === $claims['email_verified'] || 'true' === $claims['email_verified'] );
		return array(
			'sub'      => (string) $claims['sub'],
			'email'    => isset( $claims['email'] ) ? strtolower( sanitize_email( (string) $claims['email'] ) ) : '',
			'verified' => $verified,
			'hd'       => isset( $claims['hd'] ) ? strtolower( (string) $claims['hd'] ) : '',
			'given'    => isset( $claims['given_name'] ) ? sanitize_text_field( (string) $claims['given_name'] ) : '',
			'family'   => isset( $claims['family_name'] ) ? sanitize_text_field( (string) $claims['family_name'] ) : '',
			'name'     => isset( $claims['name'] ) ? sanitize_text_field( (string) $claims['name'] ) : '',
		);
	}

	/**
	 * Whether Google is authoritative for this email address.
	 *
	 * @param array $id Identity.
	 * @return bool
	 */
	public static function google_is_authoritative( array $id ) {
		if ( ! $id['verified'] || '' === $id['email'] ) {
			return false;
		}
		if ( '@gmail.com' === substr( $id['email'], -10 ) ) {
			return true;
		}
		return '' !== $id['hd'];
	}

	/**
	 * Domain restriction check.
	 *
	 * @param array $id Identity.
	 * @return bool
	 */
	public static function domain_allowed( array $id ) {
		$allowed = Settings::allowed_domains();
		if ( empty( $allowed ) ) {
			return true;
		}
		$at     = strrpos( $id['email'], '@' );
		$domain = false === $at ? '' : substr( $id['email'], $at + 1 );
		if ( '' === $domain || ! in_array( $domain, $allowed, true ) ) {
			return false;
		}
		// For a company domain, require that Google itself vouches for it (Workspace account).
		if ( 'gmail.com' !== $domain && $id['hd'] !== $domain ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether a user is privileged (never auto-linked by default).
	 *
	 * @param \WP_User $user User.
	 * @return bool
	 */
	public static function is_privileged( $user ) {
		foreach ( Settings::privileged_caps() as $cap ) {
			if ( user_can( $user, $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve the user to sign in, linking or creating when allowed.
	 *
	 * @param array $claims Verified claims.
	 * @return \WP_User|\WP_Error
	 */
	public static function resolve( array $claims ) {
		$id = self::identity( $claims );

		if ( ! self::domain_allowed( $id ) ) {
			return new \WP_Error( 'domain_not_allowed' );
		}

		$linked = self::find_by_sub( $id['sub'] );
		if ( $linked ) {
			if ( '' !== $id['email'] ) {
				update_user_meta( $linked->ID, Settings::META_EMAIL, $id['email'] );
			}
			return $linked;
		}

		if ( ! $id['verified'] || '' === $id['email'] ) {
			return new \WP_Error( 'email_unverified' );
		}

		$existing = get_user_by( 'email', $id['email'] );
		if ( $existing ) {
			$other_sub = (string) get_user_meta( $existing->ID, Settings::META_SUB, true );
			if ( '' !== $other_sub && $other_sub !== $id['sub'] ) {
				return new \WP_Error( 'link_required' );
			}
			if ( ! self::google_is_authoritative( $id ) ) {
				return new \WP_Error( 'link_required' );
			}
			if ( self::is_privileged( $existing ) && ! Settings::get( 'allow_admin_autolink' ) ) {
				return new \WP_Error( 'link_required' );
			}
			/**
			 * Filters whether an existing account may be linked automatically by email.
			 *
			 * @param bool     $allow    Whether to allow.
			 * @param \WP_User $existing Existing user.
			 * @param array    $claims   Verified Google claims.
			 */
			if ( ! apply_filters( 'egydevinfo_siwg_can_autolink', true, $existing, $claims ) ) {
				return new \WP_Error( 'link_required' );
			}
			self::link( $existing->ID, $id );
			return $existing;
		}

		if ( ! Settings::registration_allowed() ) {
			return new \WP_Error( 'registration_disabled' );
		}

		return self::create( $id );
	}

	/**
	 * Link a Google identity to a user the visitor is already signed in as.
	 *
	 * @param int   $user_id User id.
	 * @param array $claims  Verified claims.
	 * @return true|\WP_Error
	 */
	public static function link_to_user( $user_id, array $claims ) {
		$id = self::identity( $claims );
		if ( ! self::domain_allowed( $id ) ) {
			return new \WP_Error( 'domain_not_allowed' );
		}
		$owner = self::find_by_sub( $id['sub'] );
		if ( $owner && (int) $owner->ID !== (int) $user_id ) {
			return new \WP_Error( 'already_linked' );
		}
		self::link( (int) $user_id, $id );
		return true;
	}

	/**
	 * Store the link.
	 *
	 * @param int   $user_id User id.
	 * @param array $id      Identity.
	 */
	public static function link( $user_id, array $id ) {
		update_user_meta( $user_id, Settings::META_SUB, $id['sub'] );
		update_user_meta( $user_id, Settings::META_EMAIL, $id['email'] );
	}

	/**
	 * Remove the link.
	 *
	 * @param int $user_id User id.
	 */
	public static function unlink( $user_id ) {
		delete_user_meta( $user_id, Settings::META_SUB );
		delete_user_meta( $user_id, Settings::META_EMAIL );
	}

	/**
	 * Create a new user from a Google identity.
	 *
	 * @param array $id Identity.
	 * @return \WP_User|\WP_Error
	 */
	public static function create( array $id ) {
		$role = Settings::new_user_role();
		if ( '' === $role ) {
			return new \WP_Error( 'create_failed' );
		}

		$username = self::unique_username( $id['email'] );
		$password = wp_generate_password( 32, true, true );

		// wp_insert_user() rather than wc_create_new_customer(): the latter runs the
		// woocommerce_registration_errors filter, where CAPTCHA plugins reject any
		// request that did not come from the classic registration form.
		$data    = array(
			'user_login'   => $username,
			'user_email'   => $id['email'],
			'user_pass'    => $password,
			'first_name'   => $id['given'],
			'last_name'    => $id['family'],
			'display_name' => '' !== $id['name'] ? $id['name'] : $username,
			'role'         => $role,
		);
		$user_id = wp_insert_user( $data );

		if ( is_wp_error( $user_id ) || ! $user_id ) {
			return new \WP_Error( 'create_failed' );
		}

		if ( 'customer' === $role && Settings::woo_active() ) {
			// Lets WooCommerce send its normal "account created" email (no password included).
			unset( $data['user_pass'] );
			do_action( 'woocommerce_created_customer', (int) $user_id, $data, false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Intentionally firing WooCommerce's own core hook.
		} else {
			wp_new_user_notification( (int) $user_id, null, 'admin' );
		}

		self::link( (int) $user_id, $id );
		update_user_meta( (int) $user_id, Settings::META_CREATED, time() );

		/**
		 * Fires after a user is created through Sign in with Google.
		 *
		 * @param int   $user_id User id.
		 * @param array $id      Identity (sub, email, names).
		 */
		do_action( 'egydevinfo_siwg_user_created', (int) $user_id, $id );

		$user = get_user_by( 'id', (int) $user_id );
		return $user ? $user : new \WP_Error( 'create_failed' );
	}

	/**
	 * A unique, valid username derived from the email local part.
	 *
	 * @param string $email Email.
	 * @return string
	 */
	public static function unique_username( $email ) {
		$at   = strpos( $email, '@' );
		$base = sanitize_user( false === $at ? $email : substr( $email, 0, $at ), true );
		$base = substr( preg_replace( '/[^a-z0-9_.\-]/', '', strtolower( $base ) ), 0, 50 );
		if ( '' === $base ) {
			$base = 'user';
		}
		$candidate = $base;
		$i         = 1;
		while ( username_exists( $candidate ) ) {
			++$i;
			$candidate = $base . $i;
			if ( $i > 500 ) {
				$candidate = $base . wp_rand( 1000, 999999 );
				break;
			}
		}
		return $candidate;
	}
}
