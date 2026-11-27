<?php

/**
 * /v1/ivr_menus
 *
 * An IVR menu is an auto attendant: an extension number that plays a greeting
 * and sends the caller on according to the digits they press.
 *
 *   POST /v1/ivr_menus
 *   {"ivr_menu_name": "Main Menu", "ivr_menu_extension": "500",
 *    "ivr_menu_greet_long": "main_greeting.wav",
 *    "options": [{"ivr_menu_option_digits": "1", "action": "transfer:101 XML <domain>"},
 *                {"ivr_menu_option_digits": "2", "action": "transfer:6000 XML <domain>"}]}
 *
 * Follows app/ivr_menus/ivr_menu_edit.php, including the dialplan it creates
 * for the menu's number and the caches it clears. Creating a greeting with
 * text to speech, uploading recordings, copying a menu, moving a menu to
 * another domain (ivr_menu_domain) and option digits that are regular
 * expressions are not handled.
 */
class api_ivr_menus extends api_resource {

	const app_name = 'ivr_menus';
	const app_uuid = 'a5788e9b-58bc-bd1b-df59-fff5d51253ab';

	const max_options = 100;

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'ivr_menu_name' => ['string', null],
		'ivr_menu_extension' => ['string', null],
		'ivr_menu_parent_uuid' => ['string', null],
		'ivr_menu_greet_long' => ['string', null],
		'ivr_menu_greet_short' => ['string', null],
		'ivr_menu_invalid_sound' => ['string', null],
		'ivr_menu_exit_sound' => ['string', null],
		'ivr_menu_pin_number' => ['string', null],
		'ivr_menu_confirm_macro' => ['string', null],
		'ivr_menu_confirm_key' => ['string', null],
		'ivr_menu_tts_engine' => ['string', null],
		'ivr_menu_tts_voice' => ['string', null],
		'ivr_menu_confirm_attempts' => ['integer', null],
		'ivr_menu_timeout' => ['integer', null],
		'ivr_menu_inter_digit_timeout' => ['integer', null],
		'ivr_menu_max_failures' => ['integer', null],
		'ivr_menu_max_timeouts' => ['integer', null],
		'ivr_menu_digit_len' => ['integer', null],
		'ivr_menu_direct_dial' => ['boolean', null],
		'ivr_menu_ringback' => ['string', null],
		'ivr_menu_cid_prefix' => ['string', null],
		'ivr_menu_context' => ['string', 'ivr_menu_context'],
		'ivr_menu_enabled' => ['boolean', null],
		'ivr_menu_description' => ['string', null],
	];

	const read_only = [
		'ivr_menu_uuid', 'domain_uuid', 'dialplan_uuid',
		'ivr_menu_language', 'ivr_menu_dialect', 'ivr_menu_voice',
		'ivr_menu_exit_app', 'ivr_menu_exit_data',
		'insert_date', 'update_date',
	];

	const option_fields = [
		'ivr_menu_option_digits' => ['string', null],
		'ivr_menu_option_order' => ['integer', null],
		'ivr_menu_option_description' => ['string', null],
		'ivr_menu_option_enabled' => ['boolean', null],
	];

	const option_read_only = ['ivr_menu_option_uuid', 'ivr_menu_option_action', 'ivr_menu_option_param'];

	//minimum value of each number field, as on the GUI form
	const minimums = [
		'ivr_menu_confirm_attempts' => 1,
		'ivr_menu_timeout' => 1,
		'ivr_menu_inter_digit_timeout' => 1,
		'ivr_menu_max_failures' => 0,
		'ivr_menu_max_timeouts' => 0,
		'ivr_menu_digit_len' => 1,
	];

	private $validator;

	/**
	 * GET /v1/ivr_menus?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('ivr_menu_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(ivr_menu_name) like :search or ivr_menu_extension like :search or lower(ivr_menu_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_ivr_menus " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_ivr_menus " . $where;
		$sql .= "order by ivr_menu_extension asc, ivr_menu_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row = $this->present($row);
		}

		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/ivr_menus/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('ivr_menu_view');
		api_response::data($this->present($this->find($id)));
	}

	/**
	 * POST /v1/ivr_menus
	 */
	public function create(): void {
		$this->require_permission('ivr_menu_add');
		[$input, $options] = $this->input(null);

		$errors = [];
		foreach (['ivr_menu_name', 'ivr_menu_extension'] as $name) {
			if (!isset($input[$name]) || $input[$name] === '') {
				$errors[$name] = 'Required.';
			}
		}
		$this->stop_on_errors($errors);

		//enforce the domain's ivr menu limit
		$limit = $this->settings->get('limit', 'ivr_menus', null);
		if ($limit !== null && $limit !== '') {
			$sql = "select count(*) from v_ivr_menus where domain_uuid = :domain_uuid ";
			if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid], 'column') >= (int)$limit) {
				throw new api_exception(409, 'limit_reached', 'The domain has reached its limit of ' . (int)$limit . ' IVR menus.');
			}
		}
		$this->check_unique($input['ivr_menu_extension'], null);

		//the ringback the form starts with
		if (!array_key_exists('ivr_menu_ringback', $input)) {
			$ringback = (string)$this->settings->get('ivr_menu', 'default_ringback', 'local_stream://default');
			$input['ivr_menu_ringback'] = ($ringback !== '' && $this->ringbacks()->valid($ringback)) ? $ringback : '';
		}

		//build the record with the defaults of the GUI form
		$record = $input + [
			'ivr_menu_language' => '',
			'ivr_menu_dialect' => 'us',
			'ivr_menu_voice' => 'callie',
			'ivr_menu_tts_engine' => 'flite',
			'ivr_menu_tts_voice' => 'rms',
			'ivr_menu_confirm_attempts' => $this->setting_number('confirm_attempts', '1'),
			'ivr_menu_timeout' => '3000',
			'ivr_menu_inter_digit_timeout' => $this->setting_number('inter_digit_timeout', '2000'),
			'ivr_menu_max_failures' => $this->setting_number('max_failures', '1'),
			'ivr_menu_max_timeouts' => $this->setting_number('max_timeouts', '1'),
			'ivr_menu_digit_len' => '5',
			'ivr_menu_direct_dial' => 'false',
			'ivr_menu_cid_prefix' => '',
			'ivr_menu_exit_app' => '',
			'ivr_menu_exit_data' => '',
			'ivr_menu_context' => $this->domain_name,
			'ivr_menu_enabled' => 'true',
			'ivr_menu_description' => '',
		];
		$record['ivr_menu_uuid'] = uuid();
		$record['domain_uuid'] = $this->domain_uuid;
		$record['dialplan_uuid'] = uuid();

		$this->store($record, $options ?? [], $record);
		api_response::data($this->present($this->find($record['ivr_menu_uuid'])), 201);
	}

	/**
	 * PUT or PATCH /v1/ivr_menus/<uuid>
	 * Only the fields that are sent are changed. If "options" is sent it
	 * replaces all of the menu's options.
	 */
	public function update(string $id): void {
		$this->require_permission('ivr_menu_edit');
		$before = $this->find($id, true);
		[$input, $options] = $this->input($before);
		if (empty($input) && $options === null) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		foreach (['ivr_menu_name', 'ivr_menu_extension', 'ivr_menu_context'] as $name) {
			if (array_key_exists($name, $input) && $input[$name] === '') {
				$errors[$name] = 'Cannot be empty.';
			}
		}
		$this->stop_on_errors($errors);
		if (isset($input['ivr_menu_extension']) && $input['ivr_menu_extension'] !== $before['ivr_menu_extension']) {
			$this->check_unique($input['ivr_menu_extension'], $id);
		}

		//the fields that are saved
		$record = $input;
		$record['ivr_menu_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		$record['dialplan_uuid'] = is_uuid($before['dialplan_uuid']) ? $before['dialplan_uuid'] : uuid();

		//the dialplan is rebuilt from the whole record
		$whole = $record + [
			'ivr_menu_name' => (string)$before['ivr_menu_name'],
			'ivr_menu_extension' => (string)$before['ivr_menu_extension'],
			'ivr_menu_language' => (string)$before['ivr_menu_language'],
			'ivr_menu_dialect' => (string)$before['ivr_menu_dialect'],
			'ivr_menu_voice' => (string)$before['ivr_menu_voice'],
			'ivr_menu_ringback' => (string)$before['ivr_menu_ringback'],
			'ivr_menu_cid_prefix' => (string)$before['ivr_menu_cid_prefix'],
			'ivr_menu_exit_app' => (string)$before['ivr_menu_exit_app'],
			'ivr_menu_exit_data' => (string)$before['ivr_menu_exit_data'],
			'ivr_menu_context' => !empty($before['ivr_menu_context']) ? $before['ivr_menu_context'] : $this->domain_name,
			'ivr_menu_enabled' => $before['ivr_menu_enabled'] ? 'true' : 'false',
			'ivr_menu_description' => (string)$before['ivr_menu_description'],
		];
		$record['ivr_menu_context'] = $whole['ivr_menu_context'];

		//replace the options
		if ($options !== null) {
			$this->require_permission('ivr_menu_option_delete');
			if (!empty($options)) {
				$this->require_permission('ivr_menu_option_add');
			}
			$array = ['ivr_menu_options' => [['ivr_menu_uuid' => $id, 'domain_uuid' => $this->domain_uuid]]];
			$this->delete_rows($array, [], self::app_name, self::app_uuid);
		}

		$this->store($record, $options ?? [], $whole);

		//the old context and the old parent menus also have to be read again
		if ($before['ivr_menu_context'] !== $whole['ivr_menu_context']) {
			$this->clear_cache($id, $before['ivr_menu_context'], null);
		}
		if (array_key_exists('ivr_menu_parent_uuid', $input) && is_uuid($before['ivr_menu_parent_uuid']) && $before['ivr_menu_parent_uuid'] !== $input['ivr_menu_parent_uuid']) {
			$this->clear_cache($id, $whole['ivr_menu_context'], $before['ivr_menu_parent_uuid']);
		}

		api_response::data($this->present($this->find($id)));
	}

	/**
	 * DELETE /v1/ivr_menus/<uuid>
	 * Removes the menu with its options and dialplan.
	 */
	public function delete(string $id): void {
		$this->require_permission('ivr_menu_delete');
		$row = $this->find($id, true);

		$array = [];
		$array['ivr_menus'][0]['ivr_menu_uuid'] = $id;
		$array['ivr_menus'][0]['domain_uuid'] = $this->domain_uuid;
		$array['ivr_menu_options'][0]['ivr_menu_uuid'] = $id;
		$array['ivr_menu_options'][0]['domain_uuid'] = $this->domain_uuid;
		$temporary = ['ivr_menu_option_delete'];
		if (is_uuid($row['dialplan_uuid'])) {
			$array['dialplans'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplans'][0]['domain_uuid'] = $this->domain_uuid;
			$temporary[] = 'dialplan_delete';
		}
		$this->delete_rows($array, $temporary, self::app_name, self::app_uuid);

		$sql = "select count(*) from v_ivr_menus where ivr_menu_uuid = :ivr_menu_uuid ";
		if ((int)$this->database->select($sql, ['ivr_menu_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The IVR menu could not be deleted.');
		}

		$this->clear_cache($id, $row['ivr_menu_context'], is_uuid($row['ivr_menu_parent_uuid']) ? $row['ivr_menu_parent_uuid'] : null);
		api_response::send(204);
	}

	/**
	 * Save the menu with its options and dialplan, then make FreeSWITCH read
	 * the dialplan and the menu again.
	 *
	 * @param array $record  The fields to save
	 * @param array $options The options to add
	 * @param array $whole   The record with every field the dialplan is built from
	 */
	private function store(array $record, array $options, array $whole): void {
		//options
		if (!empty($options)) {
			$this->require_permission('ivr_menu_option_add');
			foreach ($options as $option) {
				$option['ivr_menu_option_uuid'] = uuid();
				$option['ivr_menu_uuid'] = $record['ivr_menu_uuid'];
				$option['domain_uuid'] = $this->domain_uuid;
				$record['ivr_menu_options'][] = $option;
			}
		}

		//dialplan
		$ringback = (string)$whole['ivr_menu_ringback'];
		$xml = "<extension name=\"" . $this->xml($whole['ivr_menu_name']) . "\" continue=\"false\" uuid=\"" . $this->xml($record['dialplan_uuid']) . "\">\n";
		$xml .= "	<condition field=\"destination_number\" expression=\"^" . $this->xml($whole['ivr_menu_extension']) . "\$\">\n";
		$xml .= "		<action application=\"ring_ready\" data=\"\"/>\n";
		if ($this->settings->get('ivr_menu', 'answer', false)) {
			$xml .= "		<action application=\"answer\" data=\"\"/>\n";
		}
		$xml .= "		<action application=\"sleep\" data=\"1000\"/>\n";
		$xml .= "		<action application=\"set\" data=\"hangup_after_bridge=true\"/>\n";
		if ($ringback !== '') {
			//the ringback keeps its ${variable}, it was checked against the list of ringbacks
			$xml .= "		<action application=\"set\" data=\"ringback=" . htmlspecialchars($ringback, ENT_QUOTES | ENT_XML1) . "\"/>\n";
		}
		if (!empty($whole['ivr_menu_language'])) {
			$xml .= "		<action application=\"set\" data=\"sound_prefix=\$\${sounds_dir}/" . $this->xml($whole['ivr_menu_language']) . "/" . $this->xml($whole['ivr_menu_dialect']) . "/" . $this->xml($whole['ivr_menu_voice']) . "\" inline=\"true\"/>\n";
			$xml .= "		<action application=\"set\" data=\"default_language=" . $this->xml($whole['ivr_menu_language']) . "\" inline=\"true\"/>\n";
			$xml .= "		<action application=\"set\" data=\"default_dialect=" . $this->xml($whole['ivr_menu_dialect']) . "\" inline=\"true\"/>\n";
			$xml .= "		<action application=\"set\" data=\"default_voice=" . $this->xml($whole['ivr_menu_voice']) . "\" inline=\"true\"/>\n";
		}
		if ($ringback !== '') {
			$xml .= "		<action application=\"set\" data=\"transfer_ringback=" . htmlspecialchars($ringback, ENT_QUOTES | ENT_XML1) . "\"/>\n";
		}
		$xml .= "		<action application=\"set\" data=\"ivr_menu_uuid=" . $this->xml($record['ivr_menu_uuid']) . "\"/>\n";
		if ($this->settings->get('ivr_menu', 'application', '') === 'lua') {
			$xml .= "		<action application=\"lua\" data=\"ivr_menu.lua\"/>\n";
		}
		else {
			if (!empty($whole['ivr_menu_cid_prefix'])) {
				$xml .= "		<action application=\"set\" data=\"caller_id_name=" . $this->xml($whole['ivr_menu_cid_prefix']) . "#\${caller_id_name}\"/>\n";
				$xml .= "		<action application=\"set\" data=\"effective_caller_id_name=\${caller_id_name}\"/>\n";
			}
			$xml .= "		<action application=\"ivr\" data=\"" . $this->xml($record['ivr_menu_uuid']) . "\"/>\n";
		}
		if (!empty($whole['ivr_menu_exit_app'])) {
			$xml .= "		<action application=\"" . $this->xml($whole['ivr_menu_exit_app']) . "\" data=\"" . $this->xml($whole['ivr_menu_exit_data']) . "\"/>\n";
		}
		$xml .= "	</condition>\n";
		$xml .= "</extension>\n";

		$dialplan = [
			'domain_uuid' => $this->domain_uuid,
			'dialplan_uuid' => $record['dialplan_uuid'],
			'dialplan_name' => $whole['ivr_menu_name'],
			'dialplan_number' => $whole['ivr_menu_extension'],
			'dialplan_context' => $whole['ivr_menu_context'],
			'dialplan_continue' => 'false',
			'dialplan_xml' => $xml,
			'dialplan_order' => '101',
			'dialplan_enabled' => $whole['ivr_menu_enabled'],
			'dialplan_description' => $whole['ivr_menu_description'],
			'app_uuid' => self::app_uuid,
		];

		//save, with temporary permissions for the dialplan as the GUI does
		$permissions = permissions::new();
		$permissions->add('dialplan_add', 'temp');
		$permissions->add('dialplan_edit', 'temp');
		try {
			$this->save(['ivr_menus' => [$record], 'dialplans' => [$dialplan]], self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete('dialplan_add', 'temp');
			$permissions->delete('dialplan_edit', 'temp');
		}

		$parent_uuid = array_key_exists('ivr_menu_parent_uuid', $record) ? $record['ivr_menu_parent_uuid'] : $this->parent_of($record['ivr_menu_uuid']);
		$this->clear_cache($record['ivr_menu_uuid'], $whole['ivr_menu_context'], is_uuid($parent_uuid) ? $parent_uuid : null);
	}

	/**
	 * Clear the dialplan cache of the context and the configuration cache of
	 * the menu and of every menu above it, which include it as a sub menu.
	 */
	private function clear_cache(string $ivr_menu_uuid, ?string $context, ?string $parent_uuid): void {
		$cache = new cache($this->settings);
		$cache->delete('dialplan:' . $this->domain_name);
		if (!empty($context) && $context !== $this->domain_name) {
			$cache->delete('dialplan:' . $context);
		}
		$cache->delete('configuration:ivr.conf:' . $ivr_menu_uuid);

		//walk up the parent menus
		$seen = [$ivr_menu_uuid => true];
		while (is_uuid($parent_uuid) && !isset($seen[$parent_uuid]) && count($seen) < 50) {
			$seen[$parent_uuid] = true;
			$cache->delete('configuration:ivr.conf:' . $parent_uuid);
			$parent_uuid = $this->parent_of($parent_uuid);
		}
	}

	private function parent_of(string $ivr_menu_uuid): ?string {
		$sql = "select ivr_menu_parent_uuid from v_ivr_menus ";
		$sql .= "where domain_uuid = :domain_uuid and ivr_menu_uuid = :ivr_menu_uuid ";
		$parent_uuid = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'ivr_menu_uuid' => $ivr_menu_uuid], 'column');
		return is_uuid($parent_uuid) ? $parent_uuid : null;
	}

	/**
	 * Escape a value for a dialplan XML attribute. The same as xml::sanitize()
	 * and also escapes quotes, which xml::sanitize() leaves as they are.
	 */
	private function xml($value): string {
		return htmlspecialchars(preg_replace('/\$\{[^}]+\}/', '', (string)$value), ENT_QUOTES | ENT_XML1);
	}

	private function setting_number(string $name, string $default): string {
		$value = $this->settings->get('ivr_menu', $name, '');
		return (is_scalar($value) && preg_match('/^\d{1,9}$/', (string)$value) && (int)$value > 0) ? (string)$value : $default;
	}

	private function settings_array(): array {
		return ['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid];
	}

	private function ringbacks(): ringbacks {
		return new ringbacks($this->settings_array());
	}

	/**
	 * The select columns. The PIN is only given to users who may edit menus.
	 */
	private function columns(bool $all = false): string {
		$columns = array_merge(self::read_only, array_keys(self::fields));
		if (!$all && !permission_exists('ivr_menu_edit')) {
			$columns = array_values(array_diff($columns, ['ivr_menu_pin_number']));
		}
		return implode(', ', $columns);
	}

	private function find(string $id, bool $all = false): array {
		$sql = "select " . $this->columns($all) . " from v_ivr_menus ";
		$sql .= "where domain_uuid = :domain_uuid and ivr_menu_uuid = :ivr_menu_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'ivr_menu_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'IVR menu not found.');
		}
		return $row;
	}

	/**
	 * Add the client form of the language and exit action, and the options.
	 */
	private function present(array $row): array {
		$row['language'] = !empty($row['ivr_menu_language']) ? $row['ivr_menu_language'] . '/' . $row['ivr_menu_dialect'] . '/' . $row['ivr_menu_voice'] : null;
		$row['exit_action'] = !empty($row['ivr_menu_exit_app']) ? $row['ivr_menu_exit_app'] . ':' . $row['ivr_menu_exit_data'] : null;
		$row['options'] = $this->options($row['ivr_menu_uuid']);
		return $row;
	}

	private function options(string $ivr_menu_uuid): array {
		$sql = "select ivr_menu_option_uuid, ivr_menu_option_digits, ivr_menu_option_action, ivr_menu_option_param, ";
		$sql .= "ivr_menu_option_order, ivr_menu_option_description, ivr_menu_option_enabled from v_ivr_menu_options ";
		$sql .= "where domain_uuid = :domain_uuid and ivr_menu_uuid = :ivr_menu_uuid ";
		$sql .= "order by natural_sort(ivr_menu_option_digits::text) asc, ivr_menu_option_order asc ";
		$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'ivr_menu_uuid' => $ivr_menu_uuid], 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$action = (string)$row['ivr_menu_option_action'];
			$param = (string)$row['ivr_menu_option_param'];
			if ($action === '') {
				$row['action'] = null;
			}
			elseif ($action === 'menu-exec-app') {
				//"transfer 101 XML <domain>" is given as "transfer:101 XML <domain>"
				$parts = explode(' ', $param, 2);
				$row['action'] = $parts[0] . ':' . ($parts[1] ?? '');
			}
			else {
				$row['action'] = $param === '' ? $action : $action . ':' . $param;
			}
		}
		return $rows;
	}

	/**
	 * The number must not be used by an extension, a ring group, a call flow
	 * or another IVR menu in the domain.
	 */
	private function check_unique(string $number, ?string $exclude_uuid): void {
		$parameters = ['domain_uuid' => $this->domain_uuid, 'number' => $number];
		$sql = "select ";
		$sql .= "(select count(*) from v_extensions where domain_uuid = :domain_uuid and (extension = :number or number_alias = :number)) + ";
		$sql .= "(select count(*) from v_ring_groups where domain_uuid = :domain_uuid and ring_group_extension = :number) + ";
		$sql .= "(select count(*) from v_call_flows where domain_uuid = :domain_uuid and (call_flow_extension = :number or call_flow_feature_code = :number)) + ";
		$sql .= "(select count(*) from v_ivr_menus where domain_uuid = :domain_uuid and ivr_menu_extension = :number";
		if ($exclude_uuid !== null) {
			$sql .= " and ivr_menu_uuid <> :ivr_menu_uuid";
			$parameters['ivr_menu_uuid'] = $exclude_uuid;
		}
		$sql .= ") ";
		if ((int)$this->database->select($sql, $parameters, 'column') !== 0) {
			throw new api_exception(409, 'conflict', "The number '$number' is already in use.");
		}
	}

	/**
	 * Check a greeting or sound against what the GUI offers: a recording of
	 * the domain, a phrase of the domain or, for the invalid and exit sounds,
	 * a sound file. Users with ivr_menu_audio_edit may also set other values,
	 * such as "say:Welcome" or a sound file as greeting, within a safe set of
	 * characters.
	 *
	 * @return string|null The error message, null when the value is accepted
	 */
	private function check_sound(string $value, bool $sound_files, ?string $current): ?string {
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
		if ($sound_files) {
			$file = new file($this->settings_array());
			if (in_array($value, $file->sounds(), true)) {
				return null;
			}
		}

		//anything else
		if (permission_exists('ivr_menu_audio_edit')) {
			if (preg_match('/^[A-Za-z0-9 _\-.,:;\/%()=+@!?\'*#]+$/', $value) && strpos($value, '..') === false) {
				return null;
			}
			return "May only contain letters, digits, spaces and _ - . , : ; / % ( ) = + @ ! ? ' * #, and not '..'.";
		}
		return 'Must be a recording' . ($sound_files ? ', phrase or sound file' : ' or phrase') . " that exists in this domain. Other values require the 'ivr_menu_audio_edit' permission.";
	}

	/**
	 * Convert the action of an option from the client form to the action and
	 * param the GUI stores, and check that it is a destination the GUI offers.
	 *
	 *   "101"                         menu-exec-app   transfer 101 XML <context>
	 *   "transfer:101 XML <domain>"   menu-exec-app   transfer 101 XML <domain>
	 *   "menu-sub:<ivr menu uuid>"    menu-sub        <ivr menu uuid>
	 *   "menu-top", "menu-back", "menu-exit"
	 *
	 * @return array|string [action, param], or the error message
	 */
	private function option_action($value, string $context) {
		if (is_int($value)) {
			$value = (string)$value;
		}
		if (!is_string($value) || $value === '' || strlen($value) > 255 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
			return 'Required. Must be a string of at most 255 characters.';
		}
		if (preg_match('/^\d+$/', $value)) {
			//a number alone is a transfer to that number, as in the GUI
			$action = 'menu-exec-app';
			$param = 'transfer ' . $value . ' XML ' . $context;
		}
		elseif (preg_match('/^(menu-top|menu-back|menu-exit):?$/', $value, $matches)) {
			$action = $matches[1];
			$param = '';
		}
		elseif (strpos($value, ':') === false) {
			return "Must be a number, 'app:data' such as 'transfer:101 XML " . $this->domain_name . "', 'menu-sub:<uuid>', 'menu-top', 'menu-back' or 'menu-exit'.";
		}
		else {
			[$app, $data] = explode(':', $value, 2);
			if (strpos($app, 'menu-') === 0) {
				$action = $app;
				$param = $data;
			}
			else {
				$action = 'menu-exec-app';
				$param = trim($app . ' ' . $data);
			}
		}

		if ($this->validator === null) {
			$this->validator = new destinations($this->settings_array());
		}
		if (!$this->validator->valid($action . ':' . $param, 'ivr')) {
			return 'Not a destination this user may route calls to in this domain.';
		}
		return [$action, $param];
	}

	/**
	 * Validate the request body.
	 *
	 * @param array|null $before The stored menu on update, null on create
	 *
	 * @return array [fields to save, options or null when "options" was not sent]
	 */
	private function input(?array $before): array {
		$body = $this->request->body;
		$special = [];
		foreach (['options', 'exit_action', 'language'] as $name) {
			if (array_key_exists($name, $body)) {
				$special[$name] = $body[$name];
				unset($body[$name]);
			}
		}

		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);

		//name and number
		if (isset($input['ivr_menu_extension']) && $input['ivr_menu_extension'] !== '' && !preg_match('/^\d{1,20}$/', $input['ivr_menu_extension'])) {
			$errors['ivr_menu_extension'] = 'May only contain digits.';
		}
		if (isset($input['ivr_menu_context']) && !preg_match('/^[A-Za-z0-9._\-]+$/', $input['ivr_menu_context'])) {
			$errors['ivr_menu_context'] = 'Cannot be empty. May only contain letters, digits, dot, dash and underscore.';
		}
		$context = !empty($input['ivr_menu_context']) ? $input['ivr_menu_context'] : (!empty($before['ivr_menu_context']) ? $before['ivr_menu_context'] : $this->domain_name);

		//numbers and switches cannot be cleared
		foreach (self::minimums as $name => $minimum) {
			if (isset($input[$name]) && !isset($errors[$name]) && ($input[$name] === '' || (int)$input[$name] < $minimum)) {
				$errors[$name] = 'Must be a whole number of at least ' . $minimum . '.';
			}
		}
		foreach (['ivr_menu_direct_dial', 'ivr_menu_enabled'] as $name) {
			if (isset($input[$name]) && $input[$name] === '') {
				$errors[$name] = 'Must be true or false.';
			}
		}

		//other text that FreeSWITCH reads from the menu
		if (isset($input['ivr_menu_pin_number']) && !preg_match('/^\d*$/', $input['ivr_menu_pin_number'])) {
			$errors['ivr_menu_pin_number'] = 'May only contain digits.';
		}
		if (isset($input['ivr_menu_confirm_key']) && !preg_match('/^[0-9*#]?$/', $input['ivr_menu_confirm_key'])) {
			$errors['ivr_menu_confirm_key'] = 'Must be one digit, * or #.';
		}
		foreach (['ivr_menu_confirm_macro', 'ivr_menu_tts_engine', 'ivr_menu_tts_voice'] as $name) {
			if (isset($input[$name]) && !preg_match('/^[A-Za-z0-9_.\-]*$/', $input[$name])) {
				$errors[$name] = 'May only contain letters, digits, dot, dash and underscore.';
			}
		}

		//parent menu
		if (isset($input['ivr_menu_parent_uuid']) && $input['ivr_menu_parent_uuid'] !== '') {
			$parent_uuid = $input['ivr_menu_parent_uuid'];
			$sql = "select count(*) from v_ivr_menus where domain_uuid = :domain_uuid and ivr_menu_uuid = :ivr_menu_uuid ";
			if (!is_uuid($parent_uuid) || (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'ivr_menu_uuid' => $parent_uuid], 'column') === 0) {
				$errors['ivr_menu_parent_uuid'] = 'Not an IVR menu in this domain.';
			}
			elseif ($before !== null) {
				//not the menu itself or one of the menus below it
				$sql = "with recursive children as ( ";
				$sql .= "	select ivr_menu_uuid from v_ivr_menus ";
				$sql .= "	where domain_uuid = :domain_uuid and ivr_menu_parent_uuid = :ivr_menu_uuid ";
				$sql .= "	union ";
				$sql .= "	select child.ivr_menu_uuid from v_ivr_menus as child ";
				$sql .= "	join children c on child.ivr_menu_parent_uuid = c.ivr_menu_uuid ";
				$sql .= "	where child.domain_uuid = :domain_uuid ";
				$sql .= ") ";
				$sql .= "select count(*) from children where ivr_menu_uuid = :parent_uuid ";
				$parameters = ['domain_uuid' => $this->domain_uuid, 'ivr_menu_uuid' => $before['ivr_menu_uuid'], 'parent_uuid' => $parent_uuid];
				if ($parent_uuid === $before['ivr_menu_uuid'] || (int)$this->database->select($sql, $parameters, 'column') !== 0) {
					$errors['ivr_menu_parent_uuid'] = 'A menu cannot be below itself or below one of its own sub menus.';
				}
			}
		}

		//greetings and sounds
		foreach (['ivr_menu_greet_long' => false, 'ivr_menu_greet_short' => false, 'ivr_menu_invalid_sound' => true, 'ivr_menu_exit_sound' => true] as $name => $sound_files) {
			if (isset($input[$name]) && !isset($errors[$name])) {
				$error = $this->check_sound($input[$name], $sound_files, isset($before[$name]) ? (string)$before[$name] : null);
				if ($error !== null) {
					$errors[$name] = $error;
				}
			}
		}

		//ringback
		if (isset($input['ivr_menu_ringback']) && $input['ivr_menu_ringback'] !== '' && !isset($errors['ivr_menu_ringback'])) {
			if (!$this->ringbacks()->valid($input['ivr_menu_ringback'])) {
				$errors['ivr_menu_ringback'] = 'Not a ringback that exists, for example "${us-ring}" or "local_stream://default".';
			}
		}

		//language, as "language/dialect/voice" of an installed set of sounds
		if (array_key_exists('language', $special)) {
			$language = $special['language'];
			if ($language === null || $language === '') {
				//the values the GUI saves when no language is chosen
				$input['ivr_menu_language'] = '';
				$input['ivr_menu_dialect'] = 'us';
				$input['ivr_menu_voice'] = 'callie';
			}
			elseif (!is_string($language) || !preg_match('/^([a-z]{2})\/([a-z]{2})\/([A-Za-z0-9_\-]{1,64})$/', $language, $matches)) {
				$errors['language'] = "Must be in the form 'language/dialect/voice', for example 'en/us/callie'.";
			}
			else {
				$current = $before !== null ? $before['ivr_menu_language'] . '/' . $before['ivr_menu_dialect'] . '/' . $before['ivr_menu_voice'] : null;
				$sounds = rtrim((string)$this->settings->get('switch', 'sounds', ''), '/');
				if ($language !== $current && ($sounds === '' || !is_dir($sounds . '/' . $language))) {
					$errors['language'] = 'These sounds are not installed.';
				}
				else {
					$input['ivr_menu_language'] = $matches[1];
					$input['ivr_menu_dialect'] = $matches[2];
					$input['ivr_menu_voice'] = $matches[3];
				}
			}
		}

		//where the call goes when the caller leaves the menu
		if (array_key_exists('exit_action', $special)) {
			$exit_action = $special['exit_action'];
			if ($exit_action === null || $exit_action === '' || $exit_action === ':') {
				$input['ivr_menu_exit_app'] = '';
				$input['ivr_menu_exit_data'] = '';
			}
			elseif (!is_string($exit_action) || strpos($exit_action, ':') === false || strlen($exit_action) > 255 || preg_match('/[\x00-\x1f\x7f]/', $exit_action)) {
				$errors['exit_action'] = "Must be in the form 'app:data', for example 'transfer:101 XML " . $this->domain_name . "'.";
			}
			else {
				if ($this->validator === null) {
					$this->validator = new destinations($this->settings_array());
				}
				if (!$this->validator->valid($exit_action)) {
					$errors['exit_action'] = 'Not a destination this user may route calls to in this domain.';
				}
				else {
					[$app, $data] = explode(':', $exit_action, 2);
					$input['ivr_menu_exit_app'] = $app;
					$input['ivr_menu_exit_data'] = $data;
				}
			}
		}

		//options
		$options = null;
		if (array_key_exists('options', $special)) {
			$options_body = $special['options'];
			if (!is_array($options_body) || !array_is_list($options_body)) {
				$errors['options'] = 'Must be a list.';
			}
			elseif (count($options_body) > self::max_options) {
				$errors['options'] = 'At most ' . self::max_options . ' options.';
			}
			else {
				$options = [];
				foreach ($options_body as $i => $option_body) {
					if (!is_array($option_body) || array_is_list($option_body)) {
						$errors["options[$i]"] = 'Must be an object.';
						continue;
					}
					$action = $option_body['action'] ?? null;
					unset($option_body['action']);
					$option_errors = [];
					$option = $this->convert($option_body, self::option_fields, self::option_read_only, $option_errors);
					foreach ($option_errors as $name => $message) {
						$errors["options[$i].$name"] = $message;
					}
					if (!isset($option['ivr_menu_option_digits']) || !preg_match('/^[0-9*#]{1,20}$/', $option['ivr_menu_option_digits'])) {
						$errors["options[$i].ivr_menu_option_digits"] = 'Required. May only contain digits, * and #.';
					}
					if (isset($option['ivr_menu_option_order']) && $option['ivr_menu_option_order'] !== '' && (int)$option['ivr_menu_option_order'] > 999) {
						$errors["options[$i].ivr_menu_option_order"] = 'Must be at most 999.';
					}
					$result = $this->option_action($action, $context);
					if (!is_array($result)) {
						$errors["options[$i].action"] = $result;
						continue;
					}
					$option['ivr_menu_option_action'] = $result[0];
					$option['ivr_menu_option_param'] = $result[1];
					foreach (['ivr_menu_option_order' => (string)min($i, 999), 'ivr_menu_option_enabled' => 'true'] as $name => $default) {
						if (!isset($option[$name]) || $option[$name] === '') {
							$option[$name] = $default;
						}
					}
					$options[] = $option;
				}
			}
		}

		$this->stop_on_errors($errors);
		return [$input, $options];
	}

}

?>
