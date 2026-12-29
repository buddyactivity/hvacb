<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/** Encrypted, per-business authenticated Web Push device subscriptions. */
final class PushDevices {
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_notification_devices';
	}

	private static function secret(): string {
		return hash( 'sha256', 'hvacb-webpush-device-v1:' . wp_salt( 'auth' ), true );
	}

	private static function encrypt( string $plaintext ): string {
		if ( ! function_exists( 'openssl_encrypt' ) ) { return '';
		}
		$iv = random_bytes( 12 );
		$tag = '';
		$cipher = openssl_encrypt( $plaintext, 'aes-256-gcm', self::secret(), OPENSSL_RAW_DATA,
			$iv, $tag, 'hvacb-webpush-v1' );
		return false === $cipher ? '' : base64_encode( $iv . $tag . $cipher );
	}

	private static function decrypt( string $encoded ): string {
		if ( ! function_exists( 'openssl_decrypt' ) ) { return '';
		}
		$packed = base64_decode( $encoded, true );
		if ( false === $packed || strlen( $packed ) < 29 ) { return '';
		}
		$plain = openssl_decrypt( substr( $packed, 28 ), 'aes-256-gcm',
			self::secret(), OPENSSL_RAW_DATA, substr( $packed, 0, 12 ),
			substr( $packed, 12, 16 ), 'hvacb-webpush-v1' );
		return false === $plain ? '' : $plain;
	}

	private static function url_safe( string $url ): bool {
		if ( strlen( $url ) < 25 || strlen( $url ) > 2048 ||
			preg_match( '/[\x00-\x20]/', $url ) ) { return false;
		}
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || 'https' !== strtolower( (string) ( $p['scheme'] ?? '' ) ) ||
			! empty( $p['user'] ) || ! empty( $p['pass'] ) || ! empty( $p['fragment'] ) ||
			( isset( $p['port'] ) && 443 !== (int) $p['port'] ) ) { return false;
		}
		$host = strtolower( (string) ( $p['host'] ?? '' ) );
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) { return false;
		}
		// Vetted browser push relay hosts. Never issue arbitrary outbound HTTP
		// to a URL submitted by a visitor (SSRF protection).
		return in_array( $host, array(
			'fcm.googleapis.com',
			'fcmregistrations.googleapis.com',
			'updates.push.services.mozilla.com',
			'web.push.apple.com',
			'wns.windows.com',
		), true ) ||
			(bool) preg_match( '/^[a-z0-9-]+\.push\.apple\.com$/D', $host ) ||
			(bool) preg_match( '/^[a-z0-9-]+\.notify\.windows\.com$/D', $host );
	}

	private static function valid_key( string $value, int $bytes ): bool {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{10,150}$/D', $value ) ) { return false;
		}
		$decoded = base64_decode( strtr( $value, '-_', '+/' ) .
			str_repeat( '=', ( 4 - strlen( $value ) % 4 ) % 4 ), true );
		return false !== $decoded && strlen( $decoded ) === $bytes;
	}

	public static function store( int $uid, array $subscription ): array {
		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $principal ) { return array( 'ok' => false, 'error' => 'identity_not_verified' );
		}
		if ( ! PushConfiguration::ready() ) { return array( 'ok' => false, 'error' => 'push_not_ready' );
		}
		$endpoint = trim( (string) ( $subscription['endpoint'] ?? '' ) );
		$keys = isset( $subscription['keys'] ) && is_array( $subscription['keys'] ) ? $subscription['keys'] : array();
		$p256dh = (string) ( $keys['p256dh'] ?? '' );
		$auth = (string) ( $keys['auth'] ?? '' );
		if ( ! self::url_safe( $endpoint ) || ! self::valid_key( $p256dh, 65 ) ||
			! self::valid_key( $auth, 16 ) ) { return array( 'ok' => false, 'error' => 'invalid_subscription' );
		}
		$encoded_endpoint = self::encrypt( $endpoint );
		$json_keys = wp_json_encode( array( 'p256dh' => $p256dh, 'auth' => $auth ) );
		if ( ! is_string( $json_keys ) ) { return array( 'ok' => false, 'error' => 'invalid_subscription' );
		}
		$encoded_keys = self::encrypt( $json_keys );
		if ( '' === $encoded_endpoint || '' === $encoded_keys ) {
			return array( 'ok' => false, 'error' => 'encryption_unavailable' );
		}

		global $wpdb;
		$table = self::table();
		$business_id = (int) $principal['business_id'];
		$hash = hash( 'sha256', $endpoint );
		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT id,business_id,recipient_user_id FROM {$table} WHERE endpoint_hash=%s LIMIT 1",
			$hash
		), ARRAY_A );
		// Bound subscription churn and per-user footprint. A phone changing
		// accounts transfers its one endpoint to the newly verified account.
		if ( ! $existing ) {
			$count = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE business_id=%d AND recipient_user_id=%d AND status='active'",
				$business_id, $uid
			) );
			if ( $count >= 5 ) { return array( 'ok' => false, 'error' => 'device_limit' );
			}
		}
		$now = current_time( 'mysql', true );
		$result = $wpdb->query( $wpdb->prepare(
			"INSERT INTO {$table}
			(business_id,recipient_user_id,recipient_type,endpoint_hash,endpoint_ciphertext,keys_ciphertext,status,created_at,updated_at)
			VALUES (%d,%d,%s,%s,%s,%s,'active',%s,%s)
			ON DUPLICATE KEY UPDATE business_id=VALUES(business_id),
			recipient_user_id=VALUES(recipient_user_id),recipient_type=VALUES(recipient_type),
			endpoint_ciphertext=VALUES(endpoint_ciphertext),keys_ciphertext=VALUES(keys_ciphertext),
			status='active',created_at=VALUES(created_at),
			updated_at=VALUES(updated_at),revoked_at=NULL",
			$business_id, $uid, (string) $principal['type'],
			$hash, $encoded_endpoint, $encoded_keys, $now, $now
		) );
		if ( false === $result ) { return array( 'ok' => false, 'error' => 'database_failure' );
		}
		$id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE endpoint_hash=%s AND business_id=%d AND recipient_user_id=%d",
			$hash, $business_id, $uid
		) );
		return array( 'ok' => $id > 0, 'id' => $id );
	}

	public static function list_for( int $uid ): array {
		$principal = RecipientAccess::principal_for( $uid );
		if ( ! $principal ) { return array();
		}
		global $wpdb;
		$table = self::table();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id,endpoint_hash,created_at,updated_at FROM {$table}
			WHERE business_id=%d AND recipient_user_id=%d AND recipient_type=%s AND status='active'
			ORDER BY updated_at DESC LIMIT 10",
			(int) $principal['business_id'], $uid, (string) $principal['type']
		), ARRAY_A ) ?: array();
		return array_map( static function ( array $row ) {
			return array( 'id' => (int) $row['id'], 'endpointHash' => (string) $row['endpoint_hash'],
				'registered_at' => (string) $row['created_at'] );
		}, $rows );
	}

	public static function revoke( int $uid, int $device_id ): bool {
		$p = RecipientAccess::principal_for( $uid );
		if ( ! $p || $device_id < 1 ) { return false;
		}
		global $wpdb;
		$table = self::table();
		return 1 === (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET status='revoked',revoked_at=%s,updated_at=%s
			WHERE id=%d AND business_id=%d AND recipient_user_id=%d AND recipient_type=%s",
			current_time( 'mysql', true ), current_time( 'mysql', true ),
			$device_id, (int) $p['business_id'], $uid, (string) $p['type']
		) );
	}

	public static function active_for( int $business_id, int $uid ): array {
		global $wpdb;
		$table = self::table();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id,business_id,recipient_user_id,recipient_type,created_at,endpoint_ciphertext,keys_ciphertext
			FROM {$table} WHERE business_id=%d AND recipient_user_id=%d AND status='active' LIMIT 5",
			$business_id, $uid
		), ARRAY_A ) ?: array();
		$out = array();
		foreach ( $rows as $row ) {
			$endpoint = self::decrypt( (string) $row['endpoint_ciphertext'] );
			$keys = json_decode( self::decrypt( (string) $row['keys_ciphertext'] ), true );
			if ( ! self::url_safe( $endpoint ) || ! is_array( $keys ) ) { continue;
			}
			$out[] = array(
				'id' => (int) $row['id'], 'business_id' => $business_id,
				'recipient_user_id' => $uid, 'recipient_type' => $row['recipient_type'],
				'created_at' => (string) $row['created_at'],
				'subscription' => array( 'endpoint' => $endpoint, 'keys' => $keys ),
			);
		}
		return $out;
	}

	/** Used only after a verified permanent push-relay expiry. */
	public static function expire( int $id ): void {
		global $wpdb;
		$wpdb->update( self::table(), array( 'status' => 'expired', 'revoked_at' => current_time( 'mysql', true ) ),
			array( 'id' => $id ), array( '%s', '%s' ), array( '%d' ) );
	}
}
