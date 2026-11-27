<?php

/**
 * /v1/call_flows
 *
 * A call flow is an extension number that sends calls to one of two
 * destinations, such as day and night mode. Dialing its feature code switches
 * between the two.
 *
 *   POST /v1/call_flows
 *   {"call_flow_name": "Day Night", "call_flow_extension": "30", "call_flow_feature_code": "*30",
 *    "call_flow_label": "Day", "destination": "transfer:6000 XML <domain>",
 *    "call_flow_alternate_label": "Night", "alternate_destination": "transfer:*99101 XML <domain>"}
 *
 * Follows app/call_flows/call_flow_edit.php, including the dialplan it creates
 * for the number and the feature code, and the presence event that sets the
 * BLF lamp of phones that watch the feature code. Sounds other than the ones
 * the GUI lists are not handled.
 */
class api_call_flows extends api_resource {

	const app_name = 'call_flows';
	const app_uuid = 'b1b70f85-6b42-429b-8c5a-60c8b02b7d14';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'call_flow_name' => ['string', null],
		'call_flow_extension' => ['string', null],
		'call_flow_feature_code' => ['string', null],
		'call_flow_status' => ['boolean', null],
		'call_flow_pin_number' => ['string', null],
		'call_flow_label' => ['string', null],
		'call_flow_sound' => ['string', null],
		'call_flow_alternate_label' => ['string', null],
		'call_flow_alternate_sound' => ['string', null],
		'call_flow_context' => ['string', 'call_flow_context'],
		'call_flow_enabled' => ['boolean', null],
		'call_flow_description' => ['string', null],
	];

	const read_only = [
		'call_flow_uuid', 'domain_uuid', 'dialplan_uuid',
		'call_flow_app', 'call_flow_data', 'call_flow_alternate_app', 'call_flow_alternate_data',
		'insert_date', 'update_date',
	];

	/**
	 * GET /v1/call_flows?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('call_flow_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(call_flow_name) like :search or call_flow_extension like :search or call_flow_feature_code like :search or lower(call_flow_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_call_flows " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_call_flows " . $where;
		$sql .= "order by call_flow_extension asc, call_flow_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row = $this->present($row);
		}

		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/call_flows/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('call_flow_view');
		api_response::data($this->present($this->find($id)));
	}

	/**
	 * POST /v1/call_flows
	 */
	public function create(): void {
		$this->require_permission('call_flow_add');
		$input = $this->input(null);

		$errors = [];
		foreach (['call_flow_name', 'call_flow_extension'] as $name) {
			if (!isset($input[$name]) || $input[$name] === '') {
				$errors[$name] = 'Required.';
			}
		}
		if (empty($input['call_flow_app'])) {
			$errors['destination'] = 'Required.';
		}
		$this->stop_on_errors($errors);

		$record = $input + [
			'call_flow_feature_code' => '',
			'call_flow_status' => 'true',
			'call_flow_context' => $this->domain_name,
			'call_flow_enabled' => 'true',
			'call_flow_description' => '',
		];
		$this->check_numbers($record['call_flow_extension'], $record['call_flow_feature_code'], null);

		$record['call_flow_uuid'] = uuid();
		$record['domain_uuid'] = $this->domain_uuid;
		$record['dialplan_uuid'] = uuid();

		$this->store($record, $record);
		api_response::data($this->present($this->find($record['call_flow_uuid'])), 201);
	}

	/**
	 * PUT or PATCH /v1/call_flows/<uuid>
	 * Only the fields that are sent are changed.
	 */
	public function update(string $id): void {
		$this->require_permission('call_flow_edit');
		$before = $this->find($id, true);
		$input = $this->input($before);
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		foreach (['call_flow_name', 'call_flow_extension', 'call_flow_context'] as $name) {
			if (array_key_exists($name, $input) && $input[$name] === '') {
				$errors[$name] = 'Cannot be empty.';
			}
		}
		if (array_key_exists('call_flow_app', $input) && $input['call_flow_app'] === '') {
			$errors['destination'] = 'Cannot be empty.';
		}
		$this->stop_on_errors($errors);

		//the fields that are saved
		$record = $input;
		$record['call_flow_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		$record['dialplan_uuid'] = is_uuid($before['dialplan_uuid']) ? $before['dialplan_uuid'] : uuid();

		//the dialplan and the presence event are built from the whole record
		$whole = $record + [
			'call_flow_name' => (string)$before['call_flow_name'],
			'call_flow_extension' => (string)$before['call_flow_extension'],
			'call_flow_feature_code' => (string)$before['call_flow_feature_code'],
			'call_flow_status' => (string)$before['call_flow_status'],
			'call_flow_context' => !empty($before['call_flow_context']) ? $before['call_flow_context'] : $this->domain_name,
			'call_flow_enabled' => $before['call_flow_enabled'] ? 'true' : 'false',
			'call_flow_description' => (string)$before['call_flow_description'],
		];
		$record['call_flow_context'] = $whole['call_flow_context'];
		if ($whole['call_flow_extension'] !== (string)$before['call_flow_extension'] || $whole['call_flow_feature_code'] !== (string)$before['call_flow_feature_code']) {
			$this->check_numbers($whole['call_flow_extension'], $whole['call_flow_feature_code'], $id);
		}

		$this->store($record, $whole);
		if (!empty($before['call_flow_context']) && $before['call_flow_context'] !== $whole['call_flow_context']) {
			$this->clear_cache($before['call_flow_context']);
		}
		api_response::data($this->present($this->find($id)));
	}

	/**
	 * DELETE /v1/call_flows/<uuid>
	 * Removes the call flow with its dialplan.
	 */
	public function delete(string $id): void {
		$this->require_permission('call_flow_delete');
		$row = $this->find($id, true);

		$array = [];
		$array['call_flows'][0]['call_flow_uuid'] = $id;
		$array['call_flows'][0]['domain_uuid'] = $this->domain_uuid;
		$temporary = [];
		if (is_uuid($row['dialplan_uuid'])) {
			$array['dialplans'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplans'][0]['domain_uuid'] = $this->domain_uuid;
			$array['dialplan_details'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplan_details'][0]['domain_uuid'] = $this->domain_uuid;
			$temporary = ['dialplan_delete', 'dialplan_detail_delete'];
		}
		$this->delete_rows($array, $temporary, self::app_name, self::app_uuid);

		$sql = "select count(*) from v_call_flows where call_flow_uuid = :call_flow_uuid ";
		if ((int)$this->database->select($sql, ['call_flow_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The call flow could not be deleted.');
		}

		$this->clear_cache($row['call_flow_context']);
		api_response::send(204);
	}

	/**
	 * Save the call flow with its dialplan, then make FreeSWITCH read the
	 * dialplan again and update the phones that watch the feature code.
	 *
	 * @param array $record The fields to save
	 * @param array $whole  The record with every field the dialplan is built from
	 */
	private function store(array $record, array $whole): void {
		//escape the special characters of the numbers for the regular expressions
		$extension = str_replace(['*', '+'], ['\*', '\+'], $whole['call_flow_extension']);
		$feature_code = $whole['call_flow_feature_code'];
		if (substr($feature_code, 0, 5) !== 'flow+') {
			//the feature code can also be dialed as flow+<feature code>
			$feature_code = '(?:flow+)?' . $feature_code;
		}
		$feature_code = str_replace(['*', '+'], ['\*', '\+'], $feature_code);

		//dialplan
		$xml = "<extension name=\"" . $this->xml($whole['call_flow_name']) . "\" continue=\"\" uuid=\"" . $this->xml($record['dialplan_uuid']) . "\">\n";
		if ($whole['call_flow_feature_code'] !== '') {
			$xml .= "	<condition field=\"destination_number\" expression=\"^" . $this->xml($feature_code) . "$\" break=\"on-true\">\n";
			$xml .= "		<action application=\"answer\" data=\"\"/>\n";
			$xml .= "		<action application=\"sleep\" data=\"200\"/>\n";
			$xml .= "		<action application=\"set\" data=\"feature_code=true\"/>\n";
			$xml .= "		<action application=\"set\" data=\"call_flow_uuid=" . $this->xml($record['call_flow_uuid']) . "\"/>\n";
			$xml .= "		<action application=\"lua\" data=\"call_flow.lua\"/>\n";
			$xml .= "	</condition>\n";
		}
		$xml .= "	<condition field=\"destination_number\" expression=\"^" . $this->xml($extension) . "$\">\n";
		$xml .= "		<action application=\"set\" data=\"call_flow_uuid=" . $this->xml($record['call_flow_uuid']) . "\"/>\n";
		$xml .= "		<action application=\"lua\" data=\"call_flow.lua\"/>\n";
		$xml .= "	</condition>\n";
		$xml .= "</extension>\n";

		$dialplan = [
			'domain_uuid' => $this->domain_uuid,
			'dialplan_uuid' => $record['dialplan_uuid'],
			'dialplan_name' => $whole['call_flow_name'],
			'dialplan_number' => $whole['call_flow_extension'],
			'dialplan_context' => $whole['call_flow_context'],
			'dialplan_continue' => 'false',
			'dialplan_xml' => $xml,
			'dialplan_order' => '333',
			'dialplan_enabled' => $whole['call_flow_enabled'],
			'dialplan_description' => $whole['call_flow_description'],
			'app_uuid' => self::app_uuid,
		];

		//save, with temporary permissions for the dialplan as the GUI does
		$permissions = permissions::new();
		$permissions->add('dialplan_add', 'temp');
		$permissions->add('dialplan_edit', 'temp');
		try {
			$this->save(['call_flows' => [$record], 'dialplans' => [$dialplan]], self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete('dialplan_add', 'temp');
			$permissions->delete('dialplan_edit', 'temp');
		}

		//update the phones that watch the feature code, the same event the GUI sends
		if ($whole['call_flow_feature_code'] !== '') {
			$event_socket = event_socket::create();
			if ($event_socket->is_connected()) {
				$user = 'flow+' . $whole['call_flow_feature_code'] . '@' . $this->domain_name;
				$event = "sendevent PRESENCE_IN\n";
				$event .= "proto: flow\n";
				$event .= "event_type: presence\n";
				$event .= "alt_event_type: dialog\n";
				$event .= "Presence-Call-Direction: outbound\n";
				$event .= "state: Active (1 waiting)\n";
				$event .= "from: " . $user . "\n";
				$event .= "login: " . $user . "\n";
				$event .= "unique-id: " . $record['call_flow_uuid'] . "\n";
				$event .= "answer-state: " . ($whole['call_flow_status'] === 'true' ? 'confirmed' : 'terminated') . "\n";
				event_socket::command($event);
			}
		}

		$this->clear_cache($whole['call_flow_context']);
	}

	private function clear_cache(?string $context): void {
		$cache = new cache($this->settings);
		$cache->delete('dialplan:' . (!empty($context) ? $context : $this->domain_name));
	}

	/**
	 * Escape a value for a dialplan XML attribute. The same as xml::sanitize()
	 * and also escapes quotes, which xml::sanitize() leaves as they are.
	 */
	private function xml($value): string {
		return htmlspecialchars(preg_replace('/\$\{[^}]+\}/', '', (string)$value), ENT_QUOTES | ENT_XML1);
	}

	private function settings_array(): array {
		return ['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid];
	}

	/**
	 * The select columns. The PIN is only given to users who may edit call flows.
	 */
	private function columns(bool $all = false): string {
		$columns = array_merge(self::read_only, array_keys(self::fields));
		if (!$all && !permission_exists('call_flow_edit')) {
			$columns = array_values(array_diff($columns, ['call_flow_pin_number']));
		}
		return implode(', ', $columns);
	}

	private function find(string $id, bool $all = false): array {
		$sql = "select " . $this->columns($all) . " from v_call_flows ";
		$sql .= "where domain_uuid = :domain_uuid and call_flow_uuid = :call_flow_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'call_flow_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Call flow not found.');
		}
		return $row;
	}

	/**
	 * Give the status as a boolean and add the client form of the destinations.
	 */
	private function present(array $row): array {
		//FreeSWITCH treats an empty status as true
		$row['call_flow_status'] = $row['call_flow_status'] !== 'false';
		$row['destination'] = !empty($row['call_flow_app']) ? $row['call_flow_app'] . ':' . $row['call_flow_data'] : null;
		$row['alternate_destination'] = !empty($row['call_flow_alternate_app']) ? $row['call_flow_alternate_app'] . ':' . $row['call_flow_alternate_data'] : null;
		return $row;
	}

	/**
	 * The extension and the feature code must not be used by an extension, a
	 * ring group, an IVR menu or another call flow in the domain.
	 */
	private function check_numbers(string $extension, string $feature_code, ?string $exclude_uuid): void {
		if ($feature_code !== '' && $feature_code === $extension) {
			throw new api_exception(409, 'conflict', 'The feature code must be different from the extension.');
		}
		foreach (array_filter([$extension, $feature_code], 'strlen') as $number) {
			$parameters = ['domain_uuid' => $this->domain_uuid, 'number' => $number];
			$sql = "select ";
			$sql .= "(select count(*) from v_extensions where domain_uuid = :domain_uuid and (extension = :number or number_alias = :number)) + ";
			$sql .= "(select count(*) from v_ring_groups where domain_uuid = :domain_uuid and ring_group_extension = :number) + ";
			$sql .= "(select count(*) from v_ivr_menus where domain_uuid = :domain_uuid and ivr_menu_extension = :number) + ";
			$sql .= "(select count(*) from v_call_flows where domain_uuid = :domain_uuid and (call_flow_extension = :number or call_flow_feature_code = :number)";
			if ($exclude_uuid !== null) {
				$sql .= " and call_flow_uuid <> :call_flow_uuid";
				$parameters['call_flow_uuid'] = $exclude_uuid;
			}
			$sql .= ") ";
			if ((int)$this->database->select($sql, $parameters, 'column') !== 0) {
				throw new api_exception(409, 'conflict', "The number '$number' is already in use.");
			}
		}
	}

	/**
	 * Check a sound against what the GUI offers: a recording of the domain, a
	 * phrase of the domain or a sound file.
	 *
	 * @return string|null The error message, null when the value is accepted
	 */
	private function check_sound(string $value, ?string $current): ?string {
		if ($value === '' || ($current !== null && $value === $current)) {
			return null;
		}

		//recordings, by file name or with the full path
		$filename = $value;
		$path = rtrim((string)$this->settings->get('switch', 'recordings', ''), '/') . '/' . $this->domain_name . '/';
		if (strlen($path) > 2 && strpos($value, $path) === 0) {
			$filename = substr($value, strlen($path));
		}
		$sql = "select count(*) from v_recordings where domain_uuid = :domain_uuid and recording_filename = :recording_filename ";
		if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'recording_filename' => $filename], 'column') !== 0) {
			return null;
		}

		//phrases
		if (preg_match('/^phrase:(.+)$/', $value, $matches) && is_uuid($matches[1])) {
			$sql = "select count(*) from v_phrases where domain_uuid = :domain_uuid and phrase_uuid = :phrase_uuid ";
			if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'phrase_uuid' => $matches[1]], 'column') !== 0) {
				return null;
			}
			return 'Not a phrase in this domain.';
		}

		//sound files
		$file = new file($this->settings_array());
		if (in_array($value, $file->sounds(), true)) {
			return null;
		}
		return 'Must be a recording, phrase or sound file that exists, for example "ivr/ivr-day_mode.wav".';
	}

	/**
	 * Validate the request body.
	 *
	 * @param array|null $before The stored call flow on update, null on create
	 *
	 * @return array The fields to save
	 */
	private function input(?array $before): array {
		$body = $this->request->body;
		$special = [];
		foreach (['destination', 'alternate_destination'] as $name) {
			if (array_key_exists($name, $body)) {
				$special[$name] = $body[$name];
				unset($body[$name]);
			}
		}

		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);

		//numbers
		if (isset($input['call_flow_extension']) && $input['call_flow_extension'] !== '' && !preg_match('/^[0-9*#]{1,20}$/', $input['call_flow_extension'])) {
			$errors['call_flow_extension'] = 'May only contain digits, * and #.';
		}
		if (isset($input['call_flow_feature_code']) && $input['call_flow_feature_code'] !== '' && !preg_match('/^(flow\+)?[0-9*#]{1,20}$/', $input['call_flow_feature_code'])) {
			$errors['call_flow_feature_code'] = "May only contain digits, * and #, optionally after 'flow+'.";
		}
		if (isset($input['call_flow_pin_number']) && !preg_match('/^\d*$/', $input['call_flow_pin_number'])) {
			$errors['call_flow_pin_number'] = 'May only contain digits.';
		}
		if (isset($input['call_flow_context']) && !preg_match('/^[A-Za-z0-9._\-]+$/', $input['call_flow_context'])) {
			$errors['call_flow_context'] = 'Cannot be empty. May only contain letters, digits, dot, dash and underscore.';
		}

		//switches cannot be cleared
		foreach (['call_flow_status', 'call_flow_enabled'] as $name) {
			if (isset($input[$name]) && $input[$name] === '') {
				$errors[$name] = 'Must be true or false.';
			}
		}

		//sounds
		foreach (['call_flow_sound', 'call_flow_alternate_sound'] as $name) {
			if (isset($input[$name]) && !isset($errors[$name])) {
				$error = $this->check_sound($input[$name], isset($before[$name]) ? (string)$before[$name] : null);
				if ($error !== null) {
					$errors[$name] = $error;
				}
			}
		}

		//where the calls go, in each of the two states
		$validator = null;
		foreach (['destination' => 'call_flow_', 'alternate_destination' => 'call_flow_alternate_'] as $name => $prefix) {
			if (!array_key_exists($name, $special)) {
				continue;
			}
			$destination = $special[$name];
			if ($destination === null || $destination === '' || $destination === ':') {
				$input[$prefix . 'app'] = '';
				$input[$prefix . 'data'] = '';
				continue;
			}
			if (!is_string($destination) || strpos($destination, ':') === false || strlen($destination) > 255 || preg_match('/[\x00-\x1f\x7f]/', $destination)) {
				$errors[$name] = "Must be in the form 'app:data', for example 'transfer:101 XML " . $this->domain_name . "'.";
				continue;
			}
			if ($validator === null) {
				$validator = new destinations($this->settings_array());
			}
			if (!$validator->valid($destination)) {
				$errors[$name] = 'Not a destination this user may route calls to in this domain.';
				continue;
			}
			[$app, $data] = explode(':', $destination, 2);
			$input[$prefix . 'app'] = $app;
			$input[$prefix . 'data'] = $data;
		}

		$this->stop_on_errors($errors);
		return $input;
	}

}

?>
