<?php

/**
 * /v1/outbound_routes
 *
 * An outbound route sends dialed numbers that match an expression to a
 * gateway in the current domain.
 *
 *   POST /v1/outbound_routes
 *   {"gateway_uuid": "<uuid>", "dialplan_expression": "^\\+?1?([2-9]\\d{9})$", "prefix_number": "+1"}
 *
 * The part of the number in (brackets) is what is sent to the gateway, after
 * prefix_number. Set "emergency": true for 911 style routes so the
 * extension's emergency caller ID is used. gateway_uuid_2 and gateway_uuid_3
 * are tried in turn if the first gateway fails.
 *
 * Two other kinds of route, chosen with "route_type":
 *   "bridge"   sends the call to a bridge (bridge_uuid) from the Bridges app
 *   "transfer" sends the captured number back through the domain's dialplan
 *
 * Follows app/dialplan_outbound/dialplan_outbound_add.php. As in the GUI, a
 * route is two dialplans: one that marks the call as outbound, and the route
 * itself, which is the one this resource lists and addresses by uuid. What a
 * route matches and where it sends calls cannot be changed; delete it and add
 * a new one. The GUI's enum, freetdm and xmpp route types are not handled.
 */
class api_outbound_routes extends api_resource {

	const app_name = 'dialplans';
	const app_uuid = '8c914ec3-9fc0-8ab5-4cda-6c9288bdc9a3';

	const direction_name = 'call_direction-outbound';

	const fields = [
		'route_type' => ['string', null],
		'gateway_uuid' => ['string', null],
		'gateway_uuid_2' => ['string', null],
		'gateway_uuid_3' => ['string', null],
		'bridge_uuid' => ['string', 'bridge_view'],
		'dialplan_expression' => ['string', null],
		'prefix_number' => ['string', null],
		'emergency' => ['boolean', null],
		'limit' => ['integer', null],
		'toll_allow' => ['string', null],
		'pin_number' => ['string', null],
		'dialplan_order' => ['integer', null],
		'dialplan_enabled' => ['boolean', null],
		'dialplan_description' => ['string', null],
	];

	const read_only = ['dialplan_uuid', 'domain_uuid', 'dialplan_name', 'dialplan_context', 'gateway_uuids', 'bridges', 'insert_date', 'update_date'];

	const columns = 'dialplan_uuid, domain_uuid, dialplan_name, dialplan_context, dialplan_order, dialplan_enabled, dialplan_description, insert_date, update_date';

	/**
	 * GET /v1/outbound_routes?limit=50&offset=0
	 */
	public function index(): void {
		$this->require_permission('outbound_route_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid and app_uuid = :app_uuid and dialplan_name not like :direction ";
		$parameters = ['domain_uuid' => $this->domain_uuid, 'app_uuid' => self::app_uuid, 'direction' => self::direction_name . '%'];

		$total = (int)$this->database->select("select count(*) from v_dialplans " . $where, $parameters, 'column');
		$sql = "select " . self::columns . " from v_dialplans " . $where;
		$sql .= "order by dialplan_order asc, dialplan_name asc, dialplan_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row = $this->present($row);
		}

		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/outbound_routes/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('outbound_route_view');
		api_response::data($this->present($this->find($id)));
	}

	/**
	 * POST /v1/outbound_routes
	 */
	public function create(): void {
		$this->require_permission('outbound_route_add');
		$input = $this->input();

		//what kind of route it is, and the fields that kind needs
		$type = $input['route_type'] ?? 'gateway';
		$required = ['gateway' => ['gateway_uuid', 'dialplan_expression'], 'bridge' => ['bridge_uuid', 'dialplan_expression'], 'transfer' => ['dialplan_expression']];
		$not_allowed = ['gateway' => ['bridge_uuid'], 'bridge' => ['gateway_uuid', 'gateway_uuid_2', 'gateway_uuid_3'], 'transfer' => ['gateway_uuid', 'gateway_uuid_2', 'gateway_uuid_3', 'bridge_uuid', 'prefix_number', 'emergency']];
		$errors = [];
		foreach ($required[$type] as $name) {
			if (!isset($input[$name]) || $input[$name] === '') {
				$errors[$name] = 'Required.';
			}
		}
		foreach ($not_allowed[$type] as $name) {
			if (isset($input[$name]) && $input[$name] !== '') {
				$errors[$name] = "Not used when route_type is '$type'.";
			}
		}
		$this->stop_on_errors($errors);

		$expression = $input['dialplan_expression'];
		$prefix = $input['prefix_number'] ?? '';
		$emergency = ($input['emergency'] ?? 'false') === 'true';
		$limit = $input['limit'] ?? '';
		$toll_allow = $input['toll_allow'] ?? '';
		$pin = $input['pin_number'] ?? '';
		$order = $input['dialplan_order'] ?? '100';
		$enabled = $input['dialplan_enabled'] ?? 'true';
		$description = $input['dialplan_description'] ?? '';
		$context = $this->domain_name;
		$label = filename_safe($expression);
		if ($label === '') {
			$label = 'route';
		}

		//where the calls go, and the name of the route, as the GUI builds them
		$bridges = [];
		if ($type === 'gateway') {
			foreach (['gateway_uuid', 'gateway_uuid_2', 'gateway_uuid_3'] as $name) {
				if (!isset($input[$name]) || $input[$name] === '') {
					continue;
				}
				//each gateway must be in this domain
				$sql = "select gateway from v_gateways where domain_uuid = :domain_uuid and gateway_uuid = :gateway_uuid ";
				$gateway_name = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'gateway_uuid' => $input[$name]], 'column');
				if (empty($gateway_name)) {
					throw new api_exception(422, 'validation_failed', 'One or more fields are invalid.', [$name => 'No gateway with this uuid in this domain.']);
				}
				if (empty($bridges)) {
					$route_name = $gateway_name . '.' . $label;
				}
				$bridges[] = 'sofia/gateway/' . $input[$name] . '/' . $prefix . '$1';
			}
		}
		elseif ($type === 'bridge') {
			$sql = "select bridge_destination from v_bridges where domain_uuid = :domain_uuid and bridge_uuid = :bridge_uuid and bridge_enabled = true ";
			$bridge_destination = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'bridge_uuid' => $input['bridge_uuid']], 'column');
			if (empty($bridge_destination)) {
				throw new api_exception(422, 'validation_failed', 'One or more fields are invalid.', ['bridge_uuid' => 'No enabled bridge with this uuid in this domain.']);
			}
			$bridges[] = $bridge_destination;
			$route_name = 'bridge.' . $label;
		}
		else {
			$bridges[] = '$1 XML ${domain_name}';
			$route_name = 'transfer.' . $label;
		}
		$name = $route_name;

		$sql = "select count(*) from v_dialplans where domain_uuid = :domain_uuid and app_uuid = :app_uuid and dialplan_name = :dialplan_name ";
		if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'app_uuid' => self::app_uuid, 'dialplan_name' => $name], 'column') !== 0) {
			throw new api_exception(409, 'conflict', "The outbound route '$name' already exists.");
		}

		//the dialplan that marks the call as outbound
		$direction_uuid = uuid();
		$direction = [
			'domain_uuid' => $this->domain_uuid,
			'dialplan_uuid' => $direction_uuid,
			'app_uuid' => self::app_uuid,
			'dialplan_name' => self::direction_name . ($description === '' ? '.' . $label : ''),
			'dialplan_order' => '22',
			'dialplan_continue' => 'true',
			'dialplan_context' => $context,
			'dialplan_enabled' => $enabled,
			'dialplan_description' => $description,
			'dialplan_details' => $this->details($direction_uuid, [
				['condition', '${user_exists}', 'false'],
				['condition', '${call_direction}', '^$'],
				['condition', 'destination_number', $expression],
				['action', 'export', 'call_direction=outbound', 'true', 'true'],
			]),
		];

		//the route
		$caller_id = $emergency ? 'emergency' : 'outbound';
		$limited = $limit !== '' ? 'true' : 'false';
		$pin_enabled = $pin !== '' ? 'true' : 'false';
		$rows = [['condition', '${user_exists}', 'false']];
		if ($toll_allow !== '') {
			$rows[] = ['condition', '${toll_allow}', $toll_allow];
		}
		$rows[] = ['condition', 'destination_number', $expression];
		if ($type !== 'transfer') {
			$rows[] = ['action', 'set', 'sip_h_accountcode=${accountcode}', 'false'];
		}
		$rows[] = ['action', 'export', 'call_direction=outbound', 'true', 'true'];
		$rows[] = ['action', 'unset', 'call_timeout'];
		if ($type !== 'transfer') {
			$rows[] = ['action', 'set', 'hangup_after_bridge=true'];
			$rows[] = ['action', 'set', 'effective_caller_id_name=${' . $caller_id . '_caller_id_name}'];
			$rows[] = ['action', 'set', 'effective_caller_id_number=${' . $caller_id . '_caller_id_number}'];
			$rows[] = ['action', 'set', 'inherit_codec=true'];
			$rows[] = ['action', 'set', 'ignore_display_updates=true'];
			$rows[] = ['action', 'set', 'callee_id_number=$1'];
			$rows[] = ['action', 'set', 'continue_on_fail=1,2,3,6,18,21,27,28,31,34,38,41,42,44,58,88,111,403,501,602,607,809'];
		}
		$rows[] = ['action', 'set', 'limit_max=' . $limit, $limited];
		$rows[] = ['action', 'limit', 'hash ${domain_name} outbound ${limit_max} !USER_BUSY', $limited];
		//digits dialed before the number to reach an outside line, as in ^9(\d{10})$
		$outbound_prefix = preg_replace('/^\^(\d{1,})\(.*/', '$1', $expression);
		if ($outbound_prefix !== $expression) {
			$rows[] = ['action', 'set', 'outbound_prefix=' . $outbound_prefix];
		}
		$rows[] = ['action', 'set', 'pin_number=' . $pin, $pin_enabled];
		$rows[] = ['action', 'lua', 'pin_number.lua', $pin_enabled];
		if (strlen($prefix) > 2) {
			$rows[] = ['action', 'set', 'provider_prefix=' . $prefix];
		}
		foreach ($bridges as $bridge) {
			$rows[] = ['action', $type === 'transfer' ? 'transfer' : 'bridge', $bridge];
		}

		$route_uuid = uuid();
		$route = [
			'domain_uuid' => $this->domain_uuid,
			'dialplan_uuid' => $route_uuid,
			'app_uuid' => self::app_uuid,
			'dialplan_name' => $name,
			'dialplan_order' => $order,
			'dialplan_continue' => 'false',
			'dialplan_context' => $context,
			'dialplan_enabled' => $enabled,
			'dialplan_description' => $description,
			'dialplan_details' => $this->details($route_uuid, $rows),
		];

		//save both, then build their xml from the details
		$this->with_permissions(['dialplan_add', 'dialplan_detail_add', 'dialplan_edit'], function () use ($direction, $route, $direction_uuid, $route_uuid) {
			$this->save(['dialplans' => [$direction, $route]], self::app_name, self::app_uuid);
			foreach ([$route_uuid, $direction_uuid] as $dialplan_uuid) {
				$dialplan = new dialplan(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'user_uuid' => $this->user_uuid]);
				$dialplan->source = 'details';
				$dialplan->destination = 'database';
				$dialplan->uuid = $dialplan_uuid;
				$dialplan->xml();
			}
		});

		$this->clear_cache($context);
		api_response::data($this->present($this->find($route_uuid)), 201);
	}

	/**
	 * PUT or PATCH /v1/outbound_routes/<uuid>
	 * Changes dialplan_order, dialplan_enabled and dialplan_description.
	 */
	public function update(string $id): void {
		$this->require_permission('outbound_route_edit');
		$before = $this->find($id);
		$input = $this->input();
		foreach (['route_type', 'gateway_uuid', 'gateway_uuid_2', 'gateway_uuid_3', 'bridge_uuid', 'dialplan_expression', 'prefix_number', 'emergency', 'limit', 'toll_allow', 'pin_number'] as $name) {
			if (array_key_exists($name, $input)) {
				throw new api_exception(422, 'validation_failed', "The '$name' field cannot be changed. Delete the route and add a new one.");
			}
		}
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$record = $input;
		$record['dialplan_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		$this->with_permissions(['dialplan_edit'], function () use ($record) {
			$this->save(['dialplans' => [$record]], self::app_name, self::app_uuid);
		});

		$this->clear_cache($before['dialplan_context']);
		api_response::data($this->present($this->find($id)));
	}

	/**
	 * DELETE /v1/outbound_routes/<uuid>
	 * Also removes the matching "call_direction-outbound" dialplan, unless
	 * another route in the domain uses the same expression.
	 */
	public function delete(string $id): void {
		$this->require_permission('outbound_route_delete');
		$row = $this->find($id);
		$expression = $this->expression($id);

		$dialplan_uuids = [$id];
		if ($expression !== null) {
			//routes and direction dialplans in the domain with the same expression
			$sql = "select d.dialplan_uuid, d.dialplan_name from v_dialplans as d ";
			$sql .= "where d.domain_uuid = :domain_uuid and d.app_uuid = :app_uuid and d.dialplan_uuid <> :dialplan_uuid ";
			$sql .= "and exists ( ";
			$sql .= "	select 1 from v_dialplan_details as t where t.dialplan_uuid = d.dialplan_uuid ";
			$sql .= "	and t.dialplan_detail_tag = 'condition' and t.dialplan_detail_type = 'destination_number' and t.dialplan_detail_data = :expression ";
			$sql .= ") ";
			$parameters = ['domain_uuid' => $this->domain_uuid, 'app_uuid' => self::app_uuid, 'dialplan_uuid' => $id, 'expression' => $expression];
			$matches = $this->database->select($sql, $parameters, 'all');
			$directions = [];
			$other_routes = 0;
			foreach (is_array($matches) ? $matches : [] as $match) {
				if (strpos($match['dialplan_name'], self::direction_name) === 0) {
					$directions[] = $match['dialplan_uuid'];
				}
				else {
					$other_routes++;
				}
			}
			if ($other_routes === 0) {
				$dialplan_uuids = array_merge($dialplan_uuids, $directions);
			}
		}

		$array = [];
		foreach ($dialplan_uuids as $x => $dialplan_uuid) {
			$array['dialplans'][$x]['dialplan_uuid'] = $dialplan_uuid;
			$array['dialplans'][$x]['domain_uuid'] = $this->domain_uuid;
			$array['dialplan_details'][$x]['dialplan_uuid'] = $dialplan_uuid;
		}
		$this->delete_rows($array, ['dialplan_delete', 'dialplan_detail_delete'], self::app_name, self::app_uuid);

		$sql = "select count(*) from v_dialplans where dialplan_uuid = :dialplan_uuid ";
		if ((int)$this->database->select($sql, ['dialplan_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The outbound route could not be deleted.');
		}

		$this->clear_cache($row['dialplan_context']);
		api_response::send(204);
	}

	/**
	 * Build dialplan detail records.
	 *
	 * @param array $rows List of [tag, type, data, enabled = 'true', inline = null]
	 */
	private function details(string $dialplan_uuid, array $rows): array {
		$details = [];
		$order = 10;
		foreach ($rows as $row) {
			$detail = [
				'dialplan_detail_uuid' => uuid(),
				'domain_uuid' => $this->domain_uuid,
				'dialplan_uuid' => $dialplan_uuid,
				'dialplan_detail_tag' => $row[0],
				'dialplan_detail_type' => $row[1],
				'dialplan_detail_data' => $row[2],
				'dialplan_detail_order' => (string)$order,
				'dialplan_detail_group' => '0',
				'dialplan_detail_enabled' => $row[3] ?? 'true',
			];
			if (isset($row[4])) {
				$detail['dialplan_detail_inline'] = $row[4];
			}
			$details[] = $detail;
			$order += 10;
		}
		return $details;
	}

	/**
	 * Run a function with temporary permissions, as the GUI does when it
	 * saves a route's dialplans.
	 */
	private function with_permissions(array $temporary, callable $function): void {
		$permissions = permissions::new();
		foreach ($temporary as $name) {
			$permissions->add($name, 'temp');
		}
		try {
			$function();
		}
		finally {
			foreach ($temporary as $name) {
				$permissions->delete($name, 'temp');
			}
		}
	}

	private function clear_cache(?string $context): void {
		$cache = new cache($this->settings);
		$cache->delete('dialplan:' . (!empty($context) ? $context : $this->domain_name));
	}

	private function find(string $id): array {
		$sql = "select " . self::columns . " from v_dialplans ";
		$sql .= "where domain_uuid = :domain_uuid and dialplan_uuid = :dialplan_uuid and app_uuid = :app_uuid and dialplan_name not like :direction ";
		$parameters = ['domain_uuid' => $this->domain_uuid, 'dialplan_uuid' => $id, 'app_uuid' => self::app_uuid, 'direction' => self::direction_name . '%'];
		$row = $this->database->select($sql, $parameters, 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Outbound route not found.');
		}
		return $row;
	}

	/**
	 * The expression a route matches dialed numbers against.
	 */
	private function expression(string $dialplan_uuid): ?string {
		$sql = "select dialplan_detail_data from v_dialplan_details ";
		$sql .= "where dialplan_uuid = :dialplan_uuid and dialplan_detail_tag = 'condition' and dialplan_detail_type = 'destination_number' ";
		$sql .= "order by dialplan_detail_order asc limit 1 ";
		$expression = $this->database->select($sql, ['dialplan_uuid' => $dialplan_uuid], 'column');
		return is_string($expression) && $expression !== '' ? $expression : null;
	}

	/**
	 * The row as returned to the client, with the expression and where the
	 * calls are sent.
	 */
	private function present(array $row): array {
		$row['dialplan_expression'] = $this->expression($row['dialplan_uuid']);
		$sql = "select dialplan_detail_data from v_dialplan_details ";
		$sql .= "where dialplan_uuid = :dialplan_uuid and dialplan_detail_tag = 'action' and dialplan_detail_type in ('bridge', 'transfer') ";
		$sql .= "and (dialplan_detail_enabled = true or dialplan_detail_enabled is null) ";
		$sql .= "order by dialplan_detail_order asc ";
		$bridges = $this->database->select($sql, ['dialplan_uuid' => $row['dialplan_uuid']], 'all');
		$row['bridges'] = array_column(is_array($bridges) ? $bridges : [], 'dialplan_detail_data');
		$row['gateway_uuids'] = [];
		foreach ($row['bridges'] as $bridge) {
			if (preg_match('#^sofia/gateway/([0-9a-fA-F-]{36})/#', $bridge, $matches)) {
				$row['gateway_uuids'][] = strtolower($matches[1]);
			}
		}
		return $row;
	}

	/**
	 * Validate the request body and return the fields to save.
	 */
	private function input(): array {
		$errors = [];
		$input = $this->convert($this->request->body, self::fields, self::read_only, $errors);

		foreach (['gateway_uuid', 'gateway_uuid_2', 'gateway_uuid_3', 'bridge_uuid'] as $name) {
			if (isset($input[$name]) && $input[$name] !== '' && !is_uuid($input[$name])) {
				$errors[$name] = 'Must be a UUID.';
			}
		}
		if (isset($input['route_type']) && !in_array($input['route_type'], ['gateway', 'bridge', 'transfer'], true)) {
			$errors['route_type'] = "Must be 'gateway', 'bridge' or 'transfer'.";
		}
		//a PIN callers must enter, or 'database' to check the PIN Numbers app
		if (isset($input['pin_number']) && $input['pin_number'] !== '') {
			if ($input['pin_number'] === 'database') {
				$this->require_permission('outbound_route_pin_database');
			}
			elseif (ctype_digit($input['pin_number'])) {
				$this->require_permission('outbound_route_pin_number');
			}
			else {
				$errors['pin_number'] = "Must be digits, or 'database' to use the PIN Numbers app.";
			}
		}
		if (isset($input['dialplan_expression']) && $input['dialplan_expression'] !== '') {
			$expression = $input['dialplan_expression'];
			if (@preg_match('~' . str_replace('~', '\~', $expression) . '~', '') === false) {
				$errors['dialplan_expression'] = 'Must be a valid regular expression.';
			}
			elseif (strpos($expression, '(') === false) {
				$errors['dialplan_expression'] = 'Must have a (group) for the part of the number that is sent to the gateway.';
			}
		}
		if (isset($input['prefix_number']) && $input['prefix_number'] !== '' && !preg_match('/^\+?[0-9]*$/', $input['prefix_number'])) {
			$errors['prefix_number'] = 'Must be digits, optionally starting with +.';
		}
		if (isset($input['dialplan_order']) && ((int)$input['dialplan_order'] < 100 || (int)$input['dialplan_order'] > 300)) {
			$errors['dialplan_order'] = 'Must be between 100 and 300.';
		}
		if (isset($input['toll_allow']) && $input['toll_allow'] !== '' && !preg_match('/^[A-Za-z0-9_,|^$()-]+$/', $input['toll_allow'])) {
			$errors['toll_allow'] = 'May only contain letters, digits and _ , | ^ $ ( ) -';
		}

		$this->stop_on_errors($errors);
		return $input;
	}

}

?>
