<?php

/**
 * /v1/destinations
 *
 * An inbound destination is a phone number (DID) and where calls to it go.
 *
 *   POST /v1/destinations
 *   {"destination_number": "+15105550100",
 *    "destination_actions": [{"destination_app": "transfer", "destination_data": "6000 XML <domain>"}]}
 *
 * destination_type chooses between three kinds, as in the GUI:
 *   "inbound"  (default) a number from a carrier, matched in the public context
 *   "local"    a number matched in the domain's own context
 *   "outbound" a number the domain may use as outbound caller ID; it has no
 *              dialplan, only number, prefix, enabled and description
 *
 * Follows app/destinations/destination_edit.php, including the dialplan it
 * creates. Number ranges and patterns, the provider/user/group/carrier
 * fields and the voice/fax/text/emergency usage flags are not handled.
 */
class api_destinations extends api_resource {

	const app_name = 'destinations';
	const app_uuid = '5ec89622-b19c-3559-64f0-afde802ab139';

	//the apps the GUI files destination dialplans under
	const dialplan_app_uuids = [
		'inbound' => 'c03b422e-13a8-bd1b-e42b-b6b9b4d27ce4',
		'local' => 'b5242951-686f-448f-8b4e-5031ba0601a4',
	];

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'destination_type' => ['string', null],
		'destination_number' => ['string', 'destination_number'],
		'destination_prefix' => ['string', 'destination_prefix'],
		'destination_caller_id_name' => ['string', 'destination_caller_id_name'],
		'destination_caller_id_number' => ['string', 'destination_caller_id_number'],
		'destination_cid_name_prefix' => ['string', 'destination_cid_name_prefix'],
		'destination_hold_music' => ['string', 'destination_hold_music'],
		'destination_distinctive_ring' => ['string', 'destination_distinctive_ring'],
		'destination_ringback' => ['string', 'destination_ringback'],
		'fax_uuid' => ['string', 'destination_fax'],
		'destination_record' => ['boolean', 'destination_record'],
		'destination_accountcode' => ['string', 'destination_accountcode'],
		'destination_order' => ['integer', null],
		'destination_enabled' => ['boolean', null],
		'destination_description' => ['string', null],
	];

	const defaults = [
		'destination_type' => 'inbound',
		'destination_prefix' => '',
		'destination_caller_id_name' => '',
		'destination_caller_id_number' => '',
		'destination_cid_name_prefix' => '',
		'destination_hold_music' => '',
		'destination_distinctive_ring' => '',
		'destination_ringback' => '',
		'fax_uuid' => '',
		'destination_record' => 'false',
		'destination_accountcode' => '',
		'destination_order' => '100',
		'destination_enabled' => 'true',
		'destination_description' => '',
	];

	const read_only = [
		'destination_uuid', 'domain_uuid', 'dialplan_uuid', 'destination_context',
		'destination_number_regex', 'insert_date', 'update_date',
	];

	/**
	 * GET /v1/destinations?limit=50&offset=0&search=&destination_type=
	 */
	public function index(): void {
		$this->require_permission('destination_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$type = $this->request->query['destination_type'] ?? null;
		if ($type !== null) {
			if (!in_array($type, ['inbound', 'local', 'outbound'], true)) {
				throw new api_exception(400, 'invalid_parameter', "The 'destination_type' parameter must be inbound, local or outbound.");
			}
			$where .= "and destination_type = :destination_type ";
			$parameters['destination_type'] = $type;
		}
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (destination_number like :search or lower(destination_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_destinations " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_destinations " . $where;
		$sql .= "order by destination_number asc, destination_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row = $this->present($row);
		}

		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/destinations/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('destination_view');
		api_response::data($this->present($this->find($id)));
	}

	/**
	 * POST /v1/destinations
	 */
	public function create(): void {
		$this->require_permission('destination_add');
		[$input, $actions, $conditions] = $this->input();

		if (!isset($input['destination_number']) || $input['destination_number'] === '') {
			throw new api_exception(422, 'validation_failed', "The 'destination_number' field is required.");
		}

		//enforce the domain's destination limit
		$limit = $this->settings->get('limit', 'destinations', null);
		if ($limit !== null && $limit !== '') {
			$sql = "select count(*) from v_destinations where domain_uuid = :domain_uuid ";
			if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid], 'column') >= (int)$limit) {
				throw new api_exception(409, 'limit_reached', 'The domain has reached its limit of ' . (int)$limit . ' destinations.');
			}
		}

		$record = $input + self::defaults;
		$record['destination_uuid'] = uuid();
		$record['dialplan_uuid'] = uuid();
		$this->check_outbound($record, $actions, $conditions);
		$this->check_unique($record, null);

		$this->store($record, $actions ?? [], $conditions ?? []);
		api_response::data($this->present($this->find($record['destination_uuid'])), 201);
	}

	/**
	 * PUT or PATCH /v1/destinations/<uuid>
	 * Only the fields that are sent are changed. If "destination_actions" is
	 * sent it replaces all of the destination's actions.
	 */
	public function update(string $id): void {
		$this->require_permission('destination_edit');
		$before = $this->find($id);
		[$input, $actions, $conditions] = $this->input();
		if (empty($input) && $actions === null && $conditions === null) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}
		if (array_key_exists('destination_number', $input) && $input['destination_number'] === '') {
			throw new api_exception(422, 'validation_failed', "The 'destination_number' field cannot be empty.");
		}
		if (isset($input['destination_type']) && $input['destination_type'] !== $before['destination_type']) {
			throw new api_exception(422, 'validation_failed', "The 'destination_type' field cannot be changed. Delete the destination and add a new one.");
		}

		//the dialplan is rebuilt from the whole record
		$record = $input;
		foreach (self::fields as $name => [$type]) {
			if (!array_key_exists($name, $record)) {
				$record[$name] = $type === 'boolean' ? (!empty($before[$name]) ? 'true' : 'false') : (string)$before[$name];
			}
		}
		$record['destination_uuid'] = $id;
		$record['dialplan_uuid'] = is_uuid($before['dialplan_uuid']) ? $before['dialplan_uuid'] : uuid();
		$this->check_outbound($record, $actions, $conditions);
		if ($record['destination_prefix'] . $record['destination_number'] !== $before['destination_prefix'] . $before['destination_number']) {
			$this->check_unique($record, $id);
		}
		if ($actions === null) {
			$actions = $this->actions($before['destination_actions']);
		}
		if ($conditions === null) {
			$conditions = $this->conditions($before['destination_conditions']);
		}

		//remove the dialplan's previous details; they are rebuilt below
		if (is_uuid($before['dialplan_uuid'])) {
			$sql = "delete from v_dialplan_details where dialplan_uuid = :dialplan_uuid and domain_uuid = :domain_uuid ";
			$this->database->execute($sql, ['dialplan_uuid' => $before['dialplan_uuid'], 'domain_uuid' => $this->domain_uuid]);
		}

		$this->store($record, $actions, $conditions);
		$this->clear_cache($before);
		api_response::data($this->present($this->find($id)));
	}

	/**
	 * DELETE /v1/destinations/<uuid>
	 * Removes the destination with its dialplan.
	 */
	public function delete(string $id): void {
		$this->require_permission('destination_delete');
		$row = $this->find($id);

		$array['destinations'][0]['destination_uuid'] = $id;
		$array['destinations'][0]['domain_uuid'] = $this->domain_uuid;
		$temporary = [];
		if (is_uuid($row['dialplan_uuid'])) {
			$array['dialplan_details'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplans'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$temporary = ['dialplan_delete', 'dialplan_detail_delete'];
		}
		$this->delete_rows($array, $temporary, self::app_name, self::app_uuid);

		$sql = "select count(*) from v_destinations where destination_uuid = :destination_uuid ";
		if ((int)$this->database->select($sql, ['destination_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The destination could not be deleted.');
		}

		$this->clear_cache($row);
		api_response::send(204);
	}

	/**
	 * Save the destination with its dialplan, then make FreeSWITCH reload it.
	 *
	 * @param array $record     Every writable field, plus destination_uuid and dialplan_uuid
	 * @param array $actions    List of [destination_app, destination_data], already validated
	 * @param array $conditions List of caller ID conditions, already validated
	 */
	private function store(array $record, array $actions, array $conditions): void {
		$type = $record['destination_type'];
		$number = $record['destination_number'];
		$prefix = $record['destination_prefix'];
		$context = $type === 'inbound' ? 'public' : $this->domain_name;

		//an outbound destination is only a number the domain may show as caller ID
		if ($type === 'outbound') {
			$row = [
				'destination_uuid' => $record['destination_uuid'],
				'domain_uuid' => $this->domain_uuid,
				'destination_type' => 'outbound',
				'destination_number' => $number,
				'destination_prefix' => $prefix,
				'destination_context' => $context,
				'destination_enabled' => $record['destination_enabled'],
				'destination_description' => $record['destination_description'],
			];
			$this->save(['destinations' => [$row]], self::app_name, self::app_uuid);
			return;
		}

		//the expression the dialed number is matched against
		$regex_parts = ['destination_number' => $number];
		if ($prefix !== '') {
			$regex_parts = ['destination_prefix' => $prefix] + $regex_parts;
		}
		$regex = $this->validator()->to_regex($regex_parts);

		//the field to match; a setting can change it from destination_number
		$field = $this->settings->get('dialplan', 'destination', '');
		if (empty($field)) {
			$field = 'destination_number';
		}
		elseif (!in_array($field, ['destination_number', '${sip_to_user}', '${sip_req_user}'], true)) {
			$field = $this->xml_attribute($field);
		}

		//the steps of the dialplan, as [application, data, inline]
		$steps = [];
		if (in_array('bridge', array_column($actions, 'destination_app'), true)) {
			$steps[] = ['set', 'presence_id=$1@' . $this->domain_name, true];
			$steps[] = ['set', 'hangup_after_bridge=true', true];
			$steps[] = ['set', 'continue_on_fail=true', true];
		}
		if ($record['destination_cid_name_prefix'] !== '') {
			$steps[] = ['set', 'effective_caller_id_name=' . $record['destination_cid_name_prefix'] . '#${caller_id_name}', true];
		}
		if ($record['destination_record'] === 'true') {
			$steps[] = ['set', 'record_path=${recordings_dir}/${domain_name}/archive/${strftime(%Y)}/${strftime(%b)}/${strftime(%d)}', true];
			$steps[] = ['set', 'record_name=${uuid}.' . $this->settings->get('call_recordings', 'record_extension', 'mp3'), true];
			$steps[] = ['set', 'record_append=true', true];
			$steps[] = ['set', 'record_in_progress=true', true];
			$steps[] = ['set', 'recording_follow_transfer=true', true];
			$steps[] = ['set', 'record_stereo=true', true];
			$steps[] = ['record_session', '${record_path}/${record_name}', false];
		}
		if ($record['destination_hold_music'] !== '') {
			$steps[] = ['export', 'hold_music=' . $record['destination_hold_music'], true];
		}
		if ($record['destination_distinctive_ring'] !== '') {
			$steps[] = ['export', 'sip_h_Alert-Info=' . $record['destination_distinctive_ring'], true];
		}
		if ($record['destination_ringback'] !== '') {
			$steps[] = ['export', 'ringback=' . $record['destination_ringback'], true];
			$steps[] = ['export', 'transfer_ringback=' . $record['destination_ringback'], true];
		}
		if ($record['destination_accountcode'] !== '') {
			$steps[] = ['export', 'accountcode=' . $record['destination_accountcode'], true];
		}
		if ($record['fax_uuid'] !== '') {
			//send the call to the fax server when a fax tone is heard
			$sql = "select fax_extension from v_fax where domain_uuid = :domain_uuid and fax_uuid = :fax_uuid ";
			$fax_extension = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'fax_uuid' => $record['fax_uuid']], 'column');
			$steps[] = ['set', 'presence_id=$1@' . $this->domain_name, true];
			$steps[] = ['set', 'tone_detect_hits=1', true];
			$steps[] = ['set', 'execute_on_tone_detect=transfer ' . $fax_extension . ' XML ${domain_name}', true];
			$steps[] = ['tone_detect', 'fax 1100 r +3000', null];
		}
		foreach ($actions as $action) {
			$steps[] = [$action['destination_app'], $action['destination_data'], null];
		}

		//what every call to the number gets first; the domain is the destination's own domain
		$first = "		<action application=\"export\" data=\"call_direction=inbound\" inline=\"true\"/>\n";
		$first .= "		<action application=\"set\" data=\"domain_uuid=" . $this->domain_uuid . "\" inline=\"true\"/>\n";
		$first .= "		<action application=\"set\" data=\"domain_name=" . $this->xml_attribute($this->domain_name) . "\" inline=\"true\"/>\n";

		//dialplan xml and details; details are used by the GUI's dialplan editor
		$name = format_phone($number);
		$xml = "<extension name=\"" . $this->xml_attribute($name) . "\" continue=\"false\" uuid=\"" . $this->xml_attribute($record['dialplan_uuid']) . "\">\n";
		$details = [];
		$group = 0;

		//calls from particular caller IDs go somewhere else
		foreach ($conditions as $condition) {
			$expression = $condition['condition_expression'];
			if (ctype_digit($expression) && strlen($number) === strlen($expression) && $prefix !== '') {
				$expression = '\+?' . $prefix . '?' . $expression;
			}
			else {
				$expression = str_replace('+', '\+', $expression);
			}
			$expression = '^' . $expression . ($condition['condition_field'] === 'caller_id_number_prefix' ? '' : '$');

			$xml .= "	<condition regex=\"all\" break=\"never\">\n";
			$xml .= "		<regex field=\"" . $field . "\" expression=\"" . $this->xml_attribute($regex) . "\"/>\n";
			$xml .= "		<regex field=\"caller_id_number\" expression=\"" . $this->xml_attribute($expression) . "\"/>\n";
			$xml .= $first;
			$xml .= "		<action application=\"" . $this->xml_attribute($condition['condition_app']) . "\" data=\"" . $this->sanitize_data($condition['condition_data']) . "\"/>\n";
			$xml .= "	</condition>\n";

			$details[] = ['condition', 'regex', 'all', null, $group, 'never'];
			$details[] = ['regex', $field, $regex, null, $group, null];
			$details[] = ['regex', 'caller_id_number', $expression, null, $group, null];
			$details[] = ['action', $condition['condition_app'], $condition['condition_data'], null, $group, null];
			$group += 10;
		}

		//every other call
		$xml .= "	<condition field=\"" . $field . "\" expression=\"" . $this->xml_attribute($regex) . "\">\n";
		$xml .= $first;
		$details[] = ['condition', $field, $regex, null, $group, null];
		foreach ($steps as [$application, $data, $inline]) {
			$xml .= "		<action application=\"" . $this->xml_attribute($application) . "\" data=\"" . $this->sanitize_data($data) . "\"";
			if ($inline !== null) {
				$xml .= " inline=\"" . ($inline ? 'true' : 'false') . "\"";
			}
			$xml .= "/>\n";
			$details[] = ['action', $application, $data, $inline === null ? null : ($inline ? 'true' : 'false'), $group, null];
		}
		$xml .= "	</condition>\n";
		$xml .= "</extension>\n";

		//dialplan
		$dialplan = [
			'app_uuid' => self::dialplan_app_uuids[$type],
			'dialplan_uuid' => $record['dialplan_uuid'],
			'domain_uuid' => $this->domain_uuid,
			'dialplan_name' => $name,
			'dialplan_number' => $number,
			'dialplan_context' => $context,
			'dialplan_continue' => 'false',
			'dialplan_order' => $record['destination_order'],
			'dialplan_enabled' => $record['destination_enabled'],
			'dialplan_description' => $record['destination_description'],
			'dialplan_xml' => $xml,
		];
		if ($this->settings->get('destinations', 'dialplan_details', true)) {
			$order = 20;
			foreach ($details as [$tag, $detail_type, $data, $inline, $detail_group, $break]) {
				$detail = [
					'dialplan_detail_uuid' => uuid(),
					'domain_uuid' => $this->domain_uuid,
					'dialplan_uuid' => $record['dialplan_uuid'],
					'dialplan_detail_tag' => $tag,
					'dialplan_detail_type' => $detail_type,
					'dialplan_detail_data' => $data,
					'dialplan_detail_group' => (string)$detail_group,
					'dialplan_detail_order' => (string)$order,
					'dialplan_detail_enabled' => 'true',
				];
				if ($inline !== null) {
					$detail['dialplan_detail_inline'] = $inline;
				}
				if ($break !== null) {
					$detail['dialplan_detail_break'] = $break;
				}
				$dialplan['dialplan_details'][] = $detail;
				$order += 10;
			}
		}

		//destination
		$record['domain_uuid'] = $this->domain_uuid;
		$record['destination_context'] = $context;
		$record['destination_number_regex'] = $regex;
		$record['destination_conditions'] = empty($conditions) ? '' : json_encode($conditions);
		$record['destination_actions'] = json_encode($actions);
		$record['destination_app'] = $actions[0]['destination_app'] ?? '';
		$record['destination_data'] = $actions[0]['destination_data'] ?? '';
		$record['destination_alternate_app'] = $actions[1]['destination_app'] ?? '';
		$record['destination_alternate_data'] = $actions[1]['destination_data'] ?? '';

		//save, with temporary permissions for the dialplan as the GUI does
		$permissions = permissions::new();
		$temporary = ['dialplan_add', 'dialplan_detail_add', 'dialplan_edit', 'dialplan_detail_edit'];
		foreach ($temporary as $permission) {
			$permissions->add($permission, 'temp');
		}
		try {
			$this->save(['destinations' => [$record], 'dialplans' => [$dialplan]], self::app_name, self::app_uuid);
		}
		finally {
			foreach ($temporary as $permission) {
				$permissions->delete($permission, 'temp');
			}
		}

		$this->clear_cache($record);
	}

	/**
	 * An outbound destination has no dialplan, so the fields that shape one
	 * cannot be set on it.
	 */
	private function check_outbound(array $record, ?array $actions, ?array $conditions): void {
		if ($record['destination_type'] !== 'outbound') {
			return;
		}
		$errors = [];
		if (!empty($actions)) {
			$errors['destination_actions'] = 'Not used on an outbound destination.';
		}
		if (!empty($conditions)) {
			$errors['destination_conditions'] = 'Not used on an outbound destination.';
		}
		foreach (['destination_cid_name_prefix', 'destination_hold_music', 'destination_distinctive_ring', 'destination_ringback', 'fax_uuid', 'destination_accountcode'] as $name) {
			if (($record[$name] ?? '') !== '') {
				$errors[$name] = 'Not used on an outbound destination.';
			}
		}
		if ($record['destination_record'] === 'true') {
			$errors['destination_record'] = 'Not used on an outbound destination.';
		}
		$this->stop_on_errors($errors);
	}

	/**
	 * Escape action data for the dialplan xml, keeping ${variables}, which
	 * $this->xml_attribute() would remove.
	 */
	private function sanitize_data(string $data): string {
		return htmlspecialchars($data, ENT_XML1 | ENT_QUOTES, 'UTF-8');
	}

	/**
	 * Clear the cached dialplan for the number, in both of the forms the
	 * dialplan cache uses.
	 */
	private function clear_cache(array $row): void {
		if (($row['destination_type'] ?? 'inbound') === 'outbound') {
			return;
		}
		$context = ($row['destination_type'] ?? 'inbound') === 'inbound' ? 'public' : $this->domain_name;
		$cache = new cache($this->settings);
		$cache->delete('dialplan:' . $context);
		$number = (string)$row['destination_number'];
		$prefix = (string)$row['destination_prefix'];
		$digits = ltrim($number, '+');
		foreach (array_unique([$number, $digits, '+' . $digits, $prefix . $digits, '+' . $prefix . $digits]) as $key) {
			$cache->delete('dialplan:' . $context . ':' . $key);
		}
	}

	private function validator(): destinations {
		return new destinations(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
	}

	private function columns(): string {
		return implode(', ', array_merge(self::read_only, array_keys(self::fields), ['destination_actions', 'destination_conditions']));
	}

	private function find(string $id): array {
		$sql = "select " . $this->columns() . " from v_destinations ";
		$sql .= "where domain_uuid = :domain_uuid and destination_uuid = :destination_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'destination_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Destination not found.');
		}
		return $row;
	}

	/**
	 * Decode the stored actions.
	 */
	private function actions($json): array {
		$actions = is_string($json) ? json_decode($json, true) : $json;
		$result = [];
		foreach (is_array($actions) ? $actions : [] as $action) {
			if (!empty($action['destination_app'])) {
				$result[] = ['destination_app' => (string)$action['destination_app'], 'destination_data' => (string)($action['destination_data'] ?? '')];
			}
		}
		return $result;
	}

	/**
	 * Decode the stored caller ID conditions.
	 */
	private function conditions($json): array {
		$conditions = is_string($json) ? json_decode($json, true) : $json;
		$result = [];
		foreach (is_array($conditions) ? $conditions : [] as $condition) {
			if (!empty($condition['condition_field']) && isset($condition['condition_expression'])) {
				$result[] = [
					'condition_field' => (string)$condition['condition_field'],
					'condition_expression' => (string)$condition['condition_expression'],
					'condition_app' => (string)($condition['condition_app'] ?? ''),
					'condition_data' => (string)($condition['condition_data'] ?? ''),
					'condition_description' => (string)($condition['condition_description'] ?? ''),
				];
			}
		}
		return $result;
	}

	/**
	 * The row as returned to the client.
	 */
	private function present(array $row): array {
		$row['destination_actions'] = $this->actions($row['destination_actions']);
		$row['destination_conditions'] = $this->conditions($row['destination_conditions']);
		return $row;
	}

	/**
	 * An inbound number may only be used once across all domains, unless the
	 * destinations "unique" setting is turned off.
	 */
	private function check_unique(array $record, ?string $exclude_uuid): void {
		if ($record['destination_type'] !== 'inbound' || !$this->settings->get('destinations', 'unique', true)) {
			return;
		}
		$sql = "select count(*) from v_destinations ";
		$sql .= "where (destination_number = :number or coalesce(destination_prefix, '') || destination_number = :number) ";
		$sql .= "and destination_type = 'inbound' ";
		$parameters = ['number' => $record['destination_prefix'] . $record['destination_number']];
		if ($exclude_uuid !== null) {
			$sql .= "and destination_uuid <> :destination_uuid ";
			$parameters['destination_uuid'] = $exclude_uuid;
		}
		if ((int)$this->database->select($sql, $parameters, 'column') !== 0) {
			throw new api_exception(409, 'conflict', "The number '" . $parameters['number'] . "' is already in use.");
		}
	}

	/**
	 * Validate the request body.
	 *
	 * @return array [fields to save, actions or null when not sent, conditions or null when not sent]
	 */
	private function input(): array {
		$body = $this->request->body;
		$actions_body = $body['destination_actions'] ?? null;
		$has_actions = array_key_exists('destination_actions', $body);
		$conditions_body = $body['destination_conditions'] ?? null;
		$has_conditions = array_key_exists('destination_conditions', $body);
		unset($body['destination_actions'], $body['destination_conditions']);

		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);

		if (isset($input['destination_type']) && !in_array($input['destination_type'], ['inbound', 'local', 'outbound'], true)) {
			$errors['destination_type'] = "Must be 'inbound', 'local' or 'outbound'.";
		}
		if (isset($input['destination_ringback']) && $input['destination_ringback'] !== '') {
			$ringbacks = new ringbacks(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
			if (!$ringbacks->valid($input['destination_ringback'])) {
				$errors['destination_ringback'] = 'Not a ringback the GUI offers, such as ${us-ring} or local_stream://default.';
			}
		}
		if (isset($input['fax_uuid']) && $input['fax_uuid'] !== '') {
			$sql = "select count(*) from v_fax where domain_uuid = :domain_uuid and fax_uuid = :fax_uuid ";
			if (!is_uuid($input['fax_uuid']) || (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'fax_uuid' => $input['fax_uuid']], 'column') === 0) {
				$errors['fax_uuid'] = 'No fax server with this uuid in this domain.';
			}
		}
		foreach (['destination_hold_music', 'destination_distinctive_ring', 'destination_cid_name_prefix', 'destination_accountcode'] as $name) {
			if (isset($input[$name]) && strpbrk($input[$name], '<>"\\') !== false) {
				$errors[$name] = 'May not contain < > " or \\.';
			}
		}

		if (isset($input['destination_number']) && $input['destination_number'] !== '' && !preg_match('/^\+?[0-9]+$/', $input['destination_number'])) {
			$errors['destination_number'] = 'Must be digits, optionally starting with +. Ranges and patterns are not supported.';
		}
		if (isset($input['destination_prefix']) && $input['destination_prefix'] !== '' && !ctype_digit($input['destination_prefix'])) {
			$errors['destination_prefix'] = 'Must contain digits only.';
		}
		if (isset($input['destination_order']) && ((int)$input['destination_order'] < 0 || (int)$input['destination_order'] > 999)) {
			$errors['destination_order'] = 'Must be between 0 and 999.';
		}

		//each action must be one the user may route calls to in this domain
		$actions = null;
		if ($has_actions) {
			if (!is_array($actions_body) || !array_is_list($actions_body)) {
				$errors['destination_actions'] = 'Must be a list.';
			}
			else {
				$actions = [];
				$validator = $this->validator();
				foreach ($actions_body as $i => $action) {
					$app = is_array($action) ? ($action['destination_app'] ?? null) : null;
					$data = is_array($action) ? ($action['destination_data'] ?? null) : null;
					if (!is_string($app) || !is_string($data) || $app === '') {
						$errors["destination_actions[$i]"] = "Must be an object with 'destination_app' and 'destination_data'.";
					}
					elseif (!$validator->valid($app . ':' . $data)) {
						$errors["destination_actions[$i]"] = "Not a destination this user may route calls to in this domain. Example: transfer and '6000 XML " . $this->domain_name . "'.";
					}
					else {
						$actions[] = ['destination_app' => $app, 'destination_data' => $data];
					}
				}
			}
		}

		//calls from particular caller IDs can go somewhere else
		$conditions = null;
		if ($has_conditions) {
			if (!is_array($conditions_body) || !array_is_list($conditions_body)) {
				$errors['destination_conditions'] = 'Must be a list.';
			}
			else {
				$conditions = [];
				$validator = $validator ?? $this->validator();
				foreach ($conditions_body as $i => $condition) {
					$field = is_array($condition) ? ($condition['condition_field'] ?? 'caller_id_number') : null;
					$expression = is_array($condition) ? ($condition['condition_expression'] ?? null) : null;
					$app = is_array($condition) ? ($condition['condition_app'] ?? null) : null;
					$data = is_array($condition) ? ($condition['condition_data'] ?? null) : null;
					$description = is_array($condition) ? ($condition['condition_description'] ?? '') : '';
					if (!in_array($field, ['caller_id_number', 'caller_id_number_prefix'], true)) {
						$errors["destination_conditions[$i].condition_field"] = "Must be 'caller_id_number' or 'caller_id_number_prefix'.";
					}
					elseif (!is_string($expression) || !preg_match('/^[+0-9*]+$/', $expression)) {
						$errors["destination_conditions[$i].condition_expression"] = 'Required. May only contain digits, + and *.';
					}
					elseif (!is_string($app) || !is_string($data) || $app === '' || !$validator->valid($app . ':' . $data)) {
						$errors["destination_conditions[$i]"] = "condition_app and condition_data must be a destination this user may route calls to in this domain.";
					}
					elseif (!is_string($description) || strlen($description) > 255 || preg_match('/[\x00-\x1f\x7f]/', $description)) {
						$errors["destination_conditions[$i].condition_description"] = 'Must be a string of at most 255 characters.';
					}
					else {
						$conditions[] = ['condition_field' => $field, 'condition_expression' => $expression, 'condition_app' => $app, 'condition_data' => $data, 'condition_description' => $description];
					}
				}
			}
		}

		$this->stop_on_errors($errors);
		return [$input, $actions, $conditions];
	}

}

?>
