<?php
namespace HVACB\Integrations\BitCRM;

defined( 'ABSPATH' ) || exit;

/**
 * The invoice half of BitCRMGateway, kept in its own file. Same rule: this is the ONLY other class in
 * HVACB allowed to touch Bit CRM's invoice classes, so a Bit CRM update has two files to check.
 *
 * It keeps one READ-ONLY copy of a FluentCart order on the deal, so an owner opening the deal sees what
 * the customer was invoiced and what was paid or refunded. FluentCart stays the invoice: the copy is
 * stamped payment_provider = fluentcart, which no Bit CRM checkout provider handles, so it can never be
 * paid or sent for payment from the CRM. Nothing here emails the customer.
 */
final class BitCRMInvoiceGateway {

	/**
	 * Create or refresh the copy for a deal. Safe to call again: the invoice is found by deal and
	 * provider, lines are replaced, and each payment row is found by its FluentCart transaction.
	 *
	 * @param array $d order_id, number, currency, decimals, total_minor, issued_at (UTC), lines (CRM shape), payments (InvoiceRules::payments)
	 * @return array{ok:bool,invoice_id?:int,status?:string,amount?:string,mismatch?:bool,error?:string}
	 */
	public static function mirror( int $deal_id, array $d ): array {
		try {
			return self::run( $deal_id, $d );
		} catch ( \Throwable $e ) {
			return array( 'ok' => false, 'error' => $e->getMessage() );
		}
	}

	private static function run( int $deal_id, array $d ): array {
		$invoice_class = \BitApps\Crm\Model\Invoice::class;
		$payment_class = \BitApps\Crm\Model\InvoicePayment::class;
		$deal_module   = \BitApps\Crm\Model\Deal::MODULE_NAME;
		$tax_option    = \BitApps\Crm\Model\LineItem::TAX_EXCLUSIVE;
		$currency      = (string) $d['currency'];
		$decimals      = (int) $d['decimals'];
		$lines         = (array) $d['lines'];

		$amounts = \BitApps\Crm\Services\InvoiceService::resolveInvoiceAmounts( $lines, $currency, $tax_option, 0.0, 'amount' );

		$issued = strtotime( (string) $d['issued_at'] . ' UTC' );
		if ( ! $issued ) {
			$issued = time();
		}
		$notes_top    = array( array( 'label' => 'FluentCart invoice', 'value' => (string) $d['number'] ) );
		$notes_bottom = array( array( 'label' => 'Source', 'value' => 'Read-only copy of FluentCart order #' . (int) $d['order_id'] . '. Billing, payments and refunds are managed in FluentCart.' ) );

		$existing = $invoice_class::findOne( array(
			'entity_id'        => $deal_id,
			'module'           => $deal_module,
			'payment_provider' => InvoiceRules::PROVIDER,
			'is_trash'         => 0,
		) );

		if ( ! $existing ) {
			$fields = array(
				'invoice_date'          => gmdate( 'Y-m-d H:i:s', $issued ),
				'due_date'              => gmdate( 'Y-m-d H:i:s', $issued + InvoiceRules::DUE_DAYS * 86400 ),
				'gross_discount_amount' => '0',
				'gross_discount_type'   => 'amount',
				'entity_id'             => $deal_id,
				'module'                => $deal_module,
				'invoice_prefix'        => $invoice_class::DEFAULT_PREFIX,
				'top_section_notes'     => $notes_top,
				'bottom_section_notes'  => $notes_bottom,
				'status'                => $invoice_class::STATUS_SENT,
				'tax_option'            => $tax_option,
				'sent_at'               => current_time( 'mysql', true ),
				'payment_provider'      => InvoiceRules::PROVIDER,
				'term_key'              => 'custom',
				'currency'              => $currency,
				'amount'                => $amounts['amount'],
				'home_currency_amount'  => $amounts['home_currency_amount'],
			);
			if ( get_current_user_id() ) {
				$fields['created_by'] = get_current_user_id();
			}
			$created = $invoice_class::insert( $fields );
			if ( empty( $created ) || empty( $created->id ) ) {
				throw new \RuntimeException( 'invoice_insert_failed' );
			}
			$invoice_id = (int) $created->id;
		} else {
			$invoice_id = (int) $existing->id;
			$existing->update( array(
				'top_section_notes'    => $notes_top,
				'bottom_section_notes' => $notes_bottom,
				'currency'             => $currency,
				'amount'               => $amounts['amount'],
				'home_currency_amount' => $amounts['home_currency_amount'],
			) );
		}

		( new \BitApps\Crm\Services\LineItemService( $invoice_id, $invoice_class::MODULE_NAME ) )->syncLineItems( $lines, $currency, $tax_option );

		foreach ( (array) $d['payments'] as $p ) {
			$minor    = (int) $p['minor'];
			$refunded = (int) $p['refunded_minor'];
			$status   = ( $minor > 0 && $refunded >= $minor ) ? $payment_class::STATUS_REFUNDED : $payment_class::STATUS_COMPLETED;
			$data     = array(
				$payment_class::DATA_REFUNDED_AMOUNT => InvoiceRules::money( $refunded, $decimals ),
				$payment_class::DATA_REFERENCE       => (string) $p['reference'],
				$payment_class::DATA_NOTE            => 'FluentCart ' . ( '' !== (string) $p['method'] ? (string) $p['method'] : 'payment' ),
			);
			$row = $payment_class::findOne( array( 'provider' => InvoiceRules::PROVIDER, 'provider_ref' => (string) $p['ref'] ) );
			if ( $row ) {
				$row->update( array( 'amount' => InvoiceRules::money( $minor, $decimals ), 'provider_data' => $data, 'status' => $status ) );
				continue;
			}
			$paid_ts  = strtotime( (string) $p['paid_at'] . ' UTC' );
			$inserted = $payment_class::insert( array(
				'entity_id'     => $invoice_id,
				'module'        => $invoice_class::MODULE_NAME,
				'provider'      => InvoiceRules::PROVIDER,
				'provider_ref'  => (string) $p['ref'],
				'amount'        => InvoiceRules::money( $minor, $decimals ),
				'currency'      => $currency,
				'provider_data' => $data,
				'status'        => $status,
				'paid_at'       => gmdate( 'Y-m-d H:i:s', $paid_ts ? $paid_ts : time() ),
			) );
			if ( empty( $inserted ) || empty( $inserted->id ) ) {
				throw new \RuntimeException( 'payment_insert_failed' );
			}
		}

		// One status authority: Bit CRM derives paid / partially paid / sent from the payment rows.
		$status = ( new \BitApps\Crm\Services\InvoiceLedgerService() )->syncInvoicePaymentStatus( $invoice_id, true );

		$expected = (int) $d['total_minor'];
		$got      = (float) $amounts['amount'];
		$mismatch = abs( $got - ( $expected / ( 10 ** $decimals ) ) ) > 0.011;

		return array( 'ok' => true, 'invoice_id' => $invoice_id, 'status' => (string) $status, 'amount' => (string) $amounts['amount'], 'mismatch' => $mismatch );
	}
}
