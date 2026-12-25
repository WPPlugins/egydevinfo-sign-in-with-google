<?php
/**
 * Uninstall: remove only this plugin's own data.
 *
 * @package EgyDevInfo\SignInWithGoogle
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'egydevinfo_siwg_settings' );
delete_option( 'egydevinfo_siwg_configured_uri' );
delete_option( 'egydevinfo_siwg_last_test' );
delete_option( 'egydevinfo_siwg_installed_version' );
delete_transient( 'egydevinfo_siwg_jwks' );

// Google links on user accounts. The user accounts themselves are kept.
delete_metadata( 'user', 0, 'egydevinfo_siwg_sub', '', true );
delete_metadata( 'user', 0, 'egydevinfo_siwg_email', '', true );
delete_metadata( 'user', 0, 'egydevinfo_siwg_created', '', true );
