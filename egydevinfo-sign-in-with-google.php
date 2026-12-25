<?php
/**
 * Plugin Name:       EgyDevInfo Sign In with Google
 * Description:       Add a secure "Sign in with Google" button to WordPress and WooCommerce, with a guided setup that shows exactly what to paste into Google Cloud.
 * Version:           1.1.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            EgyDevInfo.com - Egypt Web Developers
 * Author URI:        https://www.egydevinfo.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       egydevinfo-sign-in-with-google
 * WC requires at least: 8.0
 * WC tested up to:   11.1
 *
 * @package EgyDevInfo\SignInWithGoogle
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EGYDEVINFO_SIWG_VERSION', '1.1.2' );
define( 'EGYDEVINFO_SIWG_FILE', __FILE__ );
define( 'EGYDEVINFO_SIWG_DIR', plugin_dir_path( __FILE__ ) );
define( 'EGYDEVINFO_SIWG_URL', plugin_dir_url( __FILE__ ) );

require_once EGYDEVINFO_SIWG_DIR . 'includes/class-settings.php';
require_once EGYDEVINFO_SIWG_DIR . 'includes/class-jwt.php';
require_once EGYDEVINFO_SIWG_DIR . 'includes/class-accounts.php';
require_once EGYDEVINFO_SIWG_DIR . 'includes/class-oauth.php';
require_once EGYDEVINFO_SIWG_DIR . 'includes/class-buttons.php';
require_once EGYDEVINFO_SIWG_DIR . 'includes/class-profile.php';
require_once EGYDEVINFO_SIWG_DIR . 'includes/class-admin.php';
require_once EGYDEVINFO_SIWG_DIR . 'includes/class-wizard.php';

/**
 * Activation: send a brand-new install straight to the setup wizard once
 * (never on an already-configured site, e.g. a reactivation after update).
 */
function egydevinfo_siwg_activate() {
	require_once EGYDEVINFO_SIWG_DIR . 'includes/class-settings.php';
	if ( ! \EgyDevInfo\SignInWithGoogle\Settings::is_configured() ) {
		set_transient( \EgyDevInfo\SignInWithGoogle\Settings::ACTIVATION_FLAG, 1, MINUTE_IN_SECONDS * 5 );
	}
}
register_activation_hook( __FILE__, 'egydevinfo_siwg_activate' );

/**
 * Version-gated upgrade routine (runs on normal in-place updates too).
 */
function egydevinfo_siwg_maybe_upgrade() {
	if ( EGYDEVINFO_SIWG_VERSION === get_option( 'egydevinfo_siwg_installed_version', '' ) ) {
		return;
	}
	// 1.0.0 was the first release; 1.1.0 only adds the setup wizard UI, nothing to migrate.
	update_option( 'egydevinfo_siwg_installed_version', EGYDEVINFO_SIWG_VERSION, false );
}
add_action( 'plugins_loaded', 'egydevinfo_siwg_maybe_upgrade' );

/**
 * Boot the plugin.
 */
function egydevinfo_siwg_boot() {
	\EgyDevInfo\SignInWithGoogle\OAuth::init();
	\EgyDevInfo\SignInWithGoogle\Buttons::init();
	\EgyDevInfo\SignInWithGoogle\Profile::init();
	if ( is_admin() ) {
		\EgyDevInfo\SignInWithGoogle\Admin::init();
		\EgyDevInfo\SignInWithGoogle\Wizard::init();
	}
}
add_action( 'plugins_loaded', 'egydevinfo_siwg_boot', 20 );

/**
 * Declare WooCommerce feature compatibility (the plugin never touches orders).
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);
