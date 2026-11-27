<?php

/**
 * An error that maps directly to an HTTP error response.
 */
class api_exception extends Exception {

	/** @var int HTTP status code */
	public $status;

	/** @var string machine readable error code */
	public $error_code;

	/** @var array optional extra detail, for example per-field messages */
	public $details;

	public function __construct(int $status, string $error_code, string $message, array $details = []) {
		parent::__construct($message);
		$this->status = $status;
		$this->error_code = $error_code;
		$this->details = $details;
	}

}

?>
