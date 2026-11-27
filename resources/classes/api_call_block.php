<?php

/**
 * /v1/call_block
 *
 * A call block entry stops calls from (inbound) or to (outbound) a number
 * or caller ID name, for the whole domain or for one extension, and says
 * what happens to such a call.
 *
 *   POST /v1/call_block
 *   {"call_block_country_code": "1", "call_block_number": "5551234567", "call_block_action": "reject"}
 *
 * Follows app/call_block/call_block_edit.php and the call_block class,
 * including enabling the domain's call_block dialplan when an entry is
 * saved. Users without the call_block_extension permission only work with
 * the entries of the extensions assigned to them.
 *
 * Entries always belong to the current domain; global entries
 * (call_block_domain), blocking straight from recent calls, copying and
 * toggling are not handled.
 */
class api_call_block extends api_resource {

	const app_name = 'call_block';
	const app_uuid = '9ed63276-e085-4897-839c-4f2e36d92d6c';

	//the app_uuid of the call_block dialplan
	const dialplan_app_uuid = 'b1b31930-d0ee-4395-a891-04df94599f1f';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'call_block_direction' => ['string', null],
		'extension_uuid' => ['string', null],
		'call_block_name' => ['string', null],
		'call_block_country_code' => ['string', null],
		'call_block_number' => ['string', null],
		'call_block_action' => ['string', null],
		'call_block_enabled' => ['boolean', null],
		'call_block_description' => ['string', null],
	];

	const read_only = [
		'call_block_uuid', 'domain_uuid', 'extension', 'call_block_count', 'call_block_app', 'call_block_data',
		'date_added', 'insert_date', 'update_date',
	];

	/**
	 * Actions with a destination: name => [permission, table, column, extra where]
	 */
	const destination_actions = [
		'extension' => ['call_block_extension', 'v_extensions', 'extension', "and enabled = 'true' "],
		'ivr' => ['call_block_ivr', 'v_ivr_menus', 'ivr_menu_extension', ''],
		'ring_group' => ['call_block_ring_group', 'v_ring_groups', 'ring_group_extension', ''],
		'voicemail' => ['call_block_voicemail', 'v_voicemails', 'voicemail_id', "and voicemail_enabled = 'true' "],
	];

	/**
	 * GET /v1/call_block?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('call_block_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$parameters = ['domain_uuid' => $this->domain_uuid];
		$where = "where c.domain_uuid = :domain_uuid " . $this->scope($parameters);
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(c.call_block_name) like :search or lower(c.call_block_direction) like :search or lower(c.call_block_number) like :search ";
			$where .= "or lower(c.call_block_app) like :search or lower(c.call_block_data) like :search or lower(c.call_block_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_call_block as c " . $where, $parameters, 'column');
		$sql = $this->select() . $where;
		$sql .= "order by c.call_block_country_code asc, c.call_block_number asc, c.call_block_name asc, c.call_block_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row = $this->output($row);
		}

		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/call_block/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('call_block_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/call_block
	 */
	public function create(): void {
		$this->require_permission('call_block_add');
		$input = $this->input(null);

		$record = $input + [
			'call_block_direction' => 'inbound',
			'extension_uuid' => '',
			'call_block_name' => '',
			'call_block_country_code' => '',
			'call_block_number' => '',
			'call_block_app' => 'reject',
			'call_block_data' => '',
			'call_block_enabled' => 'true',
			'call_block_description' => '',
		];
		$record['call_block_uuid'] = uuid();
		$record['domain_uuid'] = $this->domain_uuid;
		$record['call_block_count'] = '0';
		$record['date_added'] = (string)time();

		$this->store($record);
		$this->clear_cache($record['call_block_country_code'], $record['call_block_number']);
		api_response::data($this->find($record['call_block_uuid']), 201);
	}

	/**
	 * PUT or PATCH /v1/call_block/<uuid>
	 * Only the fields that are sent are changed.
	 */
	public function update(string $id): void {
		$this->require_permission('call_block_edit');
		$before = $this->find($id);
		$input = $this->input($before);
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$record = $input;
		$record['call_block_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		//the page sets the date again on every save
		$record['date_added'] = (string)time();

		$this->store($record);
		$this->clear_cache($before['call_block_country_code'], $before['call_block_number']);
		$this->clear_cache($input['call_block_country_code'] ?? $before['call_block_country_code'], $input['call_block_number'] ?? $before['call_block_number']);
		api_response::data($this->find($id));
	}

	/**
	 * DELETE /v1/call_block/<uuid>
	 */
	public function delete(string $id): void {
		$this->require_permission('call_block_delete');
		$row = $this->find($id);

		$array['call_block'][0]['call_block_uuid'] = $id;
		$array['call_block'][0]['domain_uuid'] = $this->domain_uuid;
		$this->delete_rows($array, [], self::app_name, self::app_uuid);

		$sql = "select count(*) from v_call_block where call_block_uuid = :call_block_uuid ";
		if ((int)$this->database->select($sql, ['call_block_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The call block entry could not be deleted.');
		}

		$this->clear_cache($row['call_block_country_code'], $row['call_block_number']);
		api_response::send(204);
	}

	/**
	 * Save the entry and, as the page does on every save, enable the
	 * domain's call_block dialplan if it is disabled; without it FreeSWITCH
	 * never looks at the entries.
	 */
	private function store(array $record): void {
		$array = ['call_block' => [$record]];

		$sql = "select dialplan_uuid, dialplan_context from v_dialplans ";
		$sql .= "where domain_uuid = :domain_uuid and app_uuid = '" . self::dialplan_app_uuid . "' ";
		$sql .= "and dialplan_enabled is not true ";
		$dialplans = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid], 'all');
		$dialplans = is_array($dialplans) ? $dialplans : [];
		foreach ($dialplans as $dialplan) {
			$array['dialplans'][] = ['dialplan_uuid' => $dialplan['dialplan_uuid'], 'domain_uuid' => $this->domain_uuid, 'dialplan_enabled' => 'true'];
		}

		$permissions = permissions::new();
		if (!empty($dialplans)) {
			$permissions->add('dialplan_edit', 'temp');
		}
		try {
			$this->save($array, self::app_name, self::app_uuid);
		}
		finally {
			if (!empty($dialplans)) {
				$permissions->delete('dialplan_edit', 'temp');
			}
		}

		//make FreeSWITCH read the dialplan that was enabled
		if (!empty($dialplans)) {
			$cache = new cache($this->settings);
			foreach (array_unique(array_column($dialplans, 'dialplan_context')) as $context) {
				if (is_string($context) && preg_match('/^[A-Za-z0-9._-]+$/D', $context)) {
					$cache->delete('dialplan:' . $context);
				}
			}
		}
	}

	/**
	 * Clear the cache of a number, with the keys the page
	 * ("app:call_block:<domain>:<country code><number>") and the call_block
	 * class ("app:call_block:<domain>:<number>") use.
	 */
	private function clear_cache($country_code, $number): void {
		$country_code = (string)$country_code;
		$number = (string)$number;
		if ($number === '' || !preg_match('/^[0-9]*$/D', $country_code) || !preg_match('#^[0-9./]+$#D', $number) || strpos($number, '..') !== false) {
			return;
		}
		$cache = new cache($this->settings);
		$cache->delete('app:call_block:' . $this->domain_name . ':' . $country_code . $number);
		if ($country_code !== '') {
			$cache->delete('app:call_block:' . $this->domain_name . ':' . $number);
		}
	}

	/**
	 * Does the GUI limit this user to the entries of their own extensions?
	 */
	private function restricted(): bool {
		return !permission_exists('call_block_extension');
	}

	/**
	 * The enabled extensions assigned to the API key's user in this domain,
	 * ordered by extension; what the GUI keeps in
	 * $_SESSION['user']['extension'] after login.
	 */
	private function assigned_extension_uuids(): array {
		if (!is_uuid($this->user_uuid)) {
			return [];
		}
		$sql = "select e.extension_uuid from v_extension_users as u, v_extensions as e ";
		$sql .= "where e.domain_uuid = :domain_uuid ";
		$sql .= "and e.extension_uuid = u.extension_uuid ";
		$sql .= "and u.user_uuid = :user_uuid ";
		$sql .= "and e.enabled = 'true' ";
		$sql .= "order by e.extension asc ";
		$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'user_uuid' => $this->user_uuid], 'all');
		$uuids = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			if (is_uuid($row['extension_uuid'])) {
				$uuids[] = $row['extension_uuid'];
			}
		}
		return $uuids;
	}

	/**
	 * The where clause that limits a user without call_block_extension to
	 * the entries of their own extensions.
	 */
	private function scope(array &$parameters): string {
		if (!$this->restricted()) {
			return '';
		}
		$assigned = $this->assigned_extension_uuids();
		if (empty($assigned)) {
			return "and false ";
		}
		$names = [];
		foreach ($assigned as $i => $uuid) {
			$names[] = ':assigned_extension_uuid_' . $i;
			$parameters['assigned_extension_uuid_' . $i] = $uuid;
		}
		return "and c.extension_uuid in (" . implode(', ', $names) . ") ";
	}

	private function select(): string {
		$sql = "select c.call_block_uuid, c.domain_uuid, c.call_block_direction, c.extension_uuid, e.extension, ";
		$sql .= "c.call_block_name, c.call_block_country_code, c.call_block_number, c.call_block_count, ";
		$sql .= "c.call_block_app, c.call_block_data, c.date_added, c.call_block_enabled, c.call_block_description, ";
		$sql .= "c.insert_date, c.update_date ";
		$sql .= "from v_call_block as c ";
		$sql .= "left join v_extensions as e on e.extension_uuid = c.extension_uuid and e.domain_uuid = c.domain_uuid ";
		return $sql;
	}

	/**
	 * Add the action in the form it is sent: "reject" or "extension:101".
	 */
	private function output(array $row): array {
		$action = (string)$row['call_block_app'];
		if ((string)$row['call_block_data'] !== '') {
			$action .= ':' . $row['call_block_data'];
		}
		$row['call_block_action'] = $action !== '' ? $action : null;
		return $row;
	}

	private function find(string $id): array {
		$parameters = ['domain_uuid' => $this->domain_uuid, 'call_block_uuid' => $id];
		$sql = $this->select() . "where c.domain_uuid = :domain_uuid and c.call_block_uuid = :call_block_uuid " . $this->scope($parameters);
		$row = is_uuid($id) ? $this->database->select($sql, $parameters, 'row') : null;
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Call block entry not found.');
		}
		return $this->output($row);
	}

	/**
	 * Validate the request body.
	 *
	 * @param array|null $before The stored row on an update
	 *
	 * @return array Fields to save
	 */
	private function input(?array $before): array {
		$errors = [];
		$input = $this->convert($this->request->body, self::fields, self::read_only, $errors);

		if (array_key_exists('call_block_direction', $input) && !in_array($input['call_block_direction'], ['inbound', 'outbound'], true)) {
			$errors['call_block_direction'] = "Must be 'inbound' or 'outbound'.";
		}
		if (array_key_exists('call_block_enabled', $input) && $input['call_block_enabled'] === '') {
			$errors['call_block_enabled'] = 'Must be true or false.';
		}
		if (isset($input['call_block_country_code']) && $input['call_block_country_code'] !== '' && !preg_match('/^[0-9]{1,6}$/D', $input['call_block_country_code'])) {
			$errors['call_block_country_code'] = 'Must be 1 to 6 digits.';
		}
		if (isset($input['call_block_number']) && $input['call_block_number'] !== '' && !preg_match('/^[0-9]{1,32}$/D', $input['call_block_number'])) {
			$errors['call_block_number'] = 'Must be 1 to 32 digits.';
		}

		//an entry needs a name or a number to match calls with
		$name = array_key_exists('call_block_name', $input) ? $input['call_block_name'] : (string)($before['call_block_name'] ?? '');
		$number = array_key_exists('call_block_number', $input) ? $input['call_block_number'] : (string)($before['call_block_number'] ?? '');
		if ($name === '' && $number === '' && !isset($errors['call_block_number'])) {
			$errors['call_block_number'] = "Send 'call_block_number', 'call_block_name' or both.";
		}

		//the extension the entry is for
		if ($this->restricted()) {
			//without call_block_extension: one of the user's own extensions, the first by default as on the page
			$assigned = $this->assigned_extension_uuids();
			if (empty($assigned)) {
				throw new api_exception(403, 'forbidden', "This user has no extension assigned; blocking calls for other extensions requires the 'call_block_extension' permission.");
			}
			if (array_key_exists('extension_uuid', $input)) {
				if (!in_array(strtolower($input['extension_uuid']), array_map('strtolower', $assigned), true)) {
					$errors['extension_uuid'] = "Must be an extension assigned to this user; other extensions require the 'call_block_extension' permission.";
				}
			}
			elseif ($before === null) {
				$input['extension_uuid'] = $assigned[0];
			}
		}
		elseif (isset($input['extension_uuid']) && $input['extension_uuid'] !== '' && strtolower($input['extension_uuid']) !== strtolower((string)($before['extension_uuid'] ?? ''))) {
			//empty means every extension; otherwise an enabled extension of the domain
			$sql = "select count(*) from v_extensions where domain_uuid = :domain_uuid and extension_uuid = :extension_uuid and enabled = 'true' ";
			if (!is_uuid($input['extension_uuid']) || (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'extension_uuid' => $input['extension_uuid']], 'column') === 0) {
				$errors['extension_uuid'] = 'No enabled extension with this uuid in this domain.';
			}
		}

		//the action: "reject", "busy", "hold", or one with a destination as "extension:101"
		if (array_key_exists('call_block_action', $input)) {
			$parts = explode(':', $input['call_block_action'], 2);
			$app = $parts[0];
			$data = $parts[1] ?? '';
			unset($input['call_block_action']);
			if (in_array($app, ['reject', 'busy', 'hold'], true) && count($parts) === 1) {
				$input['call_block_app'] = $app;
				$input['call_block_data'] = '';
			}
			elseif (isset(self::destination_actions[$app]) && $data !== '') {
				[$permission, $table, $column, $extra] = self::destination_actions[$app];
				if (!permission_exists($permission)) {
					throw new api_exception(403, 'forbidden', "The '$app' action requires the '$permission' permission.");
				}
				$sql = "select count(*) from " . $table . " where domain_uuid = :domain_uuid and " . $column . " = :data " . $extra;
				if (!preg_match('/^[A-Za-z0-9*#+_.-]{1,64}$/D', $data) || (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'data' => $data], 'column') === 0) {
					$errors['call_block_action'] = "The destination of the '$app' action was not found in this domain.";
				}
				else {
					$input['call_block_app'] = $app;
					$input['call_block_data'] = $data;
				}
			}
			else {
				$errors['call_block_action'] = "Must be 'reject', 'busy', 'hold', 'extension:<extension>', 'ivr:<ivr menu extension>', 'ring_group:<ring group extension>' or 'voicemail:<voicemail id>'.";
			}
		}

		$this->stop_on_errors($errors);
		return $input;
	}

}

?>
