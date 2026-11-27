<?php

/**
 * /v1/gateways
 *
 * A gateway is a SIP trunk to a carrier. Gateways made through the API
 * always belong to the current domain.
 *
 *   POST /v1/gateways
 *   {"gateway": "store-twilio", "proxy": "example.pstn.twilio.com"}
 *
 * Follows app/gateways/gateway_edit.php and the gateways class. After a
 * change the gateway is stopped if it was running and the SIP profile is
 * rescanned, so FreeSWITCH picks it up without a restart.
 *
 * Gateways are loaded by FreeSWITCH from the database. Installs that set the
 * "switch > sip_profiles" setting to load them from XML files instead are not
 * supported; the API refuses to change gateways there.
 */
class api_gateways extends api_resource {

	const app_name = 'gateways';
	const app_uuid = '297ab33e-2c2f-8196-552c-f3567d2caaf8';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'gateway' => ['string', null],
		'username' => ['string', null],
		'password' => ['string', null],
		'auth_username' => ['string', null],
		'realm' => ['string', null],
		'from_user' => ['string', null],
		'from_domain' => ['string', null],
		'proxy' => ['string', null],
		'register_proxy' => ['string', null],
		'outbound_proxy' => ['string', null],
		'expire_seconds' => ['integer', null],
		'register' => ['boolean', null],
		'register_transport' => ['string', null],
		'contact_params' => ['string', null],
		'retry_seconds' => ['integer', null],
		'extension' => ['string', null],
		'ping' => ['integer', null],
		'ping_min' => ['integer', null],
		'ping_max' => ['integer', null],
		'contact_in_ping' => ['boolean', null],
		'caller_id_in_from' => ['boolean', null],
		'supress_cng' => ['boolean', null],
		'distinct_to' => ['boolean', null],
		'sip_cid_type' => ['string', null],
		'codec_prefs' => ['string', null],
		'channels' => ['integer', 'gateway_channels'],
		'profile' => ['string', null],
		'enabled' => ['boolean', null],
		'description' => ['string', null],
	];

	const read_only = ['gateway_uuid', 'domain_uuid', 'context', 'hostname', 'insert_date', 'update_date'];

	/**
	 * GET /v1/gateways?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('gateway_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(gateway) like :search or lower(proxy) like :search or lower(description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_gateways " . $where, $parameters, 'column');
		$sql = "select " . implode(', ', $this->columns()) . " from v_gateways " . $where;
		$sql .= "order by gateway asc, gateway_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');

		api_response::collection(is_array($rows) ? $rows : [], $total, $limit, $offset);
	}

	/**
	 * GET /v1/gateways/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('gateway_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/gateways
	 */
	public function create(): void {
		$this->require_permission('gateway_add');
		$this->require_database_gateways();
		$input = $this->input();

		//enforce the domain's gateway limit
		$limit = $this->settings->get('limit', 'gateways', null);
		if ($limit !== null && $limit !== '') {
			$sql = "select count(*) from v_gateways where domain_uuid = :domain_uuid ";
			if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid], 'column') >= (int)$limit) {
				throw new api_exception(409, 'limit_reached', 'The domain has reached its limit of ' . (int)$limit . ' gateways.');
			}
		}

		//defaults, as the GUI form sets them
		$record = $input + [
			'expire_seconds' => '800',
			'retry_seconds' => '30',
			'register' => 'false',
			'distinct_to' => 'false',
			'caller_id_in_from' => 'false',
			'supress_cng' => 'false',
			'contact_in_ping' => 'false',
			'channels' => '0',
			'profile' => 'external',
			'enabled' => 'true',
		];
		$this->check($record);

		$gateway_uuid = uuid();
		$record['gateway_uuid'] = $gateway_uuid;
		$record['domain_uuid'] = $this->domain_uuid;
		$record['context'] = 'public';

		$this->save(['gateways' => [$record]], self::app_name, self::app_uuid);
		$this->reload([$record['profile']], null);
		api_response::data($this->find($gateway_uuid), 201);
	}

	/**
	 * PUT or PATCH /v1/gateways/<uuid>
	 * Only the fields that are sent are changed. The running gateway is
	 * stopped and loaded again with the new settings.
	 */
	public function update(string $id): void {
		$this->require_permission('gateway_edit');
		$this->require_database_gateways();
		$before = $this->find($id, true);
		$input = $this->input();
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		//check the record as it will be after the change
		$after = $input;
		foreach (self::fields as $name => [$type]) {
			if (!array_key_exists($name, $after)) {
				$after[$name] = $type === 'boolean' ? (!empty($before[$name]) ? 'true' : 'false') : (string)$before[$name];
			}
		}
		$this->check($after);

		$record = $input;
		$record['gateway_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		$this->save(['gateways' => [$record]], self::app_name, self::app_uuid);

		//stop the running gateway so the rescan loads the new settings
		$this->reload([$before['profile'], $after['profile']], [$before['profile'] => $id]);
		api_response::data($this->find($id));
	}

	/**
	 * DELETE /v1/gateways/<uuid>
	 * Outbound routes that use the gateway are not removed; delete or change
	 * them first.
	 */
	public function delete(string $id): void {
		$this->require_permission('gateway_delete');
		$this->require_database_gateways();
		$row = $this->find($id, true);

		//refuse while outbound routes still send calls to it
		$sql = "select count(*) from v_dialplan_details where dialplan_detail_type = 'bridge' and dialplan_detail_data like :data ";
		if ((int)$this->database->select($sql, ['data' => 'sofia/gateway/' . $id . '/%'], 'column') !== 0) {
			throw new api_exception(409, 'conflict', 'The gateway is used by one or more outbound routes. Delete those first.');
		}

		$array = ['gateways' => [['gateway_uuid' => $id, 'domain_uuid' => $this->domain_uuid]]];
		$this->delete_rows($array, [], self::app_name, self::app_uuid);

		$sql = "select count(*) from v_gateways where gateway_uuid = :gateway_uuid ";
		if ((int)$this->database->select($sql, ['gateway_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The gateway could not be deleted.');
		}

		$this->reload([$row['profile']], [$row['profile'] => $id]);
		api_response::send(204);
	}

	/**
	 * Make FreeSWITCH pick up gateway changes.
	 *
	 * @param array      $profiles SIP profiles to rescan
	 * @param array|null $stop     Profile => gateway uuid to stop first
	 */
	private function reload(array $profiles, ?array $stop): void {
		//clear the cached sofia configuration
		$cache = new cache($this->settings);
		$cache->delete(gethostname() . ':configuration:sofia.conf');

		$event_socket = event_socket::create();
		if (!$event_socket->is_connected()) {
			error_log('api: event socket not connected; gateway changes load when the SIP profile is next rescanned');
			return;
		}
		foreach ($stop ?? [] as $profile => $gateway_uuid) {
			event_socket::api('sofia profile ' . $this->profile_name($profile) . ' killgw ' . $gateway_uuid);
		}
		foreach (array_unique(array_map([$this, 'profile_name'], $profiles)) as $profile) {
			event_socket::api('sofia profile ' . $profile . ' rescan');
		}
	}

	/**
	 * A profile name that is safe to put in an event socket command.
	 */
	private function profile_name(?string $profile): string {
		return (!empty($profile) && preg_match('/^[A-Za-z0-9_-]+$/', $profile)) ? $profile : 'external';
	}

	/**
	 * Gateways loaded from XML files are not supported; see the class comment.
	 */
	private function require_database_gateways(): void {
		if (!empty($this->settings->get('switch', 'sip_profiles'))) {
			throw new api_exception(409, 'unsupported', "This server loads gateways from XML files (the 'switch > sip_profiles' setting). Manage gateways in the GUI.");
		}
	}

	/**
	 * Columns the user may read; credentials need gateway_edit.
	 */
	private function columns(bool $all = false): array {
		$columns = array_merge(self::read_only, array_keys(self::fields));
		if (!$all && !permission_exists('gateway_edit')) {
			$columns = array_values(array_diff($columns, ['password']));
		}
		return $columns;
	}

	private function find(string $id, bool $all = false): array {
		$sql = "select " . implode(', ', $this->columns($all)) . " from v_gateways ";
		$sql .= "where domain_uuid = :domain_uuid and gateway_uuid = :gateway_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'gateway_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Gateway not found.');
		}
		return $row;
	}

	/**
	 * Check a complete record.
	 */
	private function check(array $record): void {
		$errors = [];
		foreach (['gateway', 'proxy', 'expire_seconds', 'retry_seconds', 'profile'] as $name) {
			if (!isset($record[$name]) || $record[$name] === '') {
				$errors[$name] = 'Required.';
			}
		}
		if (($record['register'] ?? 'false') === 'true') {
			foreach (['username', 'password'] as $name) {
				if (!isset($record[$name]) || $record[$name] === '') {
					$errors[$name] = 'Required when register is true.';
				}
			}
		}
		$this->stop_on_errors($errors);

		//the profile must exist
		$sql = "select count(*) from v_sip_profiles where sip_profile_name = :profile and sip_profile_enabled = true ";
		if ((int)$this->database->select($sql, ['profile' => $record['profile']], 'column') === 0) {
			throw new api_exception(422, 'validation_failed', 'One or more fields are invalid.', ['profile' => 'Unknown SIP profile.']);
		}
	}

	/**
	 * Validate the request body and return the fields to save.
	 */
	private function input(): array {
		$errors = [];
		$input = $this->convert($this->request->body, self::fields, self::read_only, $errors);

		if (isset($input['register_transport']) && !in_array($input['register_transport'], ['', 'udp', 'tcp', 'tls'], true)) {
			$errors['register_transport'] = "Must be 'udp', 'tcp', 'tls' or empty.";
		}
		if (isset($input['sip_cid_type']) && !in_array($input['sip_cid_type'], ['', 'none', 'pid', 'rpid'], true)) {
			$errors['sip_cid_type'] = "Must be 'none', 'pid', 'rpid' or empty.";
		}
		foreach (['expire_seconds', 'retry_seconds', 'ping', 'ping_min', 'ping_max'] as $name) {
			if (isset($input[$name]) && $input[$name] !== '' && ((int)$input[$name] < 1 || (int)$input[$name] > 65535)) {
				$errors[$name] = 'Must be between 1 and 65535.';
			}
		}
		//these become attributes of the gateway's configuration
		foreach (['proxy', 'register_proxy', 'outbound_proxy', 'realm', 'from_domain'] as $name) {
			if (isset($input[$name]) && $input[$name] !== '' && !preg_match('/^[A-Za-z0-9._:;=\-\[\]]+$/', $input[$name])) {
				$errors[$name] = 'Must be a host name or address, optionally with a port.';
			}
		}

		$this->stop_on_errors($errors);
		return $input;
	}

}

?>
