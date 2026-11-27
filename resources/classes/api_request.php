<?php

/**
 * The parsed HTTP request.
 */
class api_request {

	/** @var string upper case HTTP method */
	public $method;

	/** @var array path segments after /app/api/ */
	public $segments;

	/** @var array query string parameters */
	public $query;

	/** @var array decoded JSON body */
	public $body;

	public function __construct() {
		//method
		$this->method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

		//path
		$path = trim((string)($_GET['rewrite_uri'] ?? ''), '/');
		$this->segments = $path === '' ? [] : explode('/', $path);

		//query string
		$this->query = $_GET;
		unset($this->query['rewrite_uri']);

		//body
		$this->body = [];
		if (in_array($this->method, ['POST', 'PUT', 'PATCH'], true)) {
			$raw = file_get_contents('php://input');
			if ($raw !== '' && $raw !== false) {
				$body = json_decode($raw, true);
				if (!is_array($body) || array_is_list($body)) {
					throw new api_exception(400, 'invalid_json', 'The request body must be a JSON object.');
				}
				$this->body = $body;
			}
		}
	}

	/**
	 * Get a request header.
	 *
	 * @param string $name Header name, for example "X-API-Key"
	 */
	public function header(string $name): ?string {
		$key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
		$value = $_SERVER[$key] ?? $_SERVER['REDIRECT_' . $key] ?? null;
		return $value === null ? null : trim((string)$value);
	}

	/**
	 * Get the API key from "Authorization: Bearer <key>" or "X-API-Key: <key>".
	 * The key is deliberately not read from the query string, so it does not
	 * end up in web server access logs.
	 */
	public function api_key(): ?string {
		$authorization = $this->header('Authorization');
		if ($authorization !== null && preg_match('/^Bearer\s+(\S+)$/i', $authorization, $matches)) {
			return $matches[1];
		}
		$key = $this->header('X-API-Key');
		return ($key === null || $key === '') ? null : $key;
	}

	/**
	 * Get an integer query parameter limited to a range.
	 */
	public function query_int(string $name, int $default, int $min, int $max): int {
		if (!isset($this->query[$name]) || $this->query[$name] === '') {
			return $default;
		}
		if (!is_string($this->query[$name]) || !ctype_digit($this->query[$name])) {
			throw new api_exception(400, 'invalid_parameter', "The '$name' parameter must be a whole number.");
		}
		return max($min, min($max, (int)$this->query[$name]));
	}

}

?>
