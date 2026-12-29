<?php
namespace HVACB\Marketing;

use HVACB\Core\BusinessContext;
use HVACB\Catalogue\BookableCatalogue;

defined( 'ABSPATH' ) || exit;

/**
 * Smart Audiences 2.0: HVACB owns business meaning, MailerPress Pro owns the
 * dynamic segment records and evaluates membership. Never sends email.
 */
final class AudienceEngine {
	const OPTION   = 'hvacb_smart_audiences_v1';
	const REGISTRY = 'hvacb_smart_audience_registry_v1';
	const STATUS   = 'hvacb_smart_audience_status_v1';
	const LOCK     = 'hvacb_smart_audience_sync_lock_v1';

	public static function defaults(): array {
		$currency = strtoupper( (string) BusinessContext::get()->getCurrency() );
		$inr = 'INR' === $currency;
		return array(
			'enabled' => array(),
			'facets' => array(),
			'custom' => array(),
			'cycles' => array(),
			'recent_days' => 30,
			'lapsed_days' => 90,
			'dormant_days' => 180,
			'frequent_bookings' => 4,
			'high_spend' => $inr ? 10000 : 250,
			'vip_spend' => $inr ? 25000 : 750,
		);
	}

	public static function config(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	public static function products(): array {
		$rows = get_posts( array( 'post_type' => BookableCatalogue::POST_TYPE, 'post_status' => 'publish',
			'numberposts' => 200, 'orderby' => 'title', 'order' => 'ASC' ) );
		$out = array();
		foreach ( $rows as $post ) { $out[ (int) $post->ID ] = (string) $post->post_title;
		}
		return $out;
	}

	public static function categories(): array {
		$terms = get_terms( array( 'taxonomy' => BookableCatalogue::TAXONOMY, 'hide_empty' => false ) );
		$out = array();
		if ( ! is_wp_error( $terms ) && is_array( $terms ) ) {
			foreach ( $terms as $term ) { $out[ (int) $term->term_id ] = (string) $term->name;
			}
		}
		return $out;
	}

	private static function field( string $key, string $operator, $value ): array {
		return array( 'field' => 'custom_field', 'field_key' => $key, 'operator' => $operator, 'value' => (string) $value );
	}

	/** Presets have short labels and one unambiguous eligibility rule. */
	public static function presets( ?array $cfg = null ): array {
		$c = $cfg ?: self::config();
		$f = array( __CLASS__, 'field' );
		return array(
			'first_time' => array( 'title' => 'First-time customers', 'group' => 'Lifecycle', 'detail' => 'Customers with exactly one successful booking.', 'rules' => array( $f( 'total_bookings', 'equals', 1 ) ) ),
			'returning' => array( 'title' => 'Returning customers', 'group' => 'Lifecycle', 'detail' => 'Customers with two or more successful bookings.', 'rules' => array( $f( 'total_bookings', 'greater_than_or_equals', 2 ) ) ),
			'recent_visit' => array( 'title' => 'Recently served', 'group' => 'Lifecycle', 'detail' => 'Completed service within the recent-visit window.', 'rules' => array( $f( 'days_since_last_visit', 'less_than_or_equals', (int) $c['recent_days'] ) ) ),
			'inactive' => array( 'title' => 'Customers to re-engage', 'group' => 'Lifecycle', 'detail' => 'Last completed service is past your inactivity threshold; no upcoming appointment.', 'rules' => array( $f( 'days_since_last_visit', 'greater_than_or_equals', (int) $c['lapsed_days'] ), $f( 'has_upcoming_booking', 'equals', 'no' ) ) ),
			'dormant' => array( 'title' => 'Long-absent customers', 'group' => 'Lifecycle', 'detail' => 'Extended inactivity without an upcoming booking.', 'rules' => array( $f( 'days_since_last_visit', 'greater_than_or_equals', (int) $c['dormant_days'] ), $f( 'has_upcoming_booking', 'equals', 'no' ) ) ),
			'frequent' => array( 'title' => 'Frequent customers', 'group' => 'Customer value', 'detail' => 'Customers with many successful bookings.', 'rules' => array( $f( 'total_bookings', 'greater_than_or_equals', (int) $c['frequent_bookings'] ) ) ),
			'high_value' => array( 'title' => 'High-value customers', 'group' => 'Customer value', 'detail' => 'Received spending above your configurable threshold.', 'rules' => array( $f( 'total_spend_received', 'greater_than_or_equals', (float) $c['high_spend'] ) ) ),
			'vip' => array( 'title' => 'VIP customers', 'group' => 'Customer value', 'detail' => 'Received spending above your VIP threshold.', 'rules' => array( $f( 'total_spend_received', 'greater_than_or_equals', (float) $c['vip_spend'] ) ) ),
			'ready_to_rebook' => array( 'title' => 'Due for a repeat service', 'group' => 'Service interests', 'detail' => 'A completed service is due again based on a return cycle explicitly configured below.', 'rules' => array( $f( 'due_service_ids', 'contains', '|' ) ) ),
			'overdue_service' => array( 'title' => 'Overdue for a repeat service', 'group' => 'Service interests', 'detail' => 'A completed service has passed its configured return cycle; excludes existing upcoming bookings for that service.', 'rules' => array( $f( 'overdue_service_ids', 'contains', '|' ) ) ),
			'points_holders' => array( 'title' => 'Customers with points', 'group' => 'Plans and loyalty', 'detail' => 'Customers with an available points balance.', 'rules' => array( $f( 'loyalty_points_balance', 'greater_than', 0 ) ) ),
			'referral_advocates' => array( 'title' => 'Successful referrers', 'group' => 'Plans and loyalty', 'detail' => 'Customers who have one or more qualified referrals.', 'rules' => array( $f( 'qualified_referrals', 'greater_than', 0 ) ) ),
			'plan_members' => array( 'title' => 'Customers with plan visits', 'group' => 'Plans and loyalty', 'detail' => 'Service-plan members with usable visits remaining.', 'rules' => array( $f( 'plan_units_left', 'greater_than', 0 ) ) ),
			'plan_renewal' => array( 'title' => 'Plan renewal due', 'group' => 'Plans and loyalty', 'detail' => 'A plan is in its existing renewal window.', 'rules' => array( $f( 'plan_renewal', 'equals', 'yes' ) ) ),
			'upcoming' => array( 'title' => 'Upcoming appointment', 'group' => 'Booking activity', 'detail' => 'Customer already has a future booking; useful for suppressing repeat reminders.', 'rules' => array( $f( 'has_upcoming_booking', 'equals', 'yes' ) ) ),
			'online' => array( 'title' => 'Online customers', 'group' => 'Booking activity', 'detail' => 'Latest qualifying booking came from the online flow.', 'rules' => array( $f( 'booking_source', 'equals', 'Online' ) ) ),
			'walk_in' => array( 'title' => 'Direct / walk-in customers', 'group' => 'Booking activity', 'detail' => 'Latest qualifying booking was entered as walk-in.', 'rules' => array( $f( 'booking_source', 'equals', 'Walk-in' ) ) ),
			'engaged' => array( 'title' => 'Highly engaged subscribers', 'group' => 'Engagement', 'detail' => 'Marketing considers the subscriber highly engaged.', 'rules' => array( array( 'field' => 'engagement_status', 'operator' => 'is', 'value' => 'highly_engaged' ) ) ),
		);
	}

	public static function catalogue( ?array $cfg = null ): array {
		$c = $cfg ?: self::config();
		$defs = self::presets( $c );
		$products = self::products();
		$cats = self::categories();
		foreach ( array_unique( (array) $c['facets'] ) as $key ) {
			$key = sanitize_key( (string) $key );
			if ( preg_match( '/^service_([0-9]+)$/', $key, $m ) && isset( $products[ (int) $m[1] ] ) ) {
				$defs[ $key ] = array( 'title' => 'Service: ' . $products[ (int) $m[1] ], 'group' => 'Service interests', 'detail' => 'Customers who have booked this exact product.', 'rules' => array( self::field( 'service_id_history', 'contains', '|' . (int) $m[1] . '|' ) ) );
			} elseif ( preg_match( '/^category_([0-9]+)$/', $key, $m ) && isset( $cats[ (int) $m[1] ] ) ) {
				$defs[ $key ] = array( 'title' => 'Category: ' . $cats[ (int) $m[1] ], 'group' => 'Service interests', 'detail' => 'Customers who have booked a product in this category.', 'rules' => array( self::field( 'category_id_history', 'contains', '|' . (int) $m[1] . '|' ) ) );
			}
		}
		foreach ( (array) $c['custom'] as $key => $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['name'] ) || empty( $entry['rules'] ) ) { continue;
			}
			$defs[ sanitize_key( $key ) ] = array( 'title' => (string) $entry['name'], 'group' => 'Custom audiences',
				'detail' => 'Owner-defined ' . ( 'OR' === ( $entry['operator'] ?? 'AND' ) ? 'any' : 'all' ) . '-rule audience.',
				'rules' => $entry['rules'], 'operator' => 'OR' === ( $entry['operator'] ?? 'AND' ) ? 'OR' : 'AND' );
		}
		return $defs;
	}

	/**
	 * All audiences must be HVACB customers. For sendable targeting an
	 * independent subscription gate is ANDed with the customer rule group.
	 * Read-only opportunity previews omit only the subscription gate.
	 */
	public static function conditions( array $def, bool $sendable = true ): array {
		$rules = array_values( (array) ( $def['rules'] ?? array() ) );
		$groups = array(
			array( 'operator' => 'AND', 'connector' => 'AND', 'conditions' => array(
				self::field( 'hvacb_customer', 'equals', 'yes' ),
			) ),
		);
		if ( $sendable ) { $groups[] = array(
			'operator' => 'AND', 'connector' => 'AND',
			'conditions' => array( array( 'field' => 'subscription_status', 'operator' => 'equals', 'value' => 'subscribed' ) ),
		);
		}
		$groups[] = array(
			'operator' => ( $def['operator'] ?? 'AND' ) === 'OR' ? 'OR' : 'AND',
			'connector' => 'AND', 'conditions' => $rules,
		);
		return array( 'groups' => $groups );
	}

	public static function ready(): bool {
		return MarketingSync::available()
			&& class_exists( '\\MailerPressPro\\Core\\Segmentation\\Segment' )
			&& class_exists( '\\MailerPressPro\\Core\\Segmentation\\SegmentQueryBuilder' );
	}

	/** Native MailerPress query building guarantees the preview uses the same evaluator as sending. */
	public static function count( array $def, bool $sendable = true ): ?int {
		if ( ! self::ready() ) { return null;
		}
		global $wpdb;
		try {
			$segment = \MailerPressPro\Core\Segmentation\Segment::fromArray( self::conditions( $def, $sendable ) );
			if ( ! $segment->hasConditions() ) { return null;
			}
			$query = ( new \MailerPressPro\Core\Segmentation\SegmentQueryBuilder( $segment ) )->buildQuery( array( 'fields' => 'COUNT(*)' ) );
			if ( count( $segment->getConditions() ) !== count( (array) ( $def['rules'] ?? array() ) ) + ( $sendable ? 2 : 1 ) ) { return null;
			}
			return (int) $wpdb->get_var( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- generated by MailerPress's native segment query builder
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	public static function totals(): array {
		global $wpdb;
		if ( ! self::ready() ) { return array( 'total' => 0, 'subscribed' => 0 );
		}
		$t = $wpdb->prefix . 'mailerpress_contact';
		$r = $wpdb->get_row( "SELECT COUNT(*) AS total, SUM(CASE WHEN subscription_status='subscribed' THEN 1 ELSE 0 END) AS subscribed FROM {$t}", ARRAY_A );
		return array( 'total' => (int) ( $r['total'] ?? 0 ), 'subscribed' => (int) ( $r['subscribed'] ?? 0 ) );
	}

	/** An ID-based registry prevents overwriting an owner's unrelated MailerPress segments. */
	public static function registry(): array {
		$r = get_option( self::REGISTRY, array() );
		return is_array( $r ) ? $r : array();
	}

	public static function sync(): array {
		global $wpdb;
		$result = array( 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'customized' => 0, 'failed' => 0, 'messages' => array() );
		if ( ! self::ready() ) {
			$result['messages'][] = 'Audience segmentation or HVACB marketing synchronization is unavailable.';
			$result['failed']++;
			update_option( self::STATUS, $result, false );
			return $result;
		}
		$last = (int) get_option( self::LOCK, 0 );
		if ( $last && $last >= time() - 120 ) {
			$result['messages'][] = 'Another audience synchronization is already running.';
			return $result;
		}
		delete_option( self::LOCK );
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			$result['messages'][] = 'Could not acquire audience synchronization lock.';
			return $result;
		}
		try {
			MarketingSync::ensure_field_definitions();
			$c = self::config();
			$definitions = self::catalogue( $c );
			$registry = self::registry();
			$table = $wpdb->prefix . 'mailerpress_segments';
			foreach ( (array) $c['enabled'] as $key ) {
				if ( ! isset( $definitions[ $key ] ) ) { continue;
				}
				$name = 'HVACB · ' . sanitize_text_field( $definitions[ $key ]['title'] );
				$conditions = self::conditions( $definitions[ $key ] );
				$parsed = \MailerPressPro\Core\Segmentation\Segment::fromArray( $conditions );
				if ( count( $parsed->getConditions() ) !== count( $definitions[ $key ]['rules'] ) + 2 ) {
					$result['failed']++;
					$result['messages'][] = $name . ' has a rule unsupported by this version of the email tool.';
					continue;
				}
				$json = wp_json_encode( $conditions );
				$hash = hash( 'sha256', $json );
				$entry = isset( $registry[ $key ] ) && is_array( $registry[ $key ] ) ? $registry[ $key ] : array();
				$row = ! empty( $entry['id'] ) ? $wpdb->get_row( $wpdb->prepare( "SELECT id,name,conditions FROM {$table} WHERE id=%d LIMIT 1", (int) $entry['id'] ), ARRAY_A ) : null;
				if ( $row ) {
					$current = json_decode( (string) $row['conditions'], true );
					$current_hash = hash( 'sha256', wp_json_encode( $current ) );
					if ( (string) $entry['hash'] !== $current_hash || (string) $row['name'] !== (string) $entry['name'] ) {
						$result['customized']++;
						$result['messages'][] = $name . ' was edited in Marketing. HVACB preserved those changes.';
						continue;
					}
					if ( $current_hash === $hash && (string) $row['name'] === $name ) {
						$result['unchanged']++;
						continue;
					}
					$ok = $wpdb->update( $table, array( 'name' => $name, 'conditions' => $json, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => (int) $row['id'] ), array( '%s', '%s', '%s' ), array( '%d' ) );
					if ( false === $ok ) { $result['failed']++; continue; }
					$result['updated']++;
					$registry[ $key ] = array( 'id' => (int) $row['id'], 'name' => $name, 'hash' => $hash );
					continue;
				}
				$collision = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE name=%s LIMIT 1", $name ) );
				if ( $collision ) {
					$result['failed']++;
					$result['messages'][] = $name . ' already exists outside HVACB management. It was not overwritten.';
					continue;
				}
				$ok = $wpdb->insert( $table, array( 'name' => $name, 'conditions' => $json,
					'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ) );
				if ( ! $ok ) { $result['failed']++; continue; }
				$registry[ $key ] = array( 'id' => (int) $wpdb->insert_id, 'name' => $name, 'hash' => $hash );
				$result['created']++;
			}
			update_option( self::REGISTRY, $registry, false );
			$result['synced_at'] = current_time( 'mysql' );
			if ( count( $c['enabled'] ) === 0 ) { $result['messages'][] = 'No audiences are enabled. Existing saved audiences are not deleted.';
			}
			$result['messages'][] = 'Disabling an HVACB audience stops its management; any previously created saved audience remains until deleted in Marketing.';
			update_option( self::STATUS, $result, false );
		} catch ( \Throwable $e ) {
			$result['failed']++;
			$result['messages'][] = 'Could not complete synchronization: ' . substr( $e->getMessage(), 0, 170 );
			update_option( self::STATUS, $result, false );
		} finally {
			delete_option( self::LOCK );
		}
		return $result;
	}

	/**
	 * Connector entry point: create/update exactly one audience for an owner-requested
	 * marketing program. Never provisions anything at installation or selection time.
	 * Uses native MailerPress Pro conditions and preserves manual edits.
	 *
	 * @return array{success:bool,code:string,id:int,created:bool}
	 */
	public static function provision_requested( string $key ): array {
		global $wpdb;
		$fail = static function ( string $code ): array {
			return array( 'success' => false, 'code' => $code, 'id' => 0, 'created' => false );
		};
		$key = sanitize_key( $key );
		if ( ! current_user_can( 'manage_options' ) ) { return $fail( 'not_authorized' );
		}
		if ( ! self::ready() ) { return $fail( 'segmentation_unavailable' );
		}
		$definitions = self::catalogue();
		if ( ! isset( $definitions[ $key ] ) ) { return $fail( 'invalid_audience' );
		}
		$authorized = false;
		foreach ( MarketingPrograms::definitions() as $program => $meta ) {
			if ( MarketingPrograms::requested( $program ) && in_array( $key, (array) $meta['audiences'], true ) ) {
				$authorized = true;
				break;
			}
		}
		if ( ! $authorized ) { return $fail( 'no_matching_owner_request' );
		}
		$definition = $definitions[ $key ];
		$conditions = self::conditions( $definition, true );
		try {
			$parsed = \MailerPressPro\Core\Segmentation\Segment::fromArray( $conditions );
			if ( count( $parsed->getConditions() ) !== count( (array) $definition['rules'] ) + 2 ) {
				return $fail( 'unsupported_segment_condition' );
			}
		} catch ( \Throwable $e ) {
			return $fail( 'invalid_segment_conditions' );
		}
		MarketingSync::ensure_field_definitions();
		$name = 'HVACB · ' . sanitize_text_field( $definition['title'] );
		$json = wp_json_encode( $conditions );
		$hash = hash( 'sha256', $json );
		$table = $wpdb->prefix . 'mailerpress_segments';
		$registry = self::registry();
		$entry = isset( $registry[ $key ] ) && is_array( $registry[ $key ] ) ? $registry[ $key ] : array();
		$row = ! empty( $entry['id'] )
			? $wpdb->get_row( $wpdb->prepare( "SELECT id,name,conditions FROM {$table} WHERE id=%d", (int) $entry['id'] ), ARRAY_A )
			: null;
		if ( $row ) {
			$current = json_decode( (string) $row['conditions'], true );
			$current_hash = hash( 'sha256', wp_json_encode( $current ) );
			if ( (string) ( $entry['hash'] ?? '' ) !== $current_hash || (string) ( $entry['name'] ?? '' ) !== (string) $row['name'] ) {
				return $fail( 'manual_mailerpress_changes_detected' );
			}
			if ( $current_hash !== $hash || (string) $row['name'] !== $name ) {
				$ok = $wpdb->update( $table, array(
					'name' => $name, 'conditions' => $json, 'updated_at' => current_time( 'mysql' ),
				), array( 'id' => (int) $row['id'] ), array( '%s', '%s', '%s' ), array( '%d' ) );
				if ( false === $ok ) { return $fail( 'segment_update_failed' );
				}
			}
			$id = (int) $row['id'];
			$created = false;
		} else {
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE name=%s", $name ) ) ) {
				return $fail( 'segment_name_conflict' );
			}
			$ok = $wpdb->insert( $table, array(
				'name' => $name, 'conditions' => $json,
				'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ),
			) );
			if ( ! $ok ) { return $fail( 'segment_create_failed' );
			}
			$id = (int) $wpdb->insert_id;
			$created = true;
		}
		$registry[ $key ] = array( 'id' => $id, 'name' => $name, 'hash' => $hash );
		update_option( self::REGISTRY, $registry, false );
		return array( 'success' => true, 'code' => $created ? 'created' : 'ready', 'id' => $id, 'created' => $created );
	}

	public static function save( array $input ): array {
		$old = self::config();
		$cfg = $old;
		foreach ( array( 'recent_days' => array( 1, 365 ), 'lapsed_days' => array( 2, 1825 ), 'dormant_days' => array( 3, 3650 ),
			'frequent_bookings' => array( 2, 100 ) ) as $key => $limits ) {
			$cfg[ $key ] = max( $limits[0], min( $limits[1], absint( $input[ $key ] ?? $old[ $key ] ) ) );
		}
		$cfg['lapsed_days'] = max( $cfg['recent_days'] + 1, $cfg['lapsed_days'] );
		$cfg['dormant_days'] = max( $cfg['lapsed_days'] + 1, $cfg['dormant_days'] );
		foreach ( array( 'high_spend', 'vip_spend' ) as $key ) { $cfg[ $key ] = max( 0.01, min( 1000000000, (float) ( $input[ $key ] ?? $old[ $key ] ) ) );
		}
		$cfg['vip_spend'] = max( $cfg['high_spend'], $cfg['vip_spend'] );
		$cycles = array();
		$products = self::products();
		foreach ( (array) ( $input['cycles'] ?? array() ) as $id => $days ) {
			if ( isset( $products[ (int) $id ] ) && absint( $days ) > 0 ) { $cycles[ (int) $id ] = max( 1, min( 3650, absint( $days ) ) );
			}
		}
		$cfg['cycles'] = $cycles;
		$definitions = self::catalogue( $cfg );
		$cfg['enabled'] = array_values( array_intersect( array_keys( $definitions ), array_map( 'sanitize_key', (array) ( $input['enabled'] ?? array() ) ) ) );
		update_option( self::OPTION, $cfg, false );
		return $cfg;
	}

	/** The only free-form input in the advanced builder is a bounded, validated custom-field comparison. */
	public static function allowed_fields(): array {
		return array(
			'total_bookings' => 'Successful booking count', 'completed_services_total' => 'Completed services',
			'total_spend_received' => 'Received spend', 'days_since_last_visit' => 'Days since completed visit',
			'plan_units_left' => 'Usable plan visits', 'loyalty_points_balance' => 'Available loyalty points',
			'qualified_referrals' => 'Qualified referrals', 'customer_type' => 'Customer type',
			'booking_source' => 'Booking source', 'plan_renewal' => 'Plan renewal due',
			'has_upcoming_booking' => 'Upcoming booking', 'service_id_history' => 'Product ID history',
			'category_id_history' => 'Category ID history',
		);
	}

	public static function custom_rule( array $row ): ?array {
		$key = sanitize_key( (string) ( $row['field'] ?? '' ) );
		if ( ! isset( self::allowed_fields()[ $key ] ) ) { return null;
		}
		$operator = sanitize_key( (string) ( $row['operator'] ?? '' ) );
		$value = trim( sanitize_text_field( (string) ( $row['value'] ?? '' ) ) );
		if ( '' === $value || strlen( $value ) > 90 ) { return null;
		}
		$numeric = in_array( $key, array( 'total_bookings', 'completed_services_total', 'total_spend_received', 'days_since_last_visit', 'plan_units_left', 'loyalty_points_balance', 'qualified_referrals' ), true );
		$allowed = $numeric ? array( 'equals', 'greater_than', 'less_than', 'greater_than_or_equals', 'less_than_or_equals' )
			: ( in_array( $key, array( 'service_id_history', 'category_id_history' ), true ) ? array( 'contains' ) : array( 'equals', 'not_equals' ) );
		if ( ! in_array( $operator, $allowed, true ) ) { return null;
		}
		if ( $numeric ) {
			if ( ! is_numeric( $value ) || (float) $value < 0 || (float) $value > 1000000000 ) { return null;
			}
		} elseif ( in_array( $key, array( 'service_id_history', 'category_id_history' ), true ) ) {
			if ( ! ctype_digit( $value ) || (int) $value <= 0 ) { return null;
			}
			$value = '|' . (int) $value . '|';
		} else {
			$choices = array( 'customer_type' => array( 'New', 'Returning' ), 'booking_source' => array( 'Online', 'Walk-in' ),
				'plan_renewal' => array( 'yes', 'no' ), 'has_upcoming_booking' => array( 'yes', 'no' ) );
			if ( isset( $choices[ $key ] ) && ! in_array( $value, $choices[ $key ], true ) ) { return null;
			}
		}
		return self::field( $key, $operator, $value );
	}

	/** Derived customer facts: stable FluentCart IDs, completed-service count and explicit service-due dates. */
	public static function customer_fields( string $email, string $today ): array {
		global $wpdb;
		$cfg = self::config();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT b.id, b.appointment_date, b.completed_at, b.fulfilment_status, b.payment_state, b.paid_minor,
				i.product_id FROM {$wpdb->prefix}hvacb_bookings b
				JOIN {$wpdb->prefix}hvacb_booking_items i ON i.booking_id=b.id AND i.business_id=b.business_id
				WHERE b.customer_email=%s AND b.business_id=%d AND b.is_test=0 AND b.status='success'
				ORDER BY b.id ASC", $email, (int) BusinessContext::business_id() ), ARRAY_A ) ?: array();
		$products = $cats = $completed = $upcoming = array();
		$visits = array();
		$completed_by = array();
		foreach ( $rows as $r ) {
			$id = (int) $r['product_id'];
			if ( $id <= 0 ) { continue;
			}
			$products[ $id ] = true;
			$terms = wp_get_object_terms( $id, BookableCatalogue::TAXONOMY, array( 'fields' => 'ids' ) );
			if ( is_array( $terms ) ) { foreach ( $terms as $term_id ) { $cats[ (int) $term_id ] = true;
			}
			}
			$ap = substr( (string) ( $r['appointment_date'] ?? '' ), 0, 10 );
			if ( $ap && $ap >= $today && ! in_array( (string) $r['fulfilment_status'], array( 'completed', 'cancelled', 'no_show', 'rejected' ), true ) ) { $upcoming[ $id ] = true;
			}
			$day = substr( (string) ( $r['completed_at'] ?? '' ), 0, 10 );
			if ( 'completed' === (string) $r['fulfilment_status']
				&& preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) && $day <= $today ) {
				$visits[ (int) $r['id'] ] = true;
				if ( ! isset( $completed[ $id ] ) || $day > $completed[ $id ] ) { $completed[ $id ] = $day; $completed_by[ $id ] = (int) $r['id'];
				}
			}
		}
		$due = $overdue = array();
		$next = '';
		// An owner or manager may have moved or switched off the reminder for one service on its latest completed visit.
		$over = ServiceReturn::overrides( array_values( $completed_by ) );
		foreach ( $completed as $id => $date ) {
			$days = (int) ( $cfg['cycles'][ $id ] ?? 0 );
			if ( $days <= 0 || isset( $upcoming[ $id ] ) ) { continue;
			}
			$o = $over[ ( $completed_by[ $id ] ?? 0 ) . ':' . $id ] ?? null;
			if ( $o && 'off' === $o['mode'] ) { continue;
			}
			$at = $o && 'date' === $o['mode'] ? $o['date'] : gmdate( 'Y-m-d', strtotime( $date . ' UTC' ) + $days * DAY_IN_SECONDS );
			if ( '' === $next || $at < $next ) { $next = $at;
			}
			if ( $at <= $today ) { $due[ $id ] = true;
			}
			if ( $at < gmdate( 'Y-m-d', strtotime( $today . ' UTC' ) - max( 7, (int) ceil( $days * 0.25 ) ) * DAY_IN_SECONDS ) ) { $overdue[ $id ] = true;
			}
		}
		$wrap = static function ( array $ids ) { return $ids ? '|' . implode( '|', array_keys( $ids ) ) . '|' : ''; };
		$user = get_user_by( 'email', $email );
		$points = $user && function_exists( 'mycred_get_users_balance' ) ? max( 0, (float) mycred_get_users_balance( (int) $user->ID ) ) : 0;
		$referrals = $user ? (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_referral_attributions WHERE business_id=%d AND referrer_user_id=%d AND status='qualified'",
			(int) BusinessContext::business_id(), (int) $user->ID ) ) : 0;
		return array(
			'service_id_history' => $wrap( $products ), 'category_id_history' => $wrap( $cats ),
			'completed_services_total' => count( $visits ),
			'has_upcoming_booking' => $upcoming ? 'yes' : 'no',
			'due_service_ids' => $wrap( $due ), 'overdue_service_ids' => $wrap( $overdue ),
			'next_service_due_date' => $next,
			'loyalty_points_balance' => $points,
			'qualified_referrals' => $referrals,
		);
	}
}
