<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Web Push message encryption (RFC 8291, aes128gcm) and VAPID signing (RFC 8292)
 * using only PHP's own OpenSSL and hash functions. No library, no WordPress calls,
 * so it can be proven against the RFC's published worked example (tests/push-crypto.php).
 *
 * This assembles standard primitives (ECDH P-256, HKDF-SHA256, AES-128-GCM,
 * ECDSA P-256); it implements none of them.
 */
final class PushCrypto {

	/** Fixed DER prefix of a P-256 SubjectPublicKeyInfo; the 65-byte point follows. */
	const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

	/** Fixed DER parts of a P-256 ECPrivateKey: before the 32-byte secret, and between it and the 65-byte point. */
	const PRIV_HEAD = '30770201010420';
	const PRIV_MID  = 'a00a06082a8648ce3d030107a14403420004';

	public static function b64u_encode( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	public static function b64u_decode( string $text ): string {
		$text = strtr( $text, '-_', '+/' );
		$pad  = strlen( $text ) % 4;
		if ( $pad ) {
			$text .= str_repeat( '=', 4 - $pad );
		}
		$raw = base64_decode( $text, true );
		return false === $raw ? '' : $raw;
	}

	/** @return array{private:string,public:string}|null raw 32-byte secret and raw 65-byte uncompressed point */
	public static function generate_keypair(): ?array {
		$key = openssl_pkey_new( array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ) );
		if ( ! $key ) {
			return null;
		}
		$ec = openssl_pkey_get_details( $key )['ec'] ?? null;
		if ( ! $ec || empty( $ec['d'] ) || empty( $ec['x'] ) || empty( $ec['y'] ) ) {
			return null;
		}
		return array(
			'private' => str_pad( $ec['d'], 32, "\0", STR_PAD_LEFT ),
			'public'  => "\x04" . str_pad( $ec['x'], 32, "\0", STR_PAD_LEFT ) . str_pad( $ec['y'], 32, "\0", STR_PAD_LEFT ),
		);
	}

	private static function pem( string $label, string $der ): string {
		return "-----BEGIN {$label}-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END {$label}-----\n";
	}

	/** @return \OpenSSLAsymmetricKey|false */
	private static function public_resource( string $point ) {
		if ( 65 !== strlen( $point ) || "\x04" !== $point[0] ) {
			return false;
		}
		return openssl_pkey_get_public( self::pem( 'PUBLIC KEY', hex2bin( self::SPKI_PREFIX ) . $point ) );
	}

	/** @return \OpenSSLAsymmetricKey|false */
	private static function private_resource( string $secret, string $point ) {
		if ( 32 !== strlen( $secret ) || 65 !== strlen( $point ) ) {
			return false;
		}
		// The point is already the full 0x04 || X || Y, so the fixed middle part ends before the 0x04 it carries.
		$der = hex2bin( self::PRIV_HEAD ) . $secret . hex2bin( substr( self::PRIV_MID, 0, -2 ) ) . $point;
		return openssl_pkey_get_private( self::pem( 'EC PRIVATE KEY', $der ) );
	}

	/**
	 * Encrypt one message for one subscription.
	 *
	 * @param string     $payload   plaintext (at most 3993 bytes in a single record)
	 * @param string     $ua_public raw 65-byte p256dh key of the browser
	 * @param string     $auth      raw 16-byte auth secret of the browser
	 * @param string|null $salt     16 bytes; random when null (fixed only by the test)
	 * @param array|null  $as_pair  sender key pair; fresh when null (fixed only by the test)
	 * @return string|null the complete request body, or null when the inputs are not usable
	 */
	public static function encrypt( string $payload, string $ua_public, string $auth, ?string $salt = null, ?array $as_pair = null ): ?string {
		if ( 16 !== strlen( $auth ) || strlen( $payload ) > 3993 ) {
			return null;
		}
		$ua_key = self::public_resource( $ua_public );
		$as     = $as_pair ?? self::generate_keypair();
		if ( ! $ua_key || ! $as ) {
			return null;
		}
		$as_key = self::private_resource( $as['private'], $as['public'] );
		if ( ! $as_key ) {
			return null;
		}
		$shared = openssl_pkey_derive( $ua_key, $as_key, 32 );
		if ( ! is_string( $shared ) || 32 !== strlen( $shared ) ) {
			return null;
		}
		$salt = $salt ?? random_bytes( 16 );
		if ( 16 !== strlen( $salt ) ) {
			return null;
		}

		// RFC 8291 section 3.4: the auth secret mixes the shared secret with both public keys.
		$ikm   = hash_hkdf( 'sha256', $shared, 32, "WebPush: info\0" . $ua_public . $as['public'], $auth );
		// RFC 8188: content encryption key and nonce from that IKM and the record salt.
		$cek   = hash_hkdf( 'sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt );
		$nonce = hash_hkdf( 'sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt );

		$tag    = '';
		$cipher = openssl_encrypt( $payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16 );
		if ( false === $cipher ) {
			return null;
		}
		// Header: salt, record size (4096), key id length, key id (the sender's public key).
		return $salt . pack( 'N', 4096 ) . chr( 65 ) . $as['public'] . $cipher . $tag;
	}

	/** Test helper: the inverse of encrypt(), as the browser would do it. Null when it does not authenticate. */
	public static function decrypt( string $body, string $ua_secret, string $ua_public, string $auth ): ?string {
		if ( strlen( $body ) < 86 + 17 ) {
			return null;
		}
		$salt      = substr( $body, 0, 16 );
		$id_len    = ord( $body[20] );
		$as_public = substr( $body, 21, $id_len );
		$rest      = substr( $body, 21 + $id_len );
		$cipher    = substr( $rest, 0, -16 );
		$tag       = substr( $rest, -16 );
		$ua_key    = self::private_resource( $ua_secret, $ua_public );
		$as_key    = self::public_resource( $as_public );
		if ( ! $ua_key || ! $as_key ) {
			return null;
		}
		$shared = openssl_pkey_derive( $as_key, $ua_key, 32 );
		$ikm    = hash_hkdf( 'sha256', (string) $shared, 32, "WebPush: info\0" . $ua_public . $as_public, $auth );
		$cek    = hash_hkdf( 'sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt );
		$nonce  = hash_hkdf( 'sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt );
		$plain  = openssl_decrypt( $cipher, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag );
		if ( false === $plain || '' === $plain ) {
			return null;
		}
		return substr( $plain, 0, -1 ); // drop the 0x02 end-of-message delimiter
	}

	/** Can this server do every step? A real encrypt and decrypt with throwaway keys; used to show an honest status. */
	public static function self_test(): bool {
		if ( ! function_exists( 'openssl_pkey_derive' ) || ! function_exists( 'hash_hkdf' ) ) {
			return false;
		}
		$browser = self::generate_keypair();
		$site    = self::generate_keypair();
		if ( ! $browser || ! $site ) {
			return false;
		}
		$auth = random_bytes( 16 );
		$body = self::encrypt( 'ok', $browser['public'], $auth );
		return null !== $body
			&& 'ok' === self::decrypt( $body, $browser['private'], $browser['public'], $auth )
			&& null !== self::vapid_header( 'https://push.example/x', 'mailto:a@b.test', $site );
	}

	/** ECDSA signatures come out of OpenSSL as DER; JWT ES256 wants the raw 64-byte R || S. */
	private static function der_to_raw( string $der ): ?string {
		if ( strlen( $der ) < 8 || "\x30" !== $der[0] ) {
			return null;
		}
		$offset = ( ord( $der[1] ) & 0x80 ) ? 2 + ( ord( $der[1] ) & 0x7f ) : 2;
		$parts  = array();
		for ( $i = 0; $i < 2; $i++ ) {
			if ( "\x02" !== ( $der[ $offset ] ?? '' ) ) {
				return null;
			}
			$len      = ord( $der[ $offset + 1 ] );
			$int      = substr( $der, $offset + 2, $len );
			$parts[]  = str_pad( ltrim( $int, "\0" ), 32, "\0", STR_PAD_LEFT );
			$offset  += 2 + $len;
		}
		return 32 === strlen( $parts[0] ) && 32 === strlen( $parts[1] ) ? $parts[0] . $parts[1] : null;
	}

	/**
	 * The VAPID Authorization header value for one push service.
	 *
	 * @param string   $endpoint subscription endpoint (only its origin is signed)
	 * @param string   $subject  mailto: or https: contact for the push service
	 * @param array    $pair     raw keys: array( private => 32 bytes, public => 65 bytes )
	 * @param int|null $now      unix time; only the test fixes it
	 */
	public static function vapid_header( string $endpoint, string $subject, array $pair, ?int $now = null ): ?string {
		$parts = parse_url( $endpoint );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) || 'https' !== $parts['scheme'] ) {
			return null;
		}
		$audience = 'https://' . $parts['host'] . ( ! empty( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$header   = self::b64u_encode( '{"typ":"JWT","alg":"ES256"}' );
		$claims   = self::b64u_encode( json_encode( array( 'aud' => $audience, 'exp' => ( $now ?? time() ) + 12 * 3600, 'sub' => $subject ), JSON_UNESCAPED_SLASHES ) );
		$key      = self::private_resource( (string) ( $pair['private'] ?? '' ), (string) ( $pair['public'] ?? '' ) );
		if ( ! $key ) {
			return null;
		}
		$der = '';
		if ( ! openssl_sign( $header . '.' . $claims, $der, $key, OPENSSL_ALGO_SHA256 ) ) {
			return null;
		}
		$raw = self::der_to_raw( $der );
		if ( null === $raw ) {
			return null;
		}
		return 'vapid t=' . $header . '.' . $claims . '.' . self::b64u_encode( $raw ) . ', k=' . self::b64u_encode( $pair['public'] );
	}
}
