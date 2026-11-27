<?php

/**
 * /v1/call_center_agents
 *
 * A call center agent is a person who takes calls from call center queues.
 * Agents are put in a queue with the "tiers" of /v1/call_center_queues.
 *
 *   POST /v1/call_center_agents
 *   {"agent_name": "Alice", "agent_contact": "user/101@<domain>", "agent_id": "101"}
 *
 * Follows app/call_centers/call_center_agent_edit.php and, for delete,
 * call_center::delete_agents(), including the commands they send to
 * mod_callcenter. The event socket commands are listed above
 * switch_commands().
 *
 * Not handled: agent_logout (the page does not save it), contact strings with
 * channel variables in braces, the call_center_all (all domains) view, the
 * agent status page, and save_call_center_xml() which writes
 * callcenter.conf.xml for every domain when the "switch > call_center"
 * setting is used. That function is not called; mod_callcenter gets its
 * configuration from the XML handler.
 */
class api_call_center_agents extends api_resource {

	const app_name = 'call_center';
	const app_uuid = '95788e50-9500-079e-2807-fd530b0ea370';

	const types = ['callback', 'uuid-standby'];

	const statuses = ['Logged Out', 'Available', 'Available (On Demand)', 'On Break'];

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'agent_name' => ['string', null],
		'agent_type' => ['string', null],
		'agent_call_timeout' => ['integer', null],
		'user_uuid' => ['string', null],
		'agent_id' => ['string', null],
		'agent_password' => ['string', null],
		'agent_contact' => ['string', null],
		'agent_status' => ['string', null],
		'agent_no_answer_delay_time' => ['integer', null],
		'agent_max_no_answer' => ['integer', null],
		'agent_wrap_up_time' => ['integer', null],
		'agent_reject_delay_time' => ['integer', null],
		'agent_busy_delay_time' => ['integer', null],
		'agent_record' => ['boolean', null],
	];

	const read_only = [
		'call_center_agent_uuid', 'domain_uuid', 'insert_date', 'update_date',
	];

	/**
	 * GET /v1/call_center_agents?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('call_center_agent_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(agent_name) like :search or agent_id like :search or lower(agent_contact) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_call_center_agents " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_call_center_agents " . $where;
		$sql .= "order by agent_name asc, call_center_agent_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');

		api_response::collection(is_array($rows) ? $rows : [], $total, $limit, $offset);
	}

	/**
	 * GET /v1/call_center_agents/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('call_center_agent_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/call_center_agents
	 */
	public function create(): void {
		$this->require_permission('call_center_agent_add');
		$input = $this->input(null);

		$errors = [];
		foreach (['agent_name', 'agent_contact'] as $name) {
			if (!isset($input[$name]) || $input[$name] === '') {
				$errors[$name] = 'Required.';
			}
		}
		$this->stop_on_errors($errors);

		//build the record with the defaults of the page
		$record = $input + [
			'agent_type' => 'callback',
			'agent_call_timeout' => '20',
			'user_uuid' => '',
			'agent_id' => '',
			'agent_password' => '',
			'agent_status' => '',
			'agent_no_answer_delay_time' => '30',
			'agent_max_no_answer' => '0',
			'agent_wrap_up_time' => '10',
			'agent_reject_delay_time' => '90',
			'agent_busy_delay_time' => '90',
			'agent_record' => 'false',
		];
		$record['call_center_agent_uuid'] = uuid();

		$this->store($record, true);
		api_response::data($this->find($record['call_center_agent_uuid']), 201);
	}

	/**
	 * PUT or PATCH /v1/call_center_agents/<uuid>
	 * Only the fields that are sent are changed.
	 */
	public function update(string $id): void {
		$this->require_permission('call_center_agent_edit');
		$before = $this->find($id, true);
		$input = $this->input($before);
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		//the page saves the whole agent and sends all of it to mod_callcenter
		$record = $input;
		foreach (array_keys(self::fields) as $name) {
			if (!array_key_exists($name, $record)) {
				$value = $before[$name] ?? '';
				$record[$name] = is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
			}
		}
		$record['call_center_agent_uuid'] = $id;

		$this->store($record, isset($input['agent_status']) || isset($input['user_uuid']));
		api_response::data($this->find($id));
	}

	/**
	 * DELETE /v1/call_center_agents/<uuid>
	 * Removes the agent and, as the GUI does, the tiers that put the agent in
	 * queues. Follows call_center::delete_agents().
	 */
	public function delete(string $id): void {
		$this->require_permission('call_center_agent_delete');
		$this->find($id);

		//build the delete array
		$array['call_center_agents'][0]['call_center_agent_uuid'] = $id;
		$array['call_center_agents'][0]['domain_uuid'] = $this->domain_uuid;
		$array['call_center_tiers'][0]['call_center_agent_uuid'] = $id;
		$array['call_center_tiers'][0]['domain_uuid'] = $this->domain_uuid;

		//delete the agent in the switch
		$this->switch_commands(['callcenter_config agent del ' . $id], true);

		$this->delete_rows($array, ['call_center_tier_delete'], self::app_name, self::app_uuid);

		$sql = "select count(*) from v_call_center_agents where call_center_agent_uuid = :call_center_agent_uuid ";
		if ((int)$this->database->select($sql, ['call_center_agent_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The call center agent could not be deleted.');
		}

		$this->clear_cache();
		api_response::send(204);
	}

	/**
	 * Save the agent, then tell mod_callcenter.
	 *
	 * @param array $record      The whole agent
	 * @param bool  $user_status Also set the status of the agent's user
	 */
	private function store(array $record, bool $user_status): void {
		$record['domain_uuid'] = $this->domain_uuid;
		$agent_uuid = $record['call_center_agent_uuid'];

		//change the contact string to loopback when the setting asks for it
		$agent_contact = $record['agent_contact'];
		if ($this->settings->get('call_center', 'agent_contact_method') == 'loopback') {
			$agent_contact = str_replace("user/", "loopback/", $agent_contact);
			$agent_contact = str_replace("@", "/", $agent_contact);
		}

		//freeswitch expands the contact string, so it is sanitized
		$agent_contact = str_replace('$', '', $agent_contact);
		$record['agent_contact'] = $agent_contact;

		//the page also sets the status of the user; database::save() needs user_edit for that
		$array = ['call_center_agents' => [$record]];
		if ($user_status && is_uuid($record['user_uuid']) && permission_exists('user_edit')) {
			$array['users'][0]['domain_uuid'] = $this->domain_uuid;
			$array['users'][0]['user_uuid'] = $record['user_uuid'];
			$array['users'][0]['user_status'] = $record['agent_status'];
		}
		$this->save($array, self::app_name, self::app_uuid);

		$this->clear_cache();

		//the complete contact has the call timeout and, for a gateway, a confirm prompt
		$call_timeout = (int)$record['agent_call_timeout'];
		$confirm = "group_confirm_file=custom/press_1_to_accept_this_call.wav,group_confirm_key=1,group_confirm_read_timeout=2000,leg_timeout=" . $call_timeout;
		if (strstr($agent_contact, '}') === false) {
			if (stristr($agent_contact, 'sofia/gateway') === false) {
				$agent_contact = "{call_timeout=" . $call_timeout . ",sip_invite_domain=" . $this->domain_name . "}" . $agent_contact;
			}
			else {
				$agent_contact = "{" . $confirm . ",call_timeout=" . $call_timeout . ",sip_invite_domain=" . $this->domain_name . "}" . $agent_contact;
			}
		}
		else {
			//a contact saved in the GUI that already has channel variables
			$position = strrpos($agent_contact, "}");
			$first = substr($agent_contact, 0, $position);
			$last = substr($agent_contact, $position);
			$timeout_variable = (stristr($agent_contact, 'call_timeout') === false) ? ',call_timeout=' . $call_timeout : '';
			$sip_invite_domain = (stristr($agent_contact, 'sip_invite_domain') === false) ? ',sip_invite_domain=' . $this->domain_name : '';
			if (stristr($agent_contact, 'sofia/gateway') === false) {
				$agent_contact = $first . $sip_invite_domain . $timeout_variable . $last;
			}
			else {
				$agent_contact = $first . ',' . $confirm . $sip_invite_domain . $timeout_variable . $last;
			}
		}

		//tell mod_callcenter
		$commands = [];
		if (in_array($record['agent_type'], self::types, true)) {
			$commands[] = "callcenter_config agent add " . $agent_uuid . " '" . $record['agent_type'] . "'";
		}
		if (preg_match('/^[A-Za-z0-9_.\-@\/+*#:={},]+$/', $agent_contact)) {
			$commands[] = "callcenter_config agent set contact " . $agent_uuid . " '" . $agent_contact . "'";
		}
		else {
			error_log('api: call center agent ' . $agent_uuid . ' has a contact that is not safe to send to the event socket');
		}
		if (in_array($record['agent_status'], self::statuses, true)) {
			$commands[] = "callcenter_config agent set status " . $agent_uuid . " '" . $record['agent_status'] . "'";
		}
		foreach (['reject_delay_time', 'busy_delay_time', 'no_answer_delay_time', 'max_no_answer', 'wrap_up_time'] as $name) {
			if (preg_match('/^[0-9]{1,9}$/', (string)$record['agent_' . $name])) {
				$commands[] = 'callcenter_config agent set ' . $name . ' ' . $agent_uuid . ' ' . $record['agent_' . $name];
			}
		}
		$this->switch_commands($commands, false);
	}

	/**
	 * Send commands to FreeSWITCH over the event socket. These are the
	 * commands this class can send, and where the GUI sends the same one:
	 *
	 *   callcenter_config agent add <agent uuid> '<type>'
	 *   callcenter_config agent set contact <agent uuid> '<contact>'
	 *   callcenter_config agent set status <agent uuid> '<status>'
	 *   callcenter_config agent set reject_delay_time <agent uuid> <seconds>
	 *   callcenter_config agent set busy_delay_time <agent uuid> <seconds>
	 *   callcenter_config agent set no_answer_delay_time <agent uuid> <seconds>
	 *   callcenter_config agent set max_no_answer <agent uuid> <count>
	 *   callcenter_config agent set wrap_up_time <agent uuid> <seconds>
	 *       call_center_agent_edit.php, in this order, on add and on update.
	 *       The page sends the status even when it is empty; here it is
	 *       only sent when it is one of the four statuses.
	 *   callcenter_config agent del <agent uuid>
	 *       call_center::delete_agents(), as a background (bgapi) command
	 *
	 * The agent uuid is the uuid from the URL or a new one, the type and
	 * status are from fixed lists, the numbers are digits only and the
	 * contact is checked against a strict character list in store().
	 */
	private function switch_commands(array $commands, bool $async): void {
		if (empty($commands)) {
			return;
		}
		$event_socket = event_socket::create();
		if (!$event_socket->is_connected()) {
			error_log('api: event socket not connected; call center agent changes load when mod_callcenter next loads its configuration');
			return;
		}
		foreach ($commands as $command) {
			if (preg_match('/[\x00-\x1f\x7f]/', $command)) {
				continue;
			}
			if ($async) {
				event_socket::async($command);
			}
			else {
				event_socket::api($command);
				usleep(200);
			}
		}
	}

	private function clear_cache(): void {
		$cache = new cache($this->settings);
		$cache->delete(gethostname() . ':configuration:callcenter.conf');
		$cache->delete('configuration:callcenter.conf');
	}

	/**
	 * The columns to return. The password is for users who may edit agents.
	 */
	private function columns(bool $all = false): string {
		$columns = array_merge(self::read_only, array_keys(self::fields));
		if (!$all && !permission_exists('call_center_agent_edit')) {
			$columns = array_diff($columns, ['agent_password']);
		}
		return implode(', ', $columns);
	}

	private function find(string $id, bool $all = false): array {
		$sql = "select " . $this->columns($all) . " from v_call_center_agents ";
		$sql .= "where domain_uuid = :domain_uuid and call_center_agent_uuid = :call_center_agent_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'call_center_agent_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Call center agent not found.');
		}
		return $row;
	}

	/**
	 * True when the contact is one the GUI offers: an extension of the domain
	 * ("user/101@<domain>"), or a gateway followed by the number to call
	 * ("sofia/gateway/<gateway uuid>/15551234567").
	 */
	private function contact_valid(string $contact): bool {
		if (!preg_match('/^[A-Za-z0-9_.\-@\/+*#]+$/', $contact)) {
			return false;
		}
		$validator = new destinations(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
		if ($validator->valid($contact, 'user_contact')) {
			return true;
		}
		foreach ($validator->all('user_contact') as $values) {
			foreach (is_array($values) ? $values : [] as $value) {
				$value = (string)$value;
				if (strlen($value) > 1 && substr($value, -1) === '/' && strpos($contact, $value) === 0 && preg_match('/^\+?[0-9*#]+$/', substr($contact, strlen($value)))) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Validate the request body.
	 *
	 * @param array|null $before The agent before the change, null when it is new
	 *
	 * @return array Fields to save
	 */
	private function input(?array $before): array {
		$errors = [];
		$input = $this->convert($this->request->body, self::fields, self::read_only, $errors);

		foreach (['agent_name', 'agent_contact'] as $name) {
			if ($before !== null && isset($input[$name]) && $input[$name] === '') {
				$errors[$name] = 'Cannot be empty.';
			}
		}
		if (isset($input['agent_type']) && !in_array($input['agent_type'], self::types, true)) {
			$errors['agent_type'] = 'Must be one of: ' . implode(', ', self::types) . '.';
		}
		if (isset($input['agent_status']) && $input['agent_status'] !== '' && !in_array($input['agent_status'], self::statuses, true)) {
			$errors['agent_status'] = 'Must be empty or one of: ' . implode(', ', self::statuses) . '.';
		}
		if (isset($input['agent_record']) && $input['agent_record'] === '') {
			$errors['agent_record'] = 'Must be true or false.';
		}
		foreach (['agent_call_timeout', 'agent_busy_delay_time'] as $name) {
			if (isset($input[$name]) && !isset($errors[$name]) && (int)$input[$name] < 1) {
				$errors[$name] = 'Must be 1 or more.';
			}
		}
		foreach (['agent_no_answer_delay_time', 'agent_max_no_answer', 'agent_wrap_up_time', 'agent_reject_delay_time'] as $name) {
			if (isset($input[$name]) && $input[$name] === '') {
				$errors[$name] = 'Must be a whole number.';
			}
		}

		//the agent id is what the agent enters on the phone to log in
		if (isset($input['agent_id']) && $input['agent_id'] !== '') {
			if (!preg_match('/^[0-9]{1,32}$/', $input['agent_id'])) {
				$errors['agent_id'] = 'May only contain digits.';
			}
			elseif ($before === null || $input['agent_id'] !== (string)($before['agent_id'] ?? '')) {
				$sql = "select count(*) from v_call_center_agents where domain_uuid = :domain_uuid and agent_id = :agent_id ";
				$parameters = ['domain_uuid' => $this->domain_uuid, 'agent_id' => $input['agent_id']];
				if ($before !== null) {
					$sql .= "and call_center_agent_uuid <> :call_center_agent_uuid ";
					$parameters['call_center_agent_uuid'] = $before['call_center_agent_uuid'];
				}
				if ((int)$this->database->select($sql, $parameters, 'column') !== 0) {
					$this->stop_on_errors($errors);
					throw new api_exception(409, 'conflict', "The agent id '" . $input['agent_id'] . "' is already in use.");
				}
			}
		}

		//the user must be in the domain
		if (isset($input['user_uuid']) && $input['user_uuid'] !== '') {
			$sql = "select count(*) from v_users where domain_uuid = :domain_uuid and user_uuid = :user_uuid ";
			if (!is_uuid($input['user_uuid']) || (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'user_uuid' => $input['user_uuid']], 'column') === 0) {
				$errors['user_uuid'] = 'Not a user in this domain.';
			}
		}

		//the contact; one that is sent back unchanged is not checked again
		if (isset($input['agent_contact']) && $input['agent_contact'] !== '' && ($before === null || $input['agent_contact'] !== (string)($before['agent_contact'] ?? ''))) {
			if (!$this->contact_valid($input['agent_contact'])) {
				$errors['agent_contact'] = "Must be an extension of the domain as 'user/<extension>@" . $this->domain_name . "' or a gateway as 'sofia/gateway/<gateway uuid>/<number>'.";
			}
		}

		$this->stop_on_errors($errors);
		return $input;
	}

}

?>
