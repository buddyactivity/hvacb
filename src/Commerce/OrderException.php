<?php
namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Adapter failure with a stable machine code; message is safe to show staff. */
final class OrderException extends \RuntimeException {
	/** @var string */
	private $error_code;

	public function __construct( $error_code, $message = '' ) {
		parent::__construct( '' !== $message ? $message : $error_code );
		$this->error_code = (string) $error_code;
	}

	public function error_code() {
		return $this->error_code;
	}
}
