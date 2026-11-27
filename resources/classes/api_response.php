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
	 * Send a file and stop.
	 *
	 * @param string $path         The file on disk; the caller has checked it may be sent
	 * @param string $content_type For example audio/wav
	 * @param string $filename     The name the client should save it as
	 */
	public static function file(string $path, string $content_type, string $filename): void {
		if (!is_file($path) || !is_readable($path)) {
			self::error(404, 'not_found', 'File not found.');
		}
		$filename = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename($filename));
		while (ob_get_level() > 0) {
			ob_end_clean();
		}
		http_response_code(200);
		header('Cache-Control: no-store');
		header('Content-Type: ' . $content_type);
		header('Content-Length: ' . filesize($path));
		header('Content-Disposition: attachment; filename="' . $filename . '"');
		header('X-Content-Type-Options: nosniff');
		readfile($path);
		exit;
	}

	/**
	 * The content type for an audio file extension, or null when the
	 * extension is not an audio type the API serves or accepts.
	 */
	public static function audio_type(string $extension): ?string {
		$types = ['wav' => 'audio/wav', 'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg'];
		return $types[strtolower($extension)] ?? null;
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
