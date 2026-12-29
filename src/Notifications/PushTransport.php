<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Sends one encrypted Web Push message to one browser subscription over HTTPS.
 * Encryption and signing live in PushCrypto, which is proven against RFC 8291.
 */
final class PushTransport {

	/**
	 * @param array $device  array( subscription => array( endpoint, keys => array( p256dh, auth ) ) )
	 * @param array $payload title, body, url, icon, tag
	 * @return array{ok:bool,code:string,retry:bool,expired?:bool}
	 */
	public static function send( array $device, array $payload ): array {
		if ( ! PushConfiguration::ready() ) {
			return array( 'ok' => false, 'code' => 'not_configured', 'retry' => false );
		}
		$endpoint = (string) ( $device['subscription']['endpoint'] ?? '' );
		$keys     = $device['subscription']['keys'] ?? array();
		if ( '' === $endpoint || ! is_array( $keys ) ) {
			return array( 'ok' => false, 'code' => 'no_endpoint', 'retry' => false );
		}
		$body = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $body ) || strlen( $body ) > 1300 ) {
			return array( 'ok' => false, 'code' => 'payload_invalid', 'retry' => false );
		}
		$encrypted = PushCrypto::encrypt( $body, PushCrypto::b64u_decode( (string) ( $keys['p256dh'] ?? '' ) ), PushCrypto::b64u_decode( (string) ( $keys['auth'] ?? '' ) ) );
		$pair      = PushKeys::pair();
		$vapid     = $pair ? PushCrypto::vapid_header( $endpoint, PushConfiguration::subject(), $pair ) : null;
		if ( null === $encrypted || null === $vapid ) {
			return array( 'ok' => false, 'code' => 'payload_invalid', 'retry' => false );
		}

		$response = wp_remote_post( $endpoint, array(
			'timeout'     => 10,
			'redirection' => 0,
			'user-agent'  => 'HVACB-WebPush',
			'headers'     => array(
				'Authorization'    => $vapid,
				'Content-Encoding' => 'aes128gcm',
				'Content-Type'     => 'application/octet-stream',
				'TTL'              => '3600',
				'Urgency'          => 'normal',
				// Same tag replaces an older undelivered message instead of stacking.
				'Topic'            => substr( PushCrypto::b64u_encode( hash( 'sha256', (string) ( $payload['tag'] ?? '' ), true ) ), 0, 32 ),
			),
			'body'        => $encrypted,
		) );
		if ( is_wp_error( $response ) ) {
			// Never log the endpoint, headers or body.
			return array( 'ok' => false, 'code' => 'transport_exception', 'retry' => true );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 200 && $status < 300 ) {
			return array( 'ok' => true, 'code' => 'relay_accepted', 'retry' => false );
		}
		if ( 404 === $status || 410 === $status ) {
			return array( 'ok' => false, 'code' => 'subscription_expired', 'retry' => false, 'expired' => true );
		}
		return array( 'ok' => false, 'code' => 'relay_http_' . $status, 'retry' => 429 === $status || $status >= 500 );
	}
}
