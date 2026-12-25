<?php
/**
 * Google ID token (JWT) verification with no external libraries.
 *
 * @package EgyDevInfo\SignInWithGoogle
 */

namespace EgyDevInfo\SignInWithGoogle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verifies RS256-signed Google ID tokens against Google's published keys.
 */
class Jwt {

	const JWKS_URL       = 'https://www.googleapis.com/oauth2/v3/certs';
	const JWKS_TRANSIENT = 'egydevinfo_siwg_jwks';
	const LEEWAY         = 120;

	/**
	 * Verify an ID token and return its claims.
	 *
	 * @param string $jwt       Raw token.
	 * @param string $client_id Expected audience.
	 * @param string $nonce     Expected nonce.
	 * @param bool   $direct    True when the token came straight from Google's token endpoint over TLS.
	 *                          In that case (OpenID Connect Core 3.1.3.7) TLS may stand in for the
	 *                          signature check if Google's key set is temporarily unreachable.
	 * @return array|\WP_Error
	 */
	public static function verify( $jwt, $client_id, $nonce, $direct = true ) {
		$parts = explode( '.', (string) $jwt );
		if ( 3 !== count( $parts ) ) {
			return new \WP_Error( 'token_invalid', 'Malformed token.' );
		}

		$header  = json_decode( self::b64url_decode( $parts[0] ), true );
		$payload = json_decode( self::b64url_decode( $parts[1] ), true );
		$sig     = self::b64url_decode( $parts[2] );

		if ( ! is_array( $header ) || ! is_array( $payload ) || '' === $sig ) {
			return new \WP_Error( 'token_invalid', 'Undecodable token.' );
		}
		if ( ! isset( $header['alg'] ) || 'RS256' !== $header['alg'] ) {
			return new \WP_Error( 'token_invalid', 'Unexpected algorithm.' );
		}

		$sig_checked = false;
		if ( function_exists( 'openssl_verify' ) ) {
			$kid = isset( $header['kid'] ) ? (string) $header['kid'] : '';
			$pem = self::key_for( $kid, false );
			if ( null === $pem ) {
				$pem = self::key_for( $kid, true ); // Key rotation: refetch once.
			}
			if ( is_string( $pem ) ) {
				$ok = openssl_verify( $parts[0] . '.' . $parts[1], $sig, $pem, OPENSSL_ALGO_SHA256 );
				if ( 1 !== $ok ) {
					return new \WP_Error( 'token_invalid', 'Bad signature.' );
				}
				$sig_checked = true;
			} elseif ( false === $pem && ! $direct ) {
				return new \WP_Error( 'token_invalid', 'Signing keys unavailable.' );
			} elseif ( null === $pem ) {
				// Key set was fetched but has no matching key id: never accept.
				return new \WP_Error( 'token_invalid', 'Unknown signing key.' );
			}
		}
		if ( ! $sig_checked && ! $direct ) {
			return new \WP_Error( 'token_invalid', 'Signature not verifiable.' );
		}

		$iss = isset( $payload['iss'] ) ? (string) $payload['iss'] : '';
		if ( 'https://accounts.google.com' !== $iss && 'accounts.google.com' !== $iss ) {
			return new \WP_Error( 'token_invalid', 'Wrong issuer.' );
		}

		$aud = isset( $payload['aud'] ) ? $payload['aud'] : '';
		$aud = is_array( $aud ) ? $aud : array( $aud );
		if ( '' === (string) $client_id || ! in_array( (string) $client_id, array_map( 'strval', $aud ), true ) ) {
			return new \WP_Error( 'token_invalid', 'Wrong audience.' );
		}

		$now = time();
		if ( ! isset( $payload['exp'] ) || (int) $payload['exp'] < $now - self::LEEWAY ) {
			return new \WP_Error( 'token_invalid', 'Expired token.' );
		}
		if ( isset( $payload['iat'] ) && (int) $payload['iat'] > $now + self::LEEWAY ) {
			return new \WP_Error( 'token_invalid', 'Token issued in the future.' );
		}

		$token_nonce = isset( $payload['nonce'] ) ? (string) $payload['nonce'] : '';
		if ( '' === (string) $nonce || ! hash_equals( (string) $nonce, $token_nonce ) ) {
			return new \WP_Error( 'token_invalid', 'Nonce mismatch.' );
		}

		if ( empty( $payload['sub'] ) || ! is_scalar( $payload['sub'] ) ) {
			return new \WP_Error( 'token_invalid', 'Missing subject.' );
		}

		return $payload;
	}

	/**
	 * PEM public key for a key id.
	 *
	 * @param string $kid   Key id.
	 * @param bool   $fresh Bypass the cache.
	 * @return string|null|false PEM string, null if the set has no such key, false if the set is unreachable.
	 */
	public static function key_for( $kid, $fresh ) {
		$keys = $fresh ? false : get_transient( self::JWKS_TRANSIENT );
		if ( ! is_array( $keys ) ) {
			$keys = self::fetch_keys();
			if ( false === $keys ) {
				return false;
			}
		}
		foreach ( $keys as $jwk ) {
			if ( isset( $jwk['kid'], $jwk['n'], $jwk['e'] ) && (string) $jwk['kid'] === (string) $kid ) {
				return self::jwk_to_pem( (string) $jwk['n'], (string) $jwk['e'] );
			}
		}
		return null;
	}

	/**
	 * Fetch Google's key set and cache it per Cache-Control max-age.
	 *
	 * @return array|false
	 */
	private static function fetch_keys() {
		$response = wp_remote_get( self::JWKS_URL, array( 'timeout' => 10 ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['keys'] ) || ! is_array( $body['keys'] ) ) {
			return false;
		}
		$ttl     = HOUR_IN_SECONDS;
		$control = (string) wp_remote_retrieve_header( $response, 'cache-control' );
		if ( preg_match( '/max-age=(\d+)/', $control, $m ) ) {
			$ttl = max( 300, min( DAY_IN_SECONDS, (int) $m[1] ) );
		}
		set_transient( self::JWKS_TRANSIENT, $body['keys'], $ttl );
		return $body['keys'];
	}

	/**
	 * Base64url decode.
	 *
	 * @param string $data Data.
	 * @return string
	 */
	public static function b64url_decode( $data ) {
		$data = strtr( (string) $data, '-_', '+/' );
		$pad  = strlen( $data ) % 4;
		if ( $pad ) {
			$data .= str_repeat( '=', 4 - $pad );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding a JWT segment, required by the JWT format (RFC 7519).
		$out = base64_decode( $data, true );
		return false === $out ? '' : $out;
	}

	/**
	 * Base64url encode.
	 *
	 * @param string $data Data.
	 * @return string
	 */
	public static function b64url_encode( $data ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding a PKCE challenge, required by RFC 7636.
		return rtrim( strtr( base64_encode( (string) $data ), '+/', '-_' ), '=' );
	}

	/**
	 * Build a PEM SubjectPublicKeyInfo from an RSA JWK modulus/exponent.
	 *
	 * @param string $n Base64url modulus.
	 * @param string $e Base64url exponent.
	 * @return string
	 */
	public static function jwk_to_pem( $n, $e ) {
		$mod = self::b64url_decode( $n );
		$exp = self::b64url_decode( $e );
		if ( '' === $mod || '' === $exp ) {
			return '';
		}
		if ( ord( $mod[0] ) > 0x7f ) {
			$mod = "\x00" . $mod;
		}
		if ( ord( $exp[0] ) > 0x7f ) {
			$exp = "\x00" . $exp;
		}
		$mod_der = "\x02" . self::der_len( strlen( $mod ) ) . $mod;
		$exp_der = "\x02" . self::der_len( strlen( $exp ) ) . $exp;
		$rsa     = "\x30" . self::der_len( strlen( $mod_der . $exp_der ) ) . $mod_der . $exp_der;
		$bits    = "\x03" . self::der_len( strlen( $rsa ) + 1 ) . "\x00" . $rsa;
		$alg     = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
		$spki    = "\x30" . self::der_len( strlen( $alg . $bits ) ) . $alg . $bits;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM armour for a public key.
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $spki ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	}

	/**
	 * DER length encoding.
	 *
	 * @param int $len Length.
	 * @return string
	 */
	private static function der_len( $len ) {
		if ( $len < 128 ) {
			return chr( $len );
		}
		$bytes = ltrim( pack( 'N', $len ), "\x00" );
		return chr( 0x80 | strlen( $bytes ) ) . $bytes;
	}
}
