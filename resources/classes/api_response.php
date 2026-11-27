<?php

/**
 * Writes JSON responses.
 */
class api_response {

	/**
	 * Send a JSON response and stop.
	 *
	 * @param int        $status HTTP status code
	 * @param array|null $body   Response body, null for an empty response
	 */
	public static function send(int $status, ?array $body = null): void {
		http_response_code($status);
		header('Cache-Control: no-store');
		if ($body !== null) {
			header('Content-Type: application/json; charset=utf-8');
			echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
		}
		exit;
	}

	/**
	 * Send a single record or any other payload.
	 */
	public static function data($data, int $status = 200): void {
		self::send($status, ['data' => $data]);
	}

	/**
	 * Send a page of records.
	 */
	public static function collection(array $rows, int $total, int $limit, int $offset): void {
		self::send(200, [
			'data' => $rows,
			'meta' => ['total' => $total, 'limit' => $limit, 'offset' => $offset],
		]);
	}

	/**
	 * Send an error.
	 */
	public static function error(int $status, string $code, string $message, array $details = []): void {
		$error = ['code' => $code, 'message' => $message];
		if (!empty($details)) {
			$error['details'] = $details;
		}
		if ($status === 401) {
			header('WWW-Authenticate: Bearer');
		}
		self::send($status, ['error' => $error]);
	}

}

?>
