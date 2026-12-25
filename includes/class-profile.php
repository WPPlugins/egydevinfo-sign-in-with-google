<?php
/**
 * Connect / disconnect Google from a user's profile and WooCommerce account page.
 *
 * @package EgyDevInfo\SignInWithGoogle
 */

namespace EgyDevInfo\SignInWithGoogle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Profile linking UI.
 */
class Profile {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'show_user_profile', array( __CLASS__, 'admin_section' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'admin_section' ) );
		add_action( 'woocommerce_after_edit_account_form', array( __CLASS__, 'wc_section' ) );
		add_action( 'admin_post_egydevinfo_siwg_unlink', array( __CLASS__, 'handle_unlink' ) );
	}

	/**
	 * Status/notice message for ?egydevinfo-siwg-notice or ?egydevinfo-siwg-error.
	 *
	 * @return array{type:string,text:string}|null
	 */
	private static function flash() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only; values are matched against fixed whitelists.
		$notice = isset( $_GET[ Settings::NOTICE_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ Settings::NOTICE_VAR ] ) ) : '';
		$error  = isset( $_GET[ Settings::ERROR_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ Settings::ERROR_VAR ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'linked' === $notice ) {
			return array(
				'type' => 'success',
				'text' => __( 'Your Google account is now connected. You can use "Sign in with Google" from now on.', 'egydevinfo-sign-in-with-google' ),
			);
		}
		if ( 'unlinked' === $notice ) {
			return array(
				'type' => 'success',
				'text' => __( 'Google has been disconnected. Make sure you know your password (use "Lost your password?" to set one).', 'egydevinfo-sign-in-with-google' ),
			);
		}
		$msg = '' !== $error ? OAuth::message( $error ) : '';
		if ( '' !== $msg ) {
			return array(
				'type' => 'error',
				'text' => $msg,
			);
		}
		return null;
	}

	/**
	 * Unlink URL.
	 *
	 * @param int    $user_id User id.
	 * @param string $back    Return URL.
	 * @return string
	 */
	private static function unlink_url( $user_id, $back ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'egydevinfo_siwg_unlink',
					'user_id' => (int) $user_id,
					'back'    => rawurlencode( $back ),
				),
				admin_url( 'admin-post.php' )
			),
			'egydevinfo_siwg_unlink_' . (int) $user_id
		);
	}

	/**
	 * Shared status markup.
	 *
	 * @param \WP_User $user     User being viewed.
	 * @param string   $back     Return URL.
	 * @param bool     $is_self  Whether the viewer is that user.
	 * @return string
	 */
	private static function status_html( $user, $back, $is_self ) {
		$sub   = (string) get_user_meta( $user->ID, Settings::META_SUB, true );
		$email = (string) get_user_meta( $user->ID, Settings::META_EMAIL, true );
		$html  = '';

		$flash = self::flash();
		if ( $flash ) {
			$html .= '<p class="egydevinfo-siwg-flash egydevinfo-siwg-flash--' . esc_attr( $flash['type'] ) . '" role="status"><strong>' . esc_html( $flash['text'] ) . '</strong></p>';
		}

		if ( '' !== $sub ) {
			$html .= '<p>' . sprintf(
				/* translators: %s: Google account email address. */
				esc_html__( 'Connected to Google account: %s', 'egydevinfo-sign-in-with-google' ),
				'<strong>' . esc_html( '' !== $email ? $email : __( '(email not shared)', 'egydevinfo-sign-in-with-google' ) ) . '</strong>'
			) . '</p>';
			$html .= '<p><a class="button" href="' . esc_url( self::unlink_url( $user->ID, $back ) ) . '">' . esc_html__( 'Disconnect Google', 'egydevinfo-sign-in-with-google' ) . '</a></p>';
		} elseif ( $is_self ) {
			if ( Settings::is_configured() ) {
				$url   = OAuth::start_url(
					array(
						'mode' => 'link',
						'from' => $back,
					)
				);
				$html .= '<p>' . esc_html__( 'Connect your Google account to sign in with one click.', 'egydevinfo-sign-in-with-google' ) . '</p>';
				$html .= '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Connect Google account', 'egydevinfo-sign-in-with-google' ) . '</a></p>';
			} else {
				$html .= '<p>' . esc_html__( 'Sign in with Google is not set up on this site yet.', 'egydevinfo-sign-in-with-google' ) . '</p>';
			}
		} else {
			$html .= '<p>' . esc_html__( 'Not connected to a Google account.', 'egydevinfo-sign-in-with-google' ) . '</p>';
		}
		return $html;
	}

	/**
	 * Section on wp-admin profile / user-edit screens.
	 *
	 * @param \WP_User $user User.
	 */
	public static function admin_section( $user ) {
		if ( ! ( $user instanceof \WP_User ) ) {
			return;
		}
		$is_self = get_current_user_id() === (int) $user->ID;
		if ( ! $is_self && ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		$back = $is_self ? admin_url( 'profile.php' ) : add_query_arg( 'user_id', (int) $user->ID, admin_url( 'user-edit.php' ) );
		echo '<h2>' . esc_html__( 'Sign in with Google', 'egydevinfo-sign-in-with-google' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Google account', 'egydevinfo-sign-in-with-google' ) . '</th><td>';
		echo wp_kses_post( self::status_html( $user, $back, $is_self ) );
		echo '</td></tr></table>';
	}

	/**
	 * Section under WooCommerce My Account > Account details.
	 */
	public static function wc_section() {
		$user = wp_get_current_user();
		if ( ! $user || ! $user->ID ) {
			return;
		}
		$back = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( 'edit-account' ) : home_url( '/' );
		wp_enqueue_style( Buttons::STYLE );
		echo '<fieldset class="egydevinfo-siwg-account"><legend>' . esc_html__( 'Sign in with Google', 'egydevinfo-sign-in-with-google' ) . '</legend>';
		echo wp_kses_post( self::status_html( $user, $back, true ) );
		echo '</fieldset>';
	}

	/**
	 * admin-post.php?action=egydevinfo_siwg_unlink
	 */
	public static function handle_unlink() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The user id is part of the nonce action; the nonce is verified right below.
		$user_id = isset( $_GET['user_id'] ) ? absint( wp_unslash( $_GET['user_id'] ) ) : 0;
		if ( ! $user_id || ( get_current_user_id() !== $user_id && ! current_user_can( 'edit_user', $user_id ) ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'egydevinfo-sign-in-with-google' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'egydevinfo_siwg_unlink_' . $user_id );

		Accounts::unlink( $user_id );

		$back = isset( $_GET['back'] ) ? esc_url_raw( wp_unslash( $_GET['back'] ) ) : '';
		$back = (string) wp_validate_redirect( $back, admin_url( 'profile.php' ) );
		wp_safe_redirect( add_query_arg( Settings::NOTICE_VAR, 'unlinked', remove_query_arg( array( Settings::NOTICE_VAR, Settings::ERROR_VAR ), $back ) ) );
		exit;
	}
}
