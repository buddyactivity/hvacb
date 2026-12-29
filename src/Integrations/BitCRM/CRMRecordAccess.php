<?php
/**
 * Record-level access for HVACB Staff inside Bit CRM.
 *
 * Staff (hvacb_staff) see, change and delete only the CRM records they own (contacts, deals, companies,
 * leads), the rows attached to those records (notes, activities, attachments, links, quotes, line items,
 * invoice payments, logs), and the invoices of their deals. Managers, Owners and WordPress Administrators
 * are not limited.
 *
 * Bit CRM runs its screens over REST and checks only "is logged in" there, so the limit is applied to
 * the database queries Bit CRM itself makes. It is scoped to Bit CRM requests (its REST routes, its
 * admin pages and its admin-ajax actions), so HVACB's own background work (booking sync, queues,
 * cron) is never narrowed by whoever happens to be logged in.
 *
 * @package HVACB
 */

namespace HVACB\Integrations\BitCRM;

defined( 'ABSPATH' ) || exit;

final class CRMRecordAccess {

	/** Bit CRM tables the Staff limit applies to. */
	const PROTECTED_TABLES = array(
		'contacts', 'deals', 'invoices', 'companies', 'leads',
		'notes', 'activities', 'attachments', 'links', 'quotes', 'line_items', 'invoice_payments', 'activity_logs',
		'emails', 'imap_settings', 'e_invoice_files',
	);

	/** True while a Bit CRM REST request is being dispatched. */
	private static $rest_crm = false;

	/** Nesting depth of without_scope(); above zero means "do not narrow". */
	private static $bypass = 0;

	public static function boot(): void {
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest_begin' ), 1, 3 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'rest_end' ), 999, 1 );
		add_filter( 'query', array( __CLASS__, 'database_scope' ), 999 );
	}

	/** Run trusted HVACB code without the Staff limit. */
	public static function without_scope( callable $fn ) {
		++self::$bypass;
		try {
			return $fn();
		} finally {
			--self::$bypass;
		}
	}

	public static function rest_begin( $result, $server = null, $request = null ) {
		if ( $request instanceof \WP_REST_Request ) {
			self::$rest_crm = 0 === strpos( ltrim( (string) $request->get_route(), '/' ), 'bit-crm' );
		}
		return $result;
	}

	public static function rest_end( $response ) {
		self::$rest_crm = false;
		return $response;
	}

	/**
	 * Runs on every query WordPress makes, so it must stay cheap and must never ask for capabilities
	 * before it knows the query touches Bit CRM data (current_user_can can itself read options, i.e. run
	 * a query, which would re-enter this filter).
	 */
	public static function database_scope( $sql ) {
		static $busy = false;
		if ( $busy || self::$bypass > 0 || false === stripos( (string) $sql, 'bit_crm_' ) ) {
			return $sql;
		}
		$busy = true;
		try {
			return self::scope_database_sql( (string) $sql );
		} finally {
			$busy = false;
		}
	}

	private static function scope_database_sql( string $sql ): string {
		if ( ! self::is_crm_request() || ! self::is_limited_staff() ) {
			return $sql;
		}

		$sql  = ltrim( $sql );
		$verb = strtoupper( (string) strtok( $sql, " \t\r\n" ) );
		if ( ! in_array( $verb, array( 'SELECT', 'UPDATE', 'DELETE' ), true ) ) {
			return $sql; // Creating records is left alone so normal flows keep working.
		}

		global $wpdb;
		$prefix  = preg_quote( $wpdb->prefix, '/' );
		$user_id = (int) get_current_user_id();
		$deals   = '`' . $wpdb->prefix . 'bit_crm_deals`';

		// Every place a protected table is read or changed, wherever it sits (outer query, sub-select, join).
		$pattern = '/(?:FROM|JOIN|UPDATE|DELETE\s+FROM)\s+`?' . $prefix . 'bit_crm_(' . implode( '|', self::PROTECTED_TABLES ) . ')(?![A-Za-z0-9_])`?(?:\s+(?:AS\s+)?([A-Za-z_][A-Za-z0-9_]*))?/i';
		if ( ! preg_match_all( $pattern, $sql, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $sql;
		}
		$not_alias = array( 'where', 'join', 'left', 'right', 'inner', 'outer', 'cross', 'on', 'group', 'order', 'limit', 'set', 'values', 'using', 'having', 'union', 'natural', 'straight_join' );

		// Work from the end of the string so earlier positions stay valid after each change.
		usort(
			$found,
			static function ( $a, $b ) {
				return $b[0][1] <=> $a[0][1];
			}
		);
		foreach ( $found as $m ) {
			$table = strtolower( $m[1][0] );
			$alias = isset( $m[2] ) ? strtolower( $m[2][0] ) : '';
			if ( in_array( $alias, $not_alias, true ) ) {
				$alias = '';
			}
			$ref = $alias ? $alias : '`' . $wpdb->prefix . 'bit_crm_' . $table . '`';
			if ( 'invoices' === $table ) {
				$condition = $ref . '.entity_id IN (SELECT id FROM ' . $deals . ' WHERE owner_id = ' . $user_id . ' AND is_trash = 0)';
			} elseif ( 'e_invoice_files' === $table ) {
				// A sent e-invoice file belongs to an invoice, so it follows the invoice rule.
				$condition = $ref . '.invoice_id IN (SELECT id FROM `' . $wpdb->prefix . 'bit_crm_invoices` WHERE entity_id IN (SELECT id FROM ' . $deals . ' WHERE owner_id = ' . $user_id . ' AND is_trash = 0))';
			} elseif ( 'SELECT' === $verb && 'deals' === $table ) {
				// View only: the owner of a customer also sees every job of that customer. Changing or deleting stays with the job's own owner.
				$condition = '(' . $ref . '.owner_id = ' . $user_id . ' OR ' . $ref . '.contact_id IN (SELECT id FROM `' . $wpdb->prefix . 'bit_crm_contacts` WHERE owner_id = ' . $user_id . '))';
			} elseif ( 'SELECT' === $verb && 'contacts' === $table ) {
				// View only: a team member assigned to a job can see that customer's details (not their notes or other jobs).
				$condition = '(' . $ref . '.owner_id = ' . $user_id . ' OR ' . $ref . '.id IN (SELECT contact_id FROM ' . $deals . ' WHERE owner_id = ' . $user_id . ' AND is_trash = 0))';
			} elseif ( in_array( $table, array( 'contacts', 'deals', 'companies', 'leads' ), true ) ) {
				$condition = $ref . '.owner_id = ' . $user_id;
			} elseif ( in_array( $table, array( 'emails', 'imap_settings' ), true ) ) {
				$condition = $ref . '.created_by = ' . $user_id;
			} else {
				$condition = self::entity_condition( $ref, $user_id );
			}
			// A table that is only joined in (e.g. LEFT JOIN companies) must not drop the row it is joined to
			// when there is no match, so an empty join side is allowed through.
			if ( 0 === stripos( ltrim( $m[0][0] ), 'JOIN' ) ) {
				$condition = '(' . $condition . ' OR ' . $ref . '.id IS NULL)';
			}
			$after = $m[0][1] + strlen( $m[0][0] );
			// An alias we swallowed that is really a keyword (e.g. WHERE) must not move the scan start.
			if ( '' === $alias && isset( $m[2] ) ) {
				$after = $m[2][1];
			}
			$sql = self::add_condition( $sql, $after, $condition );
		}
		return $sql;
	}

	/**
	 * Rows that hang off a record (notes, activities, attachments, links, quotes, line items, invoice
	 * payments, logs) are visible only when the contact, deal, company, lead or invoice they belong to
	 * is the Staff member's own. A row for any other kind of parent is hidden.
	 */
	private static function entity_condition( string $ref, int $user_id ): string {
		global $wpdb;
		$t = static function ( string $name ) use ( $wpdb ): string {
			return '`' . $wpdb->prefix . 'bit_crm_' . $name . '`';
		};
		$parts = array();
		foreach ( array( 'contact' => 'contacts', 'deal' => 'deals', 'company' => 'companies', 'lead' => 'leads' ) as $module => $table ) {
			$parts[] = '(' . $ref . ".module = '" . $module . "' AND " . $ref . '.entity_id IN (SELECT id FROM ' . $t( $table ) . ' WHERE owner_id = ' . $user_id . '))';
		}
		$parts[] = '(' . $ref . ".module = 'invoice' AND " . $ref . '.entity_id IN (SELECT id FROM ' . $t( 'invoices' ) . ' WHERE entity_id IN (SELECT id FROM ' . $t( 'deals' ) . ' WHERE owner_id = ' . $user_id . ')))';
		return '(' . implode( ' OR ', $parts ) . ')';
	}

	/**
	 * Add $condition to the WHERE of the query block that contains position $from. The block ends at the
	 * closing bracket that closes the enclosing sub-select, or at the end of the statement. An existing
	 * WHERE is wrapped in brackets so an OR inside it cannot step around the limit.
	 */
	private static function add_condition( string $sql, int $from, string $condition ): string {
		$len   = strlen( $sql );
		$depth = 0;
		$where = null;
		$term  = null;
		$end   = $len;
		for ( $i = $from; $i < $len; $i++ ) {
			$c = $sql[ $i ];
			if ( "'" === $c || '"' === $c || '`' === $c ) {
				$q = $c;
				++$i;
				while ( $i < $len ) {
					if ( '\\' === $sql[ $i ] && '`' !== $q ) {
						$i += 2;
						continue;
					}
					if ( $sql[ $i ] === $q ) {
						if ( isset( $sql[ $i + 1 ] ) && $sql[ $i + 1 ] === $q ) {
							$i += 2;
							continue;
						}
						break;
					}
					++$i;
				}
				continue;
			}
			if ( '(' === $c ) {
				++$depth;
				continue;
			}
			if ( ')' === $c ) {
				if ( 0 === $depth ) {
					$end = $i;
					break;
				}
				--$depth;
				continue;
			}
			if ( 0 === $depth && ctype_alpha( $c ) && ( 0 === $i || ! preg_match( '/[A-Za-z0-9_]/', $sql[ $i - 1 ] ) ) ) {
				$word = substr( $sql, $i, 12 );
				if ( null === $where && preg_match( '/^WHERE\b/i', $word ) ) {
					$where = $i;
				} elseif ( preg_match( '/^(GROUP\s+BY|HAVING|ORDER\s+BY|LIMIT|UNION|FOR\s+UPDATE)\b/i', $word ) ) {
					$term = $i;
					break;
				}
			}
		}
		$stop = null !== $term ? $term : $end;
		if ( null !== $where && $where < $stop ) {
			return substr( $sql, 0, $where ) . 'WHERE ' . $condition . ' AND (' . substr( $sql, $where + 5, $stop - $where - 5 ) . ') ' . substr( $sql, $stop );
		}
		return substr( $sql, 0, $stop ) . ' WHERE ' . $condition . ' ' . substr( $sql, $stop );
	}

	/** True for Bit CRM's own REST routes, admin pages and admin-ajax actions. */
	private static function is_crm_request(): bool {
		if ( self::$rest_crm ) {
			return true;
		}
		if ( ! is_admin() ) {
			return false;
		}
		// phpcs:disable WordPress.Security.NonceVerification
		$page   = isset( $_GET['page'] ) ? (string) $_GET['page'] : '';
		$action = isset( $_REQUEST['action'] ) ? (string) $_REQUEST['action'] : '';
		// phpcs:enable
		return 0 === strpos( $page, 'bit-crm' ) || 0 === strpos( $action, 'bit_crm' ) || 0 === strpos( $action, 'bit-crm' );
	}

	/** A logged-in HVACB Staff user who is not a Manager, Owner or Administrator. Role-based, not screen-based. */
	private static function is_limited_staff(): bool {
		if ( ! get_current_user_id() ) {
			return false;
		}
		if ( current_user_can( 'manage_options' ) || current_user_can( 'hvacb_manage_settings' ) ) {
			return false;
		}
		return current_user_can( 'hvacb_view_staff' );
	}
}
