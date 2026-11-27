<?php

/**
 * Identifies the caller from an API key.
 *
 * The key is the per-user API key FusionPBX already stores in v_users.api_key
 * (set on the user edit page). The request then runs as that user: same
 * domain, same groups, same permissions as in the GUI.
 */
class api_auth {

	private $database;

	public function __construct(database $database) {
		$this->database = $database;
	}

	/**
	 * Authenticate the request.
	 *
	 * @return array domain_uuid, domain_name, user_uuid, username, settings
	 */
	public function authenticate(api_request $request): array {
		//get the key; FusionPBX requires keys longer than 30 characters
		$key = $request->api_key();
		if ($key === null || strlen($key) <= 30) {
			$this->fail();
		}

		//find the user
		$sql = "select u.user_uuid, u.username, u.api_key, u.domain_uuid, d.domain_name ";
		$sql .= "from v_users as u, v_domains as d ";
		$sql .= "where u.domain_uuid = d.domain_uuid ";
		$sql .= "and u.api_key = :api_key ";
		$sql .= "and (u.user_type = 'default' or u.user_type is null) ";
		$sql .= "and (u.user_enabled = true or u.user_enabled is null) ";
		$sql .= "and d.domain_enabled = true ";
		$rows = $this->database->select($sql, ['api_key' => $key], 'all');
		if (!is_array($rows) || count($rows) !== 1 || !hash_equals((string)$rows[0]['api_key'], $key)) {
			$this->fail();
		}
		$user = $rows[0];

		//load the settings for the user and apply the user's address restrictions
		$settings = new settings(['database' => $this->database, 'domain_uuid' => $user['domain_uuid'], 'user_uuid' => $user['user_uuid']]);
		if (!check_cidr($settings->get('domain', 'cidr', []), $_SERVER['REMOTE_ADDR'] ?? '')) {
			$this->fail($user['username']);
		}

		//attribute database changes to the user
		database::new(['domain_uuid' => $user['domain_uuid'], 'user_uuid' => $user['user_uuid']]);

		//load the user's permissions; permission_exists() reuses this object
		$permissions = permissions::new($this->database, $user['domain_uuid'], $user['user_uuid']);
		if (!$permissions->exists('api_access')) {
			throw new api_exception(403, 'forbidden', "This user does not have the 'api_access' permission.");
		}

		//work in the user's own domain unless another one is requested
		$domain_uuid = $user['domain_uuid'];
		$domain_name = $user['domain_name'];
		$requested = $request->query['domain_uuid'] ?? null;
		if ($requested !== null && $requested !== $domain_uuid) {
			if (!is_uuid($requested)) {
				throw new api_exception(400, 'invalid_parameter', "The 'domain_uuid' parameter must be a UUID.");
			}
			if (!$permissions->exists('domain_select')) {
				throw new api_exception(403, 'forbidden', 'This user is not allowed to work in other domains.');
			}
			$sql = "select domain_name from v_domains where domain_uuid = :domain_uuid and domain_enabled = true ";
			$name = $this->database->select($sql, ['domain_uuid' => $requested], 'column');
			if (empty($name)) {
				throw new api_exception(404, 'not_found', 'Domain not found.');
			}
			$domain_uuid = $requested;
			$domain_name = $name;
			$settings = new settings(['database' => $this->database, 'domain_uuid' => $domain_uuid, 'user_uuid' => $user['user_uuid']]);
			database::new(['domain_uuid' => $domain_uuid, 'user_uuid' => $user['user_uuid']]);
		}

		return [
			'domain_uuid' => $domain_uuid,
			'domain_name' => $domain_name,
			'user_uuid' => $user['user_uuid'],
			'user_domain_uuid' => $user['domain_uuid'],
			'username' => $user['username'],
			'settings' => $settings,
		];
	}

	/**
	 * Reject the request. The syslog line uses the same format as a failed
	 * GUI login, so the stock fail2ban "fusionpbx" filter also covers the API.
	 */
	private function fail(string $username = 'api key'): void {
		openlog('FusionPBX', LOG_NDELAY, LOG_AUTH);
		syslog(LOG_WARNING, '[' . ($_SERVER['REMOTE_ADDR'] ?? '') . '] authentication failed for ' . preg_replace('/[\r\n\t]/', '', $username));
		closelog();
		throw new api_exception(401, 'unauthorized', 'A valid API key is required.');
	}

}

?>
