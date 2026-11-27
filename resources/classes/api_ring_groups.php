<?php

/**
 * /v1/ring_groups
 *
 * A ring group is an extension number that rings a list of destinations.
 *
 *   POST /v1/ring_groups
 *   {"ring_group_name": "Main", "ring_group_extension": "6000",
 *    "destinations": [{"destination_number": "101"}, {"destination_number": "102"}]}
 *
 * Follows app/ring_groups/ring_group_edit.php, including the dialplan it
 * creates for the ring group's number. Destination number ranges and
 * generating a greeting from text are not handled.
 */
class api_ring_groups extends api_resource {

	const app_name = 'ring_groups';
	const app_uuid = '1d61fb65-1eec-bc73-a6ee-a6203b4fe6f2';

	const strategies = ['simultaneous', 'sequence', 'enterprise', 'rollover', 'random'];

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'ring_group_name' => ['string', null],
		'ring_group_extension' => ['string', null],
		'ring_group_strategy' => ['string', null],
		'ring_group_call_timeout' => ['integer', null],
		'ring_group_caller_id_name' => ['string', 'ring_group_caller_id_name'],
		'ring_group_caller_id_number' => ['string', 'ring_group_caller_id_number'],
		'ring_group_cid_name_prefix' => ['string', 'ring_group_cid_name_prefix'],
		'ring_group_cid_number_prefix' => ['string', 'ring_group_cid_number_prefix'],
		'ring_group_ringback' => ['string', null],
		'ring_group_greeting' => ['string', null],
		'ring_group_distinctive_ring' => ['string', null],
		'ring_group_exit_key' => ['string', 'ring_group_exit_key'],
		'ring_group_call_screen_enabled' => ['boolean', 'ring_group_call_screen_enabled'],
		'ring_group_call_forward_enabled' => ['boolean', null],
		'ring_group_follow_me_enabled' => ['boolean', null],
		'ring_group_forward_enabled' => ['boolean', 'ring_group_forward'],
		'ring_group_forward_destination' => ['string', 'ring_group_forward'],
		'ring_group_forward_toll_allow' => ['string', 'ring_group_forward_toll_allow'],
		'ring_group_missed_call_app' => ['string', 'ring_group_missed_call'],
		'ring_group_missed_call_data' => ['string', 'ring_group_missed_call'],
		'ring_group_enabled' => ['boolean', null],
		'ring_group_description' => ['string', null],
	];

	const read_only = [
		'ring_group_uuid', 'domain_uuid', 'dialplan_uuid', 'ring_group_context',
		'ring_group_timeout_app', 'ring_group_timeout_data',
		'insert_date', 'update_date',
	];

	const destination_fields = [
		'destination_number' => ['string', null],
		'destination_delay' => ['integer', null],
		'destination_timeout' => ['integer', null],
		'destination_prompt' => ['boolean', null],
		'destination_enabled' => ['boolean', null],
		'destination_description' => ['string', null],
	];

	/**
	 * GET /v1/ring_groups?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('ring_group_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(ring_group_name) like :search or ring_group_extension like :search or lower(ring_group_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_ring_groups " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_ring_groups " . $where;
		$sql .= "order by ring_group_extension asc, ring_group_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row['destinations'] = $this->destinations($row['ring_group_uuid']);
			$row['user_uuids'] = $this->user_uuids($row['ring_group_uuid']);
		}

		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/ring_groups/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('ring_group_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/ring_groups
	 * "timeout_action" is where the call goes when nobody answers, in the form
	 * the GUI uses, for example "transfer:*99101 XML <domain>" for voicemail.
	 */
	public function create(): void {
		$this->require_permission('ring_group_add');
		[$input, $destinations, $user_uuids] = $this->input();

		$errors = [];
		foreach (['ring_group_name', 'ring_group_extension'] as $name) {
			if (!isset($input[$name]) || $input[$name] === '') {
				$errors[$name] = 'Required.';
			}
		}
		$this->stop_on_errors($errors);

		//enforce the domain's ring group limit
		$limit = $this->settings->get('limit', 'ring_groups', null);
		if ($limit !== null && $limit !== '') {
			$sql = "select count(*) from v_ring_groups where domain_uuid = :domain_uuid ";
			if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid], 'column') >= (int)$limit) {
				throw new api_exception(409, 'limit_reached', 'The domain has reached its limit of ' . (int)$limit . ' ring groups.');
			}
		}
		$this->check_unique($input['ring_group_extension'], null);

		//build the record
		$record = $input + [
			'ring_group_strategy' => 'enterprise',
			'ring_group_call_timeout' => '30',
			'ring_group_ringback' => (string)$this->settings->get('ring_group', 'default_ringback', ''),
			'ring_group_call_screen_enabled' => $this->settings->get('ring_group', 'call_screen_enabled', false) ? 'true' : 'false',
			'ring_group_call_forward_enabled' => $this->settings->get('ring_group', 'call_forward_enabled', false) ? 'true' : 'false',
			'ring_group_follow_me_enabled' => $this->settings->get('ring_group', 'follow_me_enabled', false) ? 'true' : 'false',
			'ring_group_forward_enabled' => 'false',
			'ring_group_enabled' => 'true',
			'ring_group_description' => '',
		];
		$record['ring_group_uuid'] = uuid();
		$record['domain_uuid'] = $this->domain_uuid;
		$record['dialplan_uuid'] = uuid();
		$record['ring_group_context'] = $this->domain_name;

		$this->store($record, $destinations ?? []);
		if ($user_uuids !== null) {
			$this->store_users($record['ring_group_uuid'], $user_uuids, false);
		}
		api_response::data($this->find($record['ring_group_uuid']), 201);
	}

	/**
	 * PUT or PATCH /v1/ring_groups/<uuid>
	 * Only the fields that are sent are changed. If "destinations" is sent it
	 * replaces all of the ring group's destinations.
	 */
	public function update(string $id): void {
		$this->require_permission('ring_group_edit');
		$before = $this->find($id);
		[$input, $destinations, $user_uuids] = $this->input();
		if (empty($input) && $destinations === null && $user_uuids === null) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		foreach (['ring_group_name', 'ring_group_extension'] as $name) {
			if (array_key_exists($name, $input) && $input[$name] === '') {
				$errors[$name] = 'Cannot be empty.';
			}
		}
		$this->stop_on_errors($errors);
		if (isset($input['ring_group_extension']) && $input['ring_group_extension'] !== $before['ring_group_extension']) {
			$this->check_unique($input['ring_group_extension'], $id);
		}

		//the dialplan is rebuilt from the whole record
		$record = $input + [
			'ring_group_name' => $before['ring_group_name'],
			'ring_group_extension' => $before['ring_group_extension'],
			'ring_group_enabled' => $before['ring_group_enabled'] ? 'true' : 'false',
			'ring_group_description' => (string)$before['ring_group_description'],
		];
		$record['ring_group_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		$record['dialplan_uuid'] = is_uuid($before['dialplan_uuid']) ? $before['dialplan_uuid'] : uuid();
		$record['ring_group_context'] = !empty($before['ring_group_context']) ? $before['ring_group_context'] : $this->domain_name;

		//replace the destinations
		if ($destinations !== null) {
			$this->require_permission('ring_group_destination_delete');
			$array = ['ring_group_destinations' => [['ring_group_uuid' => $id, 'domain_uuid' => $this->domain_uuid]]];
			$this->delete_rows($array, [], self::app_name, self::app_uuid);
		}

		$this->store($record, $destinations ?? []);
		if ($user_uuids !== null) {
			$this->store_users($id, $user_uuids, true);
		}
		api_response::data($this->find($id));
	}

	/**
	 * DELETE /v1/ring_groups/<uuid>
	 * Removes the ring group with its destinations, users and dialplan.
	 */
	public function delete(string $id): void {
		$this->require_permission('ring_group_delete');
		$row = $this->find($id);

		$array = [];
		foreach (['ring_groups', 'ring_group_users', 'ring_group_destinations'] as $table) {
			$array[$table][0]['ring_group_uuid'] = $id;
			$array[$table][0]['domain_uuid'] = $this->domain_uuid;
		}
		$temporary = ['ring_group_user_delete', 'ring_group_destination_delete'];
		if (is_uuid($row['dialplan_uuid'])) {
			$array['dialplans'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplan_details'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$temporary[] = 'dialplan_delete';
			$temporary[] = 'dialplan_detail_delete';
		}
		$this->delete_rows($array, $temporary, self::app_name, self::app_uuid);

		$sql = "select count(*) from v_ring_groups where ring_group_uuid = :ring_group_uuid ";
		if ((int)$this->database->select($sql, ['ring_group_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The ring group could not be deleted.');
		}

		$this->clear_cache($row['ring_group_context']);
		api_response::send(204);
	}

	/**
	 * Save the ring group with its destinations and dialplan, then make
	 * FreeSWITCH reload the dialplan.
	 */
	private function store(array $record, array $destinations): void {
		//forwarding needs somewhere to forward to, as in the GUI
		if (array_key_exists('ring_group_forward_destination', $record) && $record['ring_group_forward_destination'] === '') {
			$record['ring_group_forward_enabled'] = 'false';
		}

		//destinations
		if (!empty($destinations)) {
			$this->require_permission('ring_group_destination_add');
			foreach ($destinations as $destination) {
				$destination['ring_group_destination_uuid'] = uuid();
				$destination['ring_group_uuid'] = $record['ring_group_uuid'];
				$destination['domain_uuid'] = $this->domain_uuid;
				$record['ring_group_destinations'][] = $destination;
			}
		}

		//dialplan
		$xml = "<extension name=\"" . $this->xml_attribute($record['ring_group_name']) . "\" continue=\"\" uuid=\"" . $this->xml_attribute($record['dialplan_uuid']) . "\">\n";
		$xml .= "	<condition field=\"destination_number\" expression=\"^" . $this->xml_attribute($record['ring_group_extension']) . "$\">\n";
		if ($this->settings->get('ring_group', 'ring_ready', true)) {
			$xml .= "		<action application=\"ring_ready\" data=\"\"/>\n";
		}
		$xml .= "		<action application=\"set\" data=\"ring_group_uuid=" . $this->xml_attribute($record['ring_group_uuid']) . "\"/>\n";
		$xml .= "		<action application=\"set\" data=\"record_stereo=true\"/>\n";
		$xml .= "		<action application=\"lua\" data=\"app.lua ring_groups\"/>\n";
		$xml .= "	</condition>\n";
		$xml .= "</extension>\n";

		$dialplan = [
			'domain_uuid' => $this->domain_uuid,
			'dialplan_uuid' => $record['dialplan_uuid'],
			'dialplan_name' => $record['ring_group_name'],
			'dialplan_number' => $record['ring_group_extension'],
			'dialplan_context' => $record['ring_group_context'],
			'dialplan_continue' => 'false',
			'dialplan_xml' => $xml,
			'dialplan_order' => '101',
			'dialplan_enabled' => $record['ring_group_enabled'],
			'dialplan_description' => $record['ring_group_description'],
			'app_uuid' => self::app_uuid,
		];

		//save, with temporary permissions for the dialplan as the GUI does
		$permissions = permissions::new();
		$permissions->add('dialplan_add', 'temp');
		$permissions->add('dialplan_edit', 'temp');
		try {
			$this->save(['ring_groups' => [$record], 'dialplans' => [$dialplan]], self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete('dialplan_add', 'temp');
			$permissions->delete('dialplan_edit', 'temp');
		}

		$this->clear_cache($record['ring_group_context']);
	}

	/**
	 * Assign users to the ring group; they can then manage it in the GUI.
	 *
	 * @param bool $replace Remove the users assigned before
	 */
	private function store_users(string $ring_group_uuid, array $user_uuids, bool $replace): void {
		if ($replace) {
			$array = ['ring_group_users' => [['ring_group_uuid' => $ring_group_uuid, 'domain_uuid' => $this->domain_uuid]]];
			$this->delete_rows($array, ['ring_group_user_delete'], self::app_name, self::app_uuid);
		}
		if (empty($user_uuids)) {
			return;
		}
		$rows = [];
		foreach ($user_uuids as $user_uuid) {
			$rows[] = ['ring_group_user_uuid' => uuid(), 'domain_uuid' => $this->domain_uuid, 'ring_group_uuid' => $ring_group_uuid, 'user_uuid' => $user_uuid];
		}
		$permissions = permissions::new();
		$permissions->add('ring_group_user_add', 'temp');
		try {
			$this->save(['ring_group_users' => $rows], self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete('ring_group_user_add', 'temp');
		}
	}

	private function clear_cache(?string $context): void {
		$cache = new cache($this->settings);
		$cache->delete('dialplan:' . (!empty($context) ? $context : $this->domain_name));
	}

	private function columns(): string {
		return implode(', ', array_merge(self::read_only, array_keys(self::fields)));
	}

	private function find(string $id): array {
		$sql = "select " . $this->columns() . " from v_ring_groups ";
		$sql .= "where domain_uuid = :domain_uuid and ring_group_uuid = :ring_group_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'ring_group_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Ring group not found.');
		}
		$row['destinations'] = $this->destinations($id);
		$row['user_uuids'] = $this->user_uuids($id);
		return $row;
	}

	private function user_uuids(string $ring_group_uuid): array {
		$sql = "select user_uuid from v_ring_group_users where domain_uuid = :domain_uuid and ring_group_uuid = :ring_group_uuid order by user_uuid ";
		$users = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'ring_group_uuid' => $ring_group_uuid], 'all');
		return array_column(is_array($users) ? $users : [], 'user_uuid');
	}

	private function destinations(string $ring_group_uuid): array {
		$sql = "select ring_group_destination_uuid, " . implode(', ', array_keys(self::destination_fields)) . " from v_ring_group_destinations ";
		$sql .= "where domain_uuid = :domain_uuid and ring_group_uuid = :ring_group_uuid ";
		$sql .= "order by destination_delay asc, destination_number asc ";
		$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'ring_group_uuid' => $ring_group_uuid], 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row['destination_prompt'] = !empty($row['destination_prompt']);
		}
		return $rows;
	}

	/**
	 * The number must not be used by an extension or another ring group in the domain.
	 */
	private function check_unique(string $number, ?string $exclude_uuid): void {
		$sql = "select count(*) from v_extensions where domain_uuid = :domain_uuid and (extension = :number or number_alias = :number) ";
		$in_use = (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'number' => $number], 'column') !== 0;
		if (!$in_use) {
			$sql = "select count(*) from v_ring_groups where domain_uuid = :domain_uuid and ring_group_extension = :number ";
			$parameters = ['domain_uuid' => $this->domain_uuid, 'number' => $number];
			if ($exclude_uuid !== null) {
				$sql .= "and ring_group_uuid <> :ring_group_uuid ";
				$parameters['ring_group_uuid'] = $exclude_uuid;
			}
			$in_use = (int)$this->database->select($sql, $parameters, 'column') !== 0;
		}
		if ($in_use) {
			throw new api_exception(409, 'conflict', "The number '$number' is already in use.");
		}
	}

	/**
	 * Validate the request body.
	 *
	 * @return array [fields to save, destinations or null when not sent, user uuids or null when not sent]
	 */
	private function input(): array {
		$body = $this->request->body;
		$destinations_body = $body['destinations'] ?? null;
		$has_destinations = array_key_exists('destinations', $body);
		$timeout_action = $body['timeout_action'] ?? null;
		$has_timeout_action = array_key_exists('timeout_action', $body);
		$users_body = $body['user_uuids'] ?? null;
		$has_users = array_key_exists('user_uuids', $body);
		unset($body['destinations'], $body['timeout_action'], $body['user_uuids']);

		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);

		if (isset($input['ring_group_extension']) && $input['ring_group_extension'] !== '' && !preg_match('/^[0-9*#]+$/', $input['ring_group_extension'])) {
			$errors['ring_group_extension'] = 'May only contain digits, * and #.';
		}
		if (isset($input['ring_group_strategy']) && !in_array($input['ring_group_strategy'], self::strategies, true)) {
			$errors['ring_group_strategy'] = 'Must be one of: ' . implode(', ', self::strategies) . '.';
		}
		if (isset($input['ring_group_caller_id_name'])) {
			$input['ring_group_caller_id_name'] = str_replace(':', '', $input['ring_group_caller_id_name']);
		}
		//a recording file name, phrase or sound, as chosen in the GUI's greeting list
		if (isset($input['ring_group_greeting']) && $input['ring_group_greeting'] !== '' && (!preg_match('#^[A-Za-z0-9_.:/ -]+$#', $input['ring_group_greeting']) || strpos($input['ring_group_greeting'], '..') !== false)) {
			$errors['ring_group_greeting'] = 'May only contain letters, digits, spaces and _ . : / -';
		}
		if (isset($input['ring_group_exit_key']) && $input['ring_group_exit_key'] !== '' && !preg_match('/^[0-9*#]$/', $input['ring_group_exit_key'])) {
			$errors['ring_group_exit_key'] = 'Must be one digit, * or #.';
		}
		foreach (['ring_group_forward_destination'] as $name) {
			if (isset($input[$name]) && $input[$name] !== '' && !preg_match('/^[0-9+*#]+$/', $input[$name])) {
				$errors[$name] = 'May only contain digits, +, * and #.';
			}
		}
		if (isset($input['ring_group_forward_toll_allow']) && $input['ring_group_forward_toll_allow'] !== '' && !preg_match('/^[A-Za-z0-9_,:-]+$/', $input['ring_group_forward_toll_allow'])) {
			$errors['ring_group_forward_toll_allow'] = 'May only contain letters, digits and _ , : -';
		}

		//missed call notification: an app and who to tell, sent together
		if (array_key_exists('ring_group_missed_call_app', $input) || array_key_exists('ring_group_missed_call_data', $input)) {
			$app = $input['ring_group_missed_call_app'] ?? '';
			$data = $input['ring_group_missed_call_data'] ?? '';
			if ($app === '' && $data === '') {
				$input['ring_group_missed_call_app'] = '';
				$input['ring_group_missed_call_data'] = '';
			}
			elseif ($app === 'email') {
				$addresses = array_filter(explode(',', str_replace([';', ' '], [',', ''], $data)), 'strlen');
				if (empty($addresses) || count(array_filter($addresses, 'valid_email')) !== count($addresses)) {
					$errors['ring_group_missed_call_data'] = 'Must be one or more email addresses separated by commas.';
				}
				$input['ring_group_missed_call_data'] = implode(',', $addresses);
			}
			elseif ($app === 'text') {
				$number = str_replace(['-', '.', '(', ')', ' '], '', $data);
				if (!ctype_digit($number)) {
					$errors['ring_group_missed_call_data'] = 'Must be a phone number.';
				}
				$input['ring_group_missed_call_data'] = $number;
			}
			else {
				$errors['ring_group_missed_call_app'] = "Must be 'email' or 'text', sent together with ring_group_missed_call_data.";
			}
		}

		//users must belong to the domain
		$user_uuids = null;
		if ($has_users) {
			if (!is_array($users_body) || !array_is_list($users_body)) {
				$errors['user_uuids'] = 'Must be a list of user UUIDs.';
			}
			else {
				$user_uuids = [];
				foreach (array_unique($users_body, SORT_REGULAR) as $i => $user_uuid) {
					$sql = "select count(*) from v_users where domain_uuid = :domain_uuid and user_uuid = :user_uuid ";
					if (!is_uuid($user_uuid) || (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'user_uuid' => $user_uuid], 'column') === 0) {
						$errors["user_uuids[$i]"] = 'No user with this uuid in this domain.';
						continue;
					}
					$user_uuids[] = $user_uuid;
				}
			}
		}

		//where the call goes when nobody answers
		if ($has_timeout_action) {
			if ($timeout_action === null || $timeout_action === '') {
				$input['ring_group_timeout_app'] = '';
				$input['ring_group_timeout_data'] = '';
			}
			elseif (!is_string($timeout_action) || strpos($timeout_action, ':') === false) {
				$errors['timeout_action'] = "Must be in the form 'app:data', for example 'transfer:101 XML " . $this->domain_name . "'.";
			}
			else {
				$validator = new destinations(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
				if (!$validator->valid($timeout_action)) {
					$errors['timeout_action'] = 'Not a destination this user may route calls to in this domain.';
				}
				else {
					[$app, $data] = explode(':', $timeout_action, 2);
					$input['ring_group_timeout_app'] = $app;
					$input['ring_group_timeout_data'] = $data;
				}
			}
		}

		//destinations
		$destinations = null;
		if ($has_destinations) {
			if (!is_array($destinations_body) || !array_is_list($destinations_body)) {
				$errors['destinations'] = 'Must be a list.';
			}
			else {
				$destinations = [];
				foreach ($destinations_body as $i => $destination_body) {
					if (!is_array($destination_body) || array_is_list($destination_body)) {
						$errors["destinations[$i]"] = 'Must be an object.';
						continue;
					}
					$destination_errors = [];
					$destination = $this->convert($destination_body, self::destination_fields, ['ring_group_destination_uuid'], $destination_errors);
					foreach ($destination_errors as $name => $message) {
						$errors["destinations[$i].$name"] = $message;
					}
					if (!isset($destination['destination_number']) || !preg_match('/^[0-9+*#]+$/', $destination['destination_number'])) {
						$errors["destinations[$i].destination_number"] = 'Required. May only contain digits, +, * and #.';
						continue;
					}
					if (isset($destination['destination_prompt'])) {
						$destination['destination_prompt'] = $destination['destination_prompt'] === 'true' ? '1' : '';
					}
					$destinations[] = $destination + ['destination_delay' => '0', 'destination_timeout' => '30', 'destination_enabled' => 'true'];
				}
			}
		}

		$this->stop_on_errors($errors);
		return [$input, $destinations, $user_uuids];
	}

}

?>
