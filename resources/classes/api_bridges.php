<?php

/**
 * /v1/bridges
 *
 * A bridge is a named dial string, for example
 * "sofia/gateway/<gateway uuid>/15551234567". It can be chosen as a
 * destination and by outbound routes (bridge_uuid in /v1/outbound_routes).
 *
 *   POST /v1/bridges
 *   {"bridge_name": "front desk mobile", "bridge_action": "gateway",
 *    "bridge_gateways": ["<gateway uuid>"], "destination_number": "15551234567"}
 *
 * Follows app/bridges/bridge_edit.php and the bridges class. The dial string
 * is built from parts the way the page builds it (action, gateways or
 * profile, destination number, variables). A whole "bridge_destination" is
 * also accepted, but only if it is a dial string the page's builder could
 * have made; it is taken apart, checked and built again.
 *
 * The page does nothing after saving besides clearing the destinations kept
 * in the browser session, so there is no cache to clear. Bridge import
 * (bridge_imports.php), copying and toggling are not handled.
 */
class api_bridges extends api_resource {

	const app_name = 'bridges';
	const app_uuid = 'a6a7c4c5-340a-43ce-bcbc-2ed9bab8659d';

	const actions = ['user', 'gateway', 'profile', 'loopback'];

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'bridge_name' => ['string', null],
		'bridge_destination' => ['string', null],
		'bridge_action' => ['string', null],
		'bridge_profile' => ['string', null],
		'destination_number' => ['string', null],
		'bridge_enabled' => ['boolean', null],
		'bridge_description' => ['string', null],
	];

	const columns = ['bridge_uuid', 'domain_uuid', 'bridge_name', 'bridge_destination', 'bridge_enabled', 'bridge_description', 'insert_date', 'update_date'];

	const read_only = ['bridge_uuid', 'domain_uuid', 'insert_date', 'update_date'];

	//the parts of a dial string
	const parts = ['bridge_action', 'bridge_profile', 'bridge_gateways', 'destination_number', 'bridge_variables'];

	const uuid_pattern = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

	/**
	 * GET /v1/bridges?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('bridge_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(bridge_name) like :search or lower(bridge_destination) like :search or lower(bridge_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_bridges " . $where, $parameters, 'column');
		$sql = "select " . implode(', ', self::columns) . " from v_bridges " . $where;
		$sql .= "order by bridge_name asc, bridge_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row = $this->with_parts($row);
		}

		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/bridges/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('bridge_view');
		api_response::data($this->with_parts($this->find($id)));
	}

	/**
	 * POST /v1/bridges
	 */
	public function create(): void {
		$this->require_permission('bridge_add');
		[$input, $destination] = $this->input(null);

		$errors = [];
		if (!isset($input['bridge_name']) || $input['bridge_name'] === '') {
			$errors['bridge_name'] = 'Required.';
		}
		if ($destination === null) {
			$errors['bridge_destination'] = "Required: send 'bridge_action' with its parts, or 'bridge_destination'.";
		}
		$this->stop_on_errors($errors);

		$record = $input + [
			'bridge_enabled' => 'true',
			'bridge_description' => '',
		];
		$record['bridge_destination'] = $destination;
		$record['bridge_uuid'] = uuid();
		$record['domain_uuid'] = $this->domain_uuid;

		$this->save(['bridges' => [$record]], self::app_name, self::app_uuid);
		api_response::data($this->with_parts($this->find($record['bridge_uuid'])), 201);
	}

	/**
	 * PUT or PATCH /v1/bridges/<uuid>
	 * Only the fields that are sent are changed. Parts of the dial string
	 * that are not sent keep their value, unless bridge_action changes.
	 */
	public function update(string $id): void {
		$this->require_permission('bridge_edit');
		$before = $this->find($id);
		[$input, $destination] = $this->input($before);
		if (empty($input) && $destination === null) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		if (array_key_exists('bridge_name', $input) && $input['bridge_name'] === '') {
			$errors['bridge_name'] = 'Cannot be empty.';
		}
		$this->stop_on_errors($errors);

		$record = $input;
		if ($destination !== null) {
			$record['bridge_destination'] = $destination;
		}
		$record['bridge_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;

		$this->save(['bridges' => [$record]], self::app_name, self::app_uuid);
		api_response::data($this->with_parts($this->find($id)));
	}

	/**
	 * DELETE /v1/bridges/<uuid>
	 * Outbound routes made with the bridge keep their own copy of the dial
	 * string and are not changed.
	 */
	public function delete(string $id): void {
		$this->require_permission('bridge_delete');
		$this->find($id);

		$array['bridges'][0]['bridge_uuid'] = $id;
		$array['bridges'][0]['domain_uuid'] = $this->domain_uuid;
		$this->delete_rows($array, [], self::app_name, self::app_uuid);

		$sql = "select count(*) from v_bridges where bridge_uuid = :bridge_uuid ";
		if ((int)$this->database->select($sql, ['bridge_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The bridge could not be deleted.');
		}
		api_response::send(204);
	}

	private function find(string $id): array {
		$sql = "select " . implode(', ', self::columns) . " from v_bridges ";
		$sql .= "where domain_uuid = :domain_uuid and bridge_uuid = :bridge_uuid ";
		$row = is_uuid($id) ? $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'bridge_uuid' => $id], 'row') : null;
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Bridge not found.');
		}
		return $row;
	}

	/**
	 * Add the parts of the dial string to a row, as the edit page shows
	 * them. They are null when the dial string is not one the page builds.
	 */
	private function with_parts(array $row): array {
		$parts = $this->parse((string)$row['bridge_destination']);
		foreach (self::parts as $name) {
			$row[$name] = $parts[$name] ?? null;
		}
		if ($parts !== null) {
			$row['bridge_variables'] = (object)$parts['bridge_variables'];
		}
		return $row;
	}

	/**
	 * Take a dial string apart. Only the forms the edit page builds are
	 * understood:
	 *   user/<number>
	 *   loopback/<number>
	 *   [{name=value,...}]sofia/gateway/<gateway uuid>/<number>[,sofia/gateway/<gateway uuid>/<number>]...
	 *   [{name=value,...}]sofia/<profile>/<number>
	 *
	 * @return array|null The parts, or null for any other dial string
	 */
	private function parse(string $destination): ?array {
		$parts = ['bridge_action' => null, 'bridge_profile' => null, 'bridge_gateways' => [], 'destination_number' => null, 'bridge_variables' => []];

		//the variables inside { and }
		if (preg_match('/^\{([^{}]*)\}/', $destination, $matches)) {
			foreach (explode(',', $matches[1]) as $variable) {
				$pair = explode('=', $variable, 2);
				if (count($pair) !== 2 || $pair[0] === '' || $pair[1] === '' || isset($parts['bridge_variables'][$pair[0]])) {
					return null;
				}
				$parts['bridge_variables'][$pair[0]] = $pair[1];
			}
			$destination = substr($destination, strlen($matches[0]));
		}

		if (preg_match('#^(user|loopback)/([^,]+)$#D', $destination, $matches)) {
			if (!empty($parts['bridge_variables'])) {
				return null;
			}
			$parts['bridge_action'] = $matches[1];
			$parts['destination_number'] = $matches[2];
			return $parts;
		}
		if (strpos($destination, 'sofia/gateway/') === 0) {
			foreach (explode(',', $destination) as $leg) {
				if (!preg_match('#^sofia/gateway/(' . self::uuid_pattern . ')/([^/,]+)$#D', $leg, $matches)) {
					return null;
				}
				//the page keeps one number for all gateways
				if ($parts['destination_number'] !== null && $parts['destination_number'] !== $matches[2]) {
					return null;
				}
				$parts['bridge_gateways'][] = strtolower($matches[1]);
				$parts['destination_number'] = $matches[2];
			}
			$parts['bridge_action'] = 'gateway';
			return $parts;
		}
		if (preg_match('#^sofia/([^/,]+)/([^/,]+)$#D', $destination, $matches)) {
			$parts['bridge_action'] = 'profile';
			$parts['bridge_profile'] = $matches[1];
			$parts['destination_number'] = $matches[2];
			return $parts;
		}
		return null;
	}

	/**
	 * Build the dial string from its parts, as the edit page does.
	 */
	private function build(array $parts): string {
		$number = $parts['destination_number'];
		if ($parts['bridge_action'] === 'user' || $parts['bridge_action'] === 'loopback') {
			return $parts['bridge_action'] . '/' . $number;
		}
		if ($parts['bridge_action'] === 'gateway') {
			$legs = [];
			foreach ($parts['bridge_gateways'] as $gateway_uuid) {
				$legs[] = 'sofia/gateway/' . $gateway_uuid . '/' . $number;
			}
			$destination = implode(',', $legs);
		}
		else {
			$destination = 'sofia/' . $parts['bridge_profile'] . '/' . $number;
		}
		$variables = [];
		foreach ($parts['bridge_variables'] as $name => $value) {
			$variables[] = $name . '=' . $value;
		}
		if (!empty($variables)) {
			$destination = '{' . implode(',', $variables) . '}' . $destination;
		}
		return $destination;
	}

	/**
	 * The names of the variables the page offers: the "bridge > variable"
	 * setting, each "name" or "name=default value".
	 */
	private function variable_names(): array {
		$names = [];
		$setting = $this->settings->get('bridge', 'variable', []);
		foreach (is_array($setting) ? $setting : [] as $variable) {
			$name = explode('=', (string)$variable, 2)[0];
			if (preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,63}$/D', $name)) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * Check the parts of a dial string. Everything that is accepted here
	 * goes into a string that FreeSWITCH executes, so each part has a narrow
	 * set of characters: nothing that could start another dial string
	 * (, | :_:), a channel variable or an option block.
	 *
	 * @param array $parts    The parts to check; values of the right type
	 * @param array $existing Variable names the bridge already has, which stay allowed
	 *
	 * @return array Part name => message
	 */
	private function check(array $parts, array $existing): array {
		$errors = [];
		$action = $parts['bridge_action'];
		$number = (string)$parts['destination_number'];

		//the actions enabled in the "bridge > action" setting
		$setting = $this->settings->get('bridge', 'action', self::actions);
		$actions = array_values(array_intersect(self::actions, is_array($setting) ? $setting : []));
		if (!is_string($action) || !in_array($action, $actions, true)) {
			return ['bridge_action' => 'Must be one of: ' . implode(', ', $actions) . '.'];
		}

		//parts that the action does not use
		if ($action !== 'profile' && (string)$parts['bridge_profile'] !== '') {
			$errors['bridge_profile'] = "Only used with the 'profile' action.";
		}
		if ($action !== 'gateway' && !empty($parts['bridge_gateways'])) {
			$errors['bridge_gateways'] = "Only used with the 'gateway' action.";
		}
		if ($action !== 'gateway' && $action !== 'profile' && !empty($parts['bridge_variables'])) {
			$errors['bridge_variables'] = "Only used with the 'gateway' and 'profile' actions.";
		}

		//the destination number
		$domain = preg_quote($this->domain_name, '#');
		if ($number === '') {
			$errors['destination_number'] = 'Required.';
		}
		elseif ($action === 'user') {
			//an extension, optionally with this domain
			if (!preg_match('#^[A-Za-z0-9_.*+-]{1,64}(@' . $domain . ')?$#D', $number) || strpos($number, '..') !== false) {
				$errors['destination_number'] = "Must be an extension, optionally followed by '@" . $this->domain_name . "'.";
			}
		}
		elseif ($action === 'loopback') {
			//a number, optionally with this domain as the dialplan context
			if (!preg_match('#^[0-9*+]{1,32}(/' . $domain . ')?$#D', $number)) {
				$errors['destination_number'] = "Must be a number of digits, * and +, optionally followed by '/" . $this->domain_name . "'.";
			}
		}
		elseif ($action === 'gateway') {
			//a number; $1 stands for the number an outbound route captured
			if (!preg_match('/^(?=.)[0-9*+]{0,32}(\$1)?$/D', $number)) {
				$errors['destination_number'] = 'Must be a number of digits, * and +, optionally ending in $1.';
			}
		}
		else {
			//a number or user, optionally at a host
			if (!preg_match('/^(?=[^@])[A-Za-z0-9_.*+-]{0,64}(\$1)?(@[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?(:[0-9]{1,5})?)?$/D', $number) || strpos($number, '..') !== false) {
				$errors['destination_number'] = "Must be a number or user name, optionally ending in \$1 and followed by '@host' or '@host:port'.";
			}
		}

		//gateways: enabled, and in this domain unless the user may use any gateway as in the GUI
		if ($action === 'gateway') {
			$gateways = $parts['bridge_gateways'];
			if (empty($gateways) || count($gateways) > 3 || count(array_unique($gateways)) !== count($gateways)) {
				$errors['bridge_gateways'] = 'Must be a list of one to three different gateway UUIDs.';
			}
			else {
				foreach ($gateways as $i => $gateway_uuid) {
					$sql = "select count(*) from v_gateways where gateway_uuid = :gateway_uuid and enabled = true ";
					$parameters = ['gateway_uuid' => $gateway_uuid];
					if (!permission_exists('outbound_route_any_gateway')) {
						$sql .= "and domain_uuid = :domain_uuid ";
						$parameters['domain_uuid'] = $this->domain_uuid;
					}
					if (!preg_match('/^' . self::uuid_pattern . '$/D', $gateway_uuid) || (int)$this->database->select($sql, $parameters, 'column') === 0) {
						$errors["bridge_gateways[$i]"] = 'No enabled gateway with this uuid in this domain.';
					}
				}
			}
		}

		//profile: an enabled SIP profile
		if ($action === 'profile') {
			$profile = (string)$parts['bridge_profile'];
			$sql = "select count(*) from v_sip_profiles where sip_profile_name = :sip_profile_name and sip_profile_enabled = true ";
			if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $profile) || $profile === 'gateway' || (int)$this->database->select($sql, ['sip_profile_name' => $profile], 'column') === 0) {
				$errors['bridge_profile'] = 'Required. Must be the name of an enabled SIP profile.';
			}
		}

		//variables: the names the page offers, with plain values
		if (($action === 'gateway' || $action === 'profile') && !empty($parts['bridge_variables'])) {
			$names = array_merge($this->variable_names(), $existing);
			foreach ($parts['bridge_variables'] as $name => $value) {
				if (!in_array((string)$name, $names, true) || !preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,63}$/D', (string)$name)) {
					$errors["bridge_variables.$name"] = "Not a variable from the 'bridge > variable' setting" . (empty($names) ? ' (the setting has no enabled variables).' : ': ' . implode(', ', $names) . '.');
				}
				elseif (!is_string($value) || !preg_match('/^[A-Za-z0-9_.+@-]{1,255}$/D', $value)) {
					$errors["bridge_variables.$name"] = 'May only contain letters, digits and _ . + @ -';
				}
			}
		}

		return $errors;
	}

	/**
	 * Validate the request body.
	 *
	 * @param array|null $before The stored row on an update
	 *
	 * @return array [fields to save, dial string or null when it does not change]
	 */
	private function input(?array $before): array {
		$body = $this->request->body;
		$has_gateways = array_key_exists('bridge_gateways', $body);
		$gateways_body = $body['bridge_gateways'] ?? null;
		$has_variables = array_key_exists('bridge_variables', $body);
		$variables_body = $body['bridge_variables'] ?? null;
		unset($body['bridge_gateways'], $body['bridge_variables']);

		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);
		if (array_key_exists('bridge_enabled', $input) && $input['bridge_enabled'] === '') {
			$errors['bridge_enabled'] = 'Must be true or false.';
		}

		//the name is shown in destination lists
		if (isset($input['bridge_name']) && preg_match('/[<>"&`$]/', $input['bridge_name'])) {
			$errors['bridge_name'] = 'May not contain < > " & ` or $.';
		}

		//the parts that were sent
		$sent = [];
		foreach (['bridge_action', 'bridge_profile', 'destination_number'] as $name) {
			if (array_key_exists($name, $input)) {
				$sent[$name] = $input[$name] === '' ? null : $input[$name];
				unset($input[$name]);
			}
		}
		if ($has_gateways) {
			if ($gateways_body === null) {
				$gateways_body = [];
			}
			if (!is_array($gateways_body) || !array_is_list($gateways_body) || count(array_filter($gateways_body, 'is_string')) !== count($gateways_body)) {
				$errors['bridge_gateways'] = 'Must be a list of one to three different gateway UUIDs.';
			}
			else {
				$sent['bridge_gateways'] = array_map('strtolower', $gateways_body);
			}
		}
		if ($has_variables) {
			if ($variables_body === null) {
				$variables_body = [];
			}
			if (!is_array($variables_body) || (array_is_list($variables_body) && !empty($variables_body))) {
				$errors['bridge_variables'] = 'Must be an object of variable name and value.';
			}
			else {
				//a variable with an empty value is left out, as on the page
				$sent['bridge_variables'] = [];
				foreach ($variables_body as $name => $value) {
					if ($value === null || $value === '') {
						continue;
					}
					$sent['bridge_variables'][(string)$name] = is_int($value) ? (string)$value : $value;
				}
			}
		}
		$structured = $has_gateways || $has_variables || !empty($sent);

		$plain = null;
		if (array_key_exists('bridge_destination', $input)) {
			$plain = $input['bridge_destination'];
			unset($input['bridge_destination']);
			if ($structured) {
				$errors['bridge_destination'] = "Send 'bridge_destination' or the parts (bridge_action, bridge_gateways, bridge_profile, destination_number, bridge_variables), not both.";
			}
			elseif ($plain === '') {
				$errors['bridge_destination'] = 'Cannot be empty.';
			}
		}
		$this->stop_on_errors($errors);

		//what the bridge has now
		$current = $before !== null ? $this->parse((string)$before['bridge_destination']) : null;
		$existing = $current !== null ? array_keys($current['bridge_variables']) : [];

		$destination = null;
		if ($plain !== null) {
			//a whole dial string: take it apart, check the parts, build it again
			$parts = $this->parse($plain);
			if ($parts === null) {
				$errors['bridge_destination'] = "Must be one of: 'user/<extension>', 'loopback/<number>', 'sofia/gateway/<gateway uuid>/<number>' (up to three, separated by commas, with the same number) or 'sofia/<profile>/<number>'; the last two may start with '{name=value,...}'.";
			}
			else {
				$part_errors = $this->check($parts, $existing);
				if (!empty($part_errors)) {
					$messages = [];
					foreach ($part_errors as $name => $message) {
						$messages[] = $name . ': ' . $message;
					}
					$errors['bridge_destination'] = implode(' ', $messages);
				}
				else {
					$destination = $this->build($parts);
				}
			}
		}
		elseif ($structured) {
			//parts: start from the stored ones unless the action changes
			$parts = ['bridge_action' => null, 'bridge_profile' => null, 'bridge_gateways' => [], 'destination_number' => null, 'bridge_variables' => []];
			if ($current !== null && (!isset($sent['bridge_action']) || $sent['bridge_action'] === $current['bridge_action'])) {
				$parts = $current;
			}
			$parts = array_merge($parts, $sent);
			if ($parts['bridge_action'] === null) {
				$errors['bridge_action'] = 'Required. Must be one of: ' . implode(', ', self::actions) . '.';
			}
			else {
				$errors = $this->check($parts, $existing);
				if (empty($errors)) {
					$destination = $this->build($parts);
				}
			}
		}

		$this->stop_on_errors($errors);
		return [$input, $destination];
	}

}

?>
