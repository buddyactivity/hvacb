<?php
namespace HVACB\Admin\Bookings;

use HVACB\Automation\WorkflowEvents;

defined( 'ABSPATH' ) || exit;

/**
 * Optional Before / After photos on a booking (Booking rules > Other rules > photos switch, off by default).
 *
 * Photos are private: they live in uploads/hvacb-private/bookings/<id>/ behind a deny-all rule, and are only
 * served through the booking endpoint to someone who can see that booking. Each upload is checked as a real
 * image, turned upright, shrunk to 1600 px on the long side and saved again as a JPEG, which also removes
 * location data. The file name holds the kind and time, so no extra table is needed; who added or removed a
 * photo is written to the booking history.
 */
final class BookingPhotos {
	const KEY        = 'photos_enabled';
	const KINDS      = array( 'before', 'after' );
	const MAX_BYTES  = 8388608;
	const MAX_EDGE   = 1600;
	const MAX_TOTAL  = 24;
	const MAX_BATCH  = 6;
	const NAME_REGEX = '/^(before|after)-(\d{10})-[a-f0-9]{8}\.jpg$/';

	public static function enabled(): bool {
		$o = get_option( 'hvacb_booking', array() );
		return is_array( $o ) && ! empty( $o[ self::KEY ] );
	}

	/** Real jobs only: not enquiries, tests or failed bookings. */
	public static function applies( array $b ): bool {
		return 'success' === (string) ( $b['status'] ?? '' ) && empty( $b['is_enquiry'] ) && empty( $b['is_test'] );
	}

	/** Only a manager or owner removes photos; a team member's own login never does. */
	public static function can_remove(): bool {
		return ! Scope::is_team_member();
	}

	private static function dir( int $id, bool $create ): string {
		$u    = wp_upload_dir( null, false );
		$base = trailingslashit( (string) $u['basedir'] ) . 'hvacb-private';
		$dir  = $base . '/bookings/' . $id;
		if ( $create && ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			// Never directly reachable from the web, on Apache or LiteSpeed.
			@file_put_contents( $base . '/.htaccess', "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@file_put_contents( $base . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		return is_dir( $dir ) || $create ? $dir : '';
	}

	/** @return array<int,array{file:string,kind:string,time:int}> newest first */
	public static function photos( int $id ): array {
		$dir = self::dir( $id, false );
		$out = array();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return $out;
		}
		foreach ( (array) scandir( $dir ) as $f ) {
			if ( preg_match( self::NAME_REGEX, (string) $f, $m ) ) {
				$out[] = array( 'file' => (string) $f, 'kind' => $m[1], 'time' => (int) $m[2] );
			}
		}
		usort( $out, static function ( $a, $b ) { return $b['time'] <=> $a['time'] ?: strcmp( $b['file'], $a['file'] ); } );
		return $out;
	}

	/** @return int|\WP_Error number of photos added from a normal form upload */
	public static function add( array $b, array $files, string $kind, int $user ) {
		if ( ! self::enabled() || ! self::applies( $b ) ) {
			return new \WP_Error( 'photos_off', __( 'Photos are not available for this booking.', 'hvacb' ) );
		}
		$names = isset( $files['name'] ) && is_array( $files['name'] ) ? $files['name'] : array();
		if ( ! $names ) {
			return new \WP_Error( 'photos_none', __( 'Choose at least one photo.', 'hvacb' ) );
		}
		$added = 0;
		$first = null;
		foreach ( array_slice( array_keys( $names ), 0, self::MAX_BATCH ) as $i ) {
			$code = (int) ( $files['error'][ $i ] ?? UPLOAD_ERR_NO_FILE );
			if ( UPLOAD_ERR_NO_FILE === $code ) {
				continue;
			}
			if ( UPLOAD_ERR_OK !== $code ) {
				$first = $first ?: new \WP_Error( 'photos_upload', __( 'A photo could not be uploaded. It may be too large.', 'hvacb' ) );
				continue;
			}
			$tmp = (string) ( $files['tmp_name'][ $i ] ?? '' );
			if ( '' === $tmp || ! is_uploaded_file( $tmp ) ) {
				continue;
			}
			$r = self::ingest( $b, $tmp, $kind, $user );
			if ( is_wp_error( $r ) ) {
				$first = $first ?: $r;
			} else {
				++$added;
			}
		}
		if ( $added > 0 ) {
			return $added;
		}
		return $first ?: new \WP_Error( 'photos_none', __( 'Choose at least one photo.', 'hvacb' ) );
	}

	/** Check, straighten, shrink and store one image file. @return string|\WP_Error the stored file name */
	public static function ingest( array $b, string $tmp, string $kind, int $user ) {
		$id = (int) $b['id'];
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return new \WP_Error( 'photos_kind', __( 'Choose Before or After.', 'hvacb' ) );
		}
		if ( count( self::photos( $id ) ) >= self::MAX_TOTAL ) {
			return new \WP_Error( 'photos_full', __( 'This booking already has the maximum number of photos.', 'hvacb' ) );
		}
		$size = (int) @filesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $size < 1 || $size > self::MAX_BYTES ) {
			return new \WP_Error( 'photos_size', __( 'Each photo must be under 8 MB.', 'hvacb' ) );
		}
		$info = @getimagesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$ok   = is_array( $info ) && in_array( (int) $info[2], array( IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP ), true ) && $info[0] > 0 && $info[1] > 0 && $info[0] * $info[1] <= 60000000;
		if ( ! $ok ) {
			return new \WP_Error( 'photos_type', __( 'Only JPEG, PNG or WebP photos can be added.', 'hvacb' ) );
		}
		$dir = self::dir( $id, true );
		if ( '' === $dir || ! is_dir( $dir ) || ! is_writable( $dir ) ) {
			return new \WP_Error( 'photos_dir', __( 'The photo folder could not be created.', 'hvacb' ) );
		}
		// The editor picks its format from the file extension, so work on a temporary copy that has one.
		$ext  = IMAGETYPE_PNG === (int) $info[2] ? 'png' : ( IMAGETYPE_WEBP === (int) $info[2] ? 'webp' : 'jpg' );
		$work = $dir . '/tmp-' . wp_generate_password( 10, false, false ) . '.' . $ext;
		if ( ! @copy( $tmp, $work ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new \WP_Error( 'photos_dir', __( 'The photo could not be saved.', 'hvacb' ) );
		}
		$name = $kind . '-' . time() . '-' . substr( bin2hex( random_bytes( 4 ) ), 0, 8 ) . '.jpg';
		$dest = $dir . '/' . $name;
		$ed   = wp_get_image_editor( $work );
		if ( is_wp_error( $ed ) ) {
			@unlink( $work ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new \WP_Error( 'photos_type', __( 'That photo could not be read.', 'hvacb' ) );
		}
		if ( IMAGETYPE_JPEG === (int) $info[2] && function_exists( 'exif_read_data' ) ) {
			$exif  = @exif_read_data( $work ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$turns = array( 3 => 180, 6 => -90, 8 => 90 );
			$o     = is_array( $exif ) ? (int) ( $exif['Orientation'] ?? 1 ) : 1;
			if ( isset( $turns[ $o ] ) ) {
				$ed->rotate( $turns[ $o ] );
			}
		}
		$size_now = $ed->get_size();
		if ( is_array( $size_now ) && max( (int) $size_now['width'], (int) $size_now['height'] ) > self::MAX_EDGE ) {
			$ed->resize( self::MAX_EDGE, self::MAX_EDGE, false );
		}
		$ed->set_quality( 82 );
		$saved = $ed->save( $dest, 'image/jpeg' );
		@unlink( $work ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( is_wp_error( $saved ) || ! is_file( $dest ) ) {
			@unlink( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new \WP_Error( 'photos_save', __( 'The photo could not be saved.', 'hvacb' ) );
		}
		$u = get_userdata( $user );
		WorkflowEvents::log( $b, 'photo_added',
			'before' === $kind ? __( 'Before photo added', 'hvacb' ) : __( 'After photo added', 'hvacb' ),
			/* translators: %s: name */ sprintf( __( 'Added by %s.', 'hvacb' ), $u ? $u->display_name : __( 'a team member', 'hvacb' ) ), $name );
		return $name;
	}

	/** @return true|\WP_Error */
	public static function remove( array $b, string $file, int $user ) {
		if ( ! self::can_remove() || ! current_user_can( 'hvacb_manage_bookings' ) ) {
			return new \WP_Error( 'photos_denied', __( 'Only a manager can remove photos.', 'hvacb' ) );
		}
		if ( ! preg_match( self::NAME_REGEX, $file ) ) {
			return new \WP_Error( 'photos_missing', __( 'Photo not found.', 'hvacb' ) );
		}
		$path = self::dir( (int) $b['id'], false ) . '/' . $file;
		if ( ! is_file( $path ) || ! @unlink( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new \WP_Error( 'photos_missing', __( 'Photo not found.', 'hvacb' ) );
		}
		$u = get_userdata( $user );
		WorkflowEvents::log( $b, 'photo_removed', __( 'Photo removed', 'hvacb' ),
			/* translators: %s: name */ sprintf( __( 'Removed by %s.', 'hvacb' ), $u ? $u->display_name : __( 'a manager', 'hvacb' ) ), $file );
		return true;
	}

	/** Send one photo to someone who may see the booking, then stop. */
	public static function serve( array $b, string $file ): void {
		$path = preg_match( self::NAME_REGEX, $file ) ? self::dir( (int) $b['id'], false ) . '/' . $file : '';
		if ( ! self::enabled() || '' === $path || ! is_file( $path ) ) {
			wp_die( esc_html__( 'Photo not found.', 'hvacb' ), 404 );
		}
		nocache_headers();
		header( 'Content-Type: image/jpeg' );
		header( 'Content-Length: ' . (int) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, max-age=3600' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	private static function url( int $id, string $file ): string {
		return add_query_arg( array(
			'action'   => BookingActions::HOOK,
			'booking'  => $id,
			'do'       => 'photo_view',
			'file'     => $file,
			'_wpnonce' => wp_create_nonce( BookingActions::nonce( $id, 'photo_view' ) ),
		), admin_url( 'admin-post.php' ) );
	}

	/** The card on the booking page. Draws nothing when the feature is off. */
	public static function card( array $b ): void {
		if ( ! self::enabled() || ! self::applies( $b ) ) {
			return;
		}
		$id     = (int) $b['id'];
		$all    = self::photos( $id );
		$remove = self::can_remove() && current_user_can( 'hvacb_manage_bookings' );
		$label  = array( 'before' => __( 'Before', 'hvacb' ), 'after' => __( 'After', 'hvacb' ) );
		echo '<section class="hvacb-card hvacb-bp-photos" id="hvacb-photos"><h2>' . esc_html__( 'Before and after photos', 'hvacb' ) . '</h2>';
		echo '<p class="hvacb-cell-sub">' . esc_html__( 'Private to your team. Photos are shrunk when added and never shown to the customer.', 'hvacb' ) . '</p>';
		echo '<div class="hvacb-bp-photo-cols">';
		foreach ( self::KINDS as $kind ) {
			echo '<div><h3>' . esc_html( $label[ $kind ] ) . '</h3><div class="hvacb-bp-photo-grid">';
			$n = 0;
			foreach ( $all as $p ) {
				if ( $p['kind'] !== $kind ) {
					continue;
				}
				++$n;
				$src = esc_url( self::url( $id, $p['file'] ) );
				echo '<figure><a href="' . $src . '" target="_blank" rel="noopener"><img src="' . $src . '" alt="' . esc_attr( sprintf( /* translators: %s: Before or After */ __( '%s photo', 'hvacb' ), $label[ $kind ] ) ) . '" loading="lazy"></a>';
				if ( $remove ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'' . esc_js( __( 'Remove this photo?', 'hvacb' ) ) . '\');">'
						. '<input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . $id . '"><input type="hidden" name="do" value="photo_delete"><input type="hidden" name="file" value="' . esc_attr( $p['file'] ) . '">'
						. '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( BookingActions::nonce( $id, 'photo_delete' ) ) ) . '">'
						. '<button type="submit" class="button-link">' . esc_html__( 'Remove', 'hvacb' ) . '</button></form>';
				}
				echo '</figure>';
			}
			if ( 0 === $n ) {
				echo '<p class="hvacb-cell-sub">' . esc_html__( 'None yet', 'hvacb' ) . '</p>';
			}
			echo '</div></div>';
		}
		echo '</div>';
		if ( count( $all ) < self::MAX_TOTAL ) {
			echo '<form method="post" enctype="multipart/form-data" class="hvacb-bp-photo-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . $id . '"><input type="hidden" name="do" value="photo_add">';
			echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( BookingActions::nonce( $id, 'photo_add' ) ) ) . '">';
			echo '<label><input type="radio" name="kind" value="before" checked> ' . esc_html( $label['before'] ) . '</label> <label><input type="radio" name="kind" value="after"> ' . esc_html( $label['after'] ) . '</label> ';
			echo '<input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple aria-label="' . esc_attr__( 'Photos', 'hvacb' ) . '"> ';
			echo '<button type="submit" class="button button-primary">' . esc_html__( 'Add photos', 'hvacb' ) . '</button></form>';
		}
		echo '</section>';
	}
}
