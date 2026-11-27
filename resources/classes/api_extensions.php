<?php

/**
 * /v1/extensions
 *
 * Follows app/extensions/extension_edit.php: the same permissions, the same
 * defaults and the same follow-up work after a change (cache, ACL reload,
 * directory XML, provisioning files).
 *
 * Creating an extension also creates its voicemail box and deleting one
 * removes the box. Devices are a separate resource (api_devices).
 */
class api_extensions extends api_resource {

	const app_name = 'extensions';
	const app_uuid = 'e68d9689-2769-e013-28fa-6214bf47fca3';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'extension' => ['string', null],
		'number_alias' => ['string', 'number_alias'],
		'password' => ['string', 'extension_password'],
		'accountcode' => ['string', 'extension_accountcode'],
		'effective_caller_id_name' => ['string', 'effective_caller_id_name'],
		'effective_caller_id_number' => ['string', 'effective_caller_id_number'],
		'outbound_caller_id_name' => ['string', 'outbound_caller_id_name'],
		'outbound_caller_id_number' => ['string', 'outbound_caller_id_number'],
		'emergency_caller_id_name' => ['string', 'emergency_caller_id_name'],
		'emergency_caller_id_number' => ['string', 'emergency_caller_id_number'],
		'directory_first_name' => ['string', 'extension_directory'],
		'directory_last_name' => ['string', 'extension_directory'],
		'directory_visible' => ['boolean', 'extension_directory'],
		'directory_exten_visible' => ['boolean', 'extension_directory'],
		'max_registrations' => ['integer', 'extension_max_registrations'],
		'limit_max' => ['integer', 'extension_limit'],
		'limit_destination' => ['string', 'extension_limit'],
		'user_context' => ['string', 'extension_user_context'],
		'missed_call_app' => ['string', 'extension_missed_call'],
		'missed_call_data' => ['string', 'extension_missed_call'],
		'toll_allow' => ['string', 'extension_toll'],
		'call_timeout' => ['integer', null],
		'call_group' => ['string', 'extension_call_group'],
		'call_screen_enabled' => ['boolean', null],
		'user_record' => ['string', 'extension_user_record'],
		'hold_music' => ['string', 'extension_hold_music'],
		'auth_acl' => ['string', 'extension_advanced'],
		'cidr' => ['string', 'extension_cidr'],
		'sip_force_contact' => ['string', 'extension_advanced'],
		'sip_force_expires' => ['integer', 'extension_advanced'],
		'mwi_account' => ['string', 'extension_advanced'],
		'sip_bypass_media' => ['string', 'extension_advanced'],
		'absolute_codec_string' => ['string', 'extension_absolute_codec_string'],
		'force_ping' => ['boolean', 'extension_force_ping'],
		'dial_string' => ['string', 'extension_dial_string'],
		'extension_language' => ['string', 'extension_language'],
		'extension_dialect' => ['string', 'extension_language'],
		'extension_voice' => ['string', 'extension_language'],
		'extension_type' => ['string', 'extension_type'],
		'enabled' => ['boolean', 'extension_enabled'],
		'description' => ['string', null],
	];

	/**
	 * Read-only fields returned in addition to the writable ones.
	 */
	const read_only = [
		'extension_uuid', 'domain_uuid',
		'do_not_disturb',
		'forward_all_enabled', 'forward_all_destination',
		'forward_busy_enabled', 'forward_busy_destination',
		'forward_no_answer_enabled', 'forward_no_answer_destination',
		'forward_user_not_registered_enabled', 'forward_user_not_registered_destination',
		'follow_me_enabled', 'follow_me_uuid',
		'insert_date', 'update_date',
	];

	/**
	 * GET /v1/extensions?limit=50&offset=0&search=&enabled=true
	 */
	public function index(): void {
		$this->require_permission('extension_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;

		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and ( ";
			$where .= "	lower(extension) like :search ";
			$where .= "	or lower(number_alias) like :search ";
			$where .= "	or lower(effective_caller_id_name) like :search ";
			$where .= "	or lower(description) like :search ";
			$where .= ") ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$enabled = $this->request->query['enabled'] ?? null;
		if ($enabled === 'true' || $enabled === 'false') {
			$where .= "and enabled = " . $enabled . " ";
		}
		elseif ($enabled !== null) {
			throw new api_exception(400, 'invalid_parameter', "The 'enabled' parameter must be true or false.");
		}

		$total = (int)$this->database->select("select count(*) from v_extensions " . $where, $parameters, 'column');

		$sql = "select " . implode(', ', $this->columns()) . " from v_extensions " . $where;
		$sql .= "order by extension asc, extension_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row['user_uuids'] = $this->user_uuids($row['extension_uuid']);
		}

		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/extensions/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('extension_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/extensions
	 * The optional "voicemail" field is false for no voicemail box, or an object
	 * of api_voicemails fields such as {"voicemail_mail_to": "a@example.com"}.
	 */
	public function create(): void {
		$this->require_permission('extension_add');
		$body = $this->request->body;
		$voicemail_option = $body['voicemail'] ?? true;
		$user_uuids = $this->user_input($body);
		unset($body['voicemail'], $body['user_uuids']);
		if (!is_bool($voicemail_option) && !(is_array($voicemail_option) && !array_is_list($voicemail_option))) {
			throw new api_exception(422, 'validation_failed', "The 'voicemail' field must be true, false or an object.");
		}
		$input = $this->input($body);

		//the extension number is required
		if (!isset($input['extension']) || $input['extension'] === '') {
			throw new api_exception(422, 'validation_failed', "The 'extension' field is required.");
		}

		//enforce the domain's extension limit
		$limit = $this->settings->get('limit', 'extensions', null);
		if ($limit !== null && $limit !== '') {
			$sql = "select count(*) from v_extensions where domain_uuid = :domain_uuid ";
			$count = (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid], 'column');
			if ($count >= (int)$limit) {
				throw new api_exception(409, 'limit_reached', 'The domain has reached its limit of ' . (int)$limit . ' extensions.');
			}
		}

		//the number must not be in use
		$this->check_unique($input, null);

		//defaults, as set by the GUI when a field is not given
		$defaults = [
			'password' => generate_password((int)$this->settings->get('extension', 'password_length', 20), (int)$this->settings->get('extension', 'password_strength', 4)),
			'accountcode' => get_accountcode(),
			'user_context' => $this->domain_name,
			'max_registrations' => $this->settings->get('extension', 'max_registrations', null),
			'limit_max' => $this->settings->get('extension', 'limit_max', 5),
			'limit_destination' => '!USER_BUSY',
			'call_timeout' => $this->settings->get('extension', 'call_timeout', 30),
			'extension_type' => $this->settings->get('extension', 'type', 'default'),
			'directory_visible' => 'true',
			'directory_exten_visible' => 'true',
			'call_screen_enabled' => 'false',
			'enabled' => 'true',
		];

		//build the record
		$extension_uuid = uuid();
		$record = $input + $defaults;
		$record['extension_uuid'] = $extension_uuid;
		$record['domain_uuid'] = $this->domain_uuid;
		if (empty($record['password'])) {
			$record['password'] = $defaults['password'];
		}
		if (!empty($record['mwi_account']) && strpos($record['mwi_account'], '@') === false) {
			$record['mwi_account'] .= '@' . $this->domain_name;
		}

		//add a voicemail box, as the GUI does; the box number is the alias when there is one
		$array = ['extensions' => [$record]];
		$voicemail = null;
		$voicemail_id = !empty($record['number_alias']) ? $record['number_alias'] : $record['extension'];
		if ($voicemail_option !== false && is_numeric($voicemail_id) && is_dir(dirname(__DIR__, 4) . '/app/voicemails')) {
			$this->require_permission('voicemail_add');
			$voicemails = $this->resource('api_voicemails');
			$voicemail = $voicemails->record($voicemail_id, is_array($voicemail_option) ? $voicemail_option : [], $record['description'] ?? '');
			$array['voicemails'] = [$voicemail];
		}

		//save
		$this->save($array, self::app_name, self::app_uuid);
		if ($user_uuids !== null) {
			$this->store_users($extension_uuid, $user_uuids, false);
		}
		$row = $this->find($extension_uuid, true);
		if ($voicemail !== null) {
			$voicemails->make_directory($voicemail_id);
		}
		$this->after_change([$row], isset($input['cidr']));

		//a new extension always returns its password, so the caller can provision a phone
		if (!array_key_exists('password', $row)) {
			$row['password'] = $record['password'];
		}
		if ($voicemail !== null) {
			$row['voicemail'] = [
				'voicemail_uuid' => $voicemail['voicemail_uuid'],
				'voicemail_id' => $voicemail['voicemail_id'],
				'voicemail_password' => $voicemail['voicemail_password'],
			];
		}
		api_response::data($row, 201);
	}

	/**
	 * PUT or PATCH /v1/extensions/<uuid>
	 * Only the fields that are sent are changed.
	 */
	public function update(string $id): void {
		$this->require_permission('extension_edit');
		$before = $this->find($id, true);
		$body = $this->request->body;
		$user_uuids = $this->user_input($body);
		unset($body['user_uuids']);
		$input = $this->input($body);
		if (empty($input) && $user_uuids !== null) {
			//only the assigned users change
			$this->store_users($id, $user_uuids, true);
			api_response::data($this->visible($this->find($id, true)));
		}
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		//changing the number needs its own permission, as in the GUI
		if (isset($input['extension']) && $input['extension'] !== $before['extension']) {
			$this->require_permission('extension_extension');
		}
		if (array_key_exists('extension', $input) && $input['extension'] === '') {
			throw new api_exception(422, 'validation_failed', "The 'extension' field cannot be empty.");
		}
		if (array_key_exists('password', $input) && $input['password'] === '') {
			throw new api_exception(422, 'validation_failed', "The 'password' field cannot be empty.");
		}
		$this->check_unique($input, $id);

		//build the record
		$record = $input;
		$record['extension_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		if (!empty($record['mwi_account']) && strpos($record['mwi_account'], '@') === false) {
			$record['mwi_account'] .= '@' . $this->domain_name;
		}

		//save
		$this->save(['extensions' => [$record]], self::app_name, self::app_uuid);
		if ($user_uuids !== null) {
			$this->store_users($id, $user_uuids, true);
		}
		$after = $this->find($id, true);

		//keep provisioned device lines in step with a new password
		if (isset($input['password']) && $input['password'] !== $before['password']) {
			$sql = "update v_device_lines set password = :password ";
			$sql .= "where domain_uuid = :domain_uuid ";
			$sql .= "and server_address = :server_address ";
			$sql .= "and user_id = :user_id ";
			$parameters['password'] = $input['password'];
			$parameters['domain_uuid'] = $this->domain_uuid;
			$parameters['server_address'] = $this->domain_name;
			$parameters['user_id'] = $after['extension'];
			$this->database->execute($sql, $parameters);
		}

		$this->after_change([$before, $after], array_key_exists('cidr', $input));
		api_response::data($this->visible($after));
	}

	/**
	 * DELETE /v1/extensions/<uuid>[?keep_voicemail=true]
	 * Removes the extension with its user assignments, follow me, settings,
	 * ring group memberships and voicemail box.
	 */
	public function delete(string $id): void {
		$this->require_permission('extension_delete');
		$row = $this->find($id, true);

		//build the delete array, as extension::delete() does
		$array['extensions'][0]['extension_uuid'] = $id;
		$array['extensions'][0]['domain_uuid'] = $this->domain_uuid;
		$array['extension_users'][0]['extension_uuid'] = $id;
		$temporary = ['extension_user_delete'];
		if (is_uuid($row['follow_me_uuid'])) {
			$array['follow_me'][0]['follow_me_uuid'] = $row['follow_me_uuid'];
			$array['follow_me_destinations'][0]['follow_me_uuid'] = $row['follow_me_uuid'];
			$temporary[] = 'follow_me_delete';
			$temporary[] = 'follow_me_destination_delete';
		}
		if (file_exists(dirname(__DIR__, 4) . '/app/ring_groups/app_config.php')) {
			$array['ring_group_destinations'][0]['destination_number'] = $row['extension'];
			$array['ring_group_destinations'][0]['domain_uuid'] = $this->domain_uuid;
			if (is_numeric($row['number_alias'])) {
				$array['ring_group_destinations'][1]['destination_number'] = $row['number_alias'];
				$array['ring_group_destinations'][1]['domain_uuid'] = $this->domain_uuid;
			}
			$temporary[] = 'ring_group_destination_delete';
		}
		if (file_exists(dirname(__DIR__, 4) . '/app/extension_settings/app_config.php')) {
			$array['extension_settings'][0]['extension_uuid'] = $id;
			$array['extension_settings'][0]['domain_uuid'] = $this->domain_uuid;
			$temporary[] = 'extension_setting_delete';
		}

		//delete, with temporary permissions for the related tables
		$this->delete_rows($array, $temporary, self::app_name, self::app_uuid);

		//confirm it has gone
		$sql = "select count(*) from v_extensions where extension_uuid = :extension_uuid ";
		if ((int)$this->database->select($sql, ['extension_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The extension could not be deleted.');
		}

		//delete the voicemail box, unless asked to keep it
		if (($this->request->query['keep_voicemail'] ?? '') !== 'true' && permission_exists('voicemail_delete') && is_dir(dirname(__DIR__, 4) . '/app/voicemails')) {
			$this->resource('api_voicemails')->remove(array_filter([$row['extension'], $row['number_alias']], 'is_numeric'));
		}

		$this->after_change([$row], !empty($row['cidr']));
		api_response::send(204);
	}

	/**
	 * Columns the user may read.
	 */
	private function columns(bool $all = false): array {
		$columns = array_merge(self::read_only, array_keys(self::fields));
		if (!$all && !permission_exists('extension_password')) {
			$columns = array_values(array_diff($columns, ['password']));
		}
		return $columns;
	}

	/**
	 * Get one extension in the current domain or stop with 404.
	 *
	 * @param bool $all Include fields the user may not read; for internal use only
	 */
	private function find(string $id, bool $all = false): array {
		$sql = "select " . implode(', ', $this->columns($all)) . " from v_extensions ";
		$sql .= "where domain_uuid = :domain_uuid ";
		$sql .= "and extension_uuid = :extension_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'extension_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Extension not found.');
		}
		$row['user_uuids'] = $this->user_uuids($id);
		return $row;
	}

	/**
	 * The users assigned to an extension; they see it as theirs in the GUI.
	 */
	private function user_uuids(string $extension_uuid): array {
		$sql = "select user_uuid from v_extension_users where domain_uuid = :domain_uuid and extension_uuid = :extension_uuid order by user_uuid ";
		$users = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'extension_uuid' => $extension_uuid], 'all');
		return array_column(is_array($users) ? $users : [], 'user_uuid');
	}

	/**
	 * Validate "user_uuids" in a request body.
	 *
	 * @return array|null The user uuids, or null when the field was not sent
	 */
	private function user_input(array $body): ?array {
		if (!array_key_exists('user_uuids', $body)) {
			return null;
		}
		$this->require_permission('extension_user_edit');
		if (!is_array($body['user_uuids']) || !array_is_list($body['user_uuids'])) {
			throw new api_exception(422, 'validation_failed', "The 'user_uuids' field must be a list of user UUIDs.");
		}
		$user_uuids = [];
		$errors = [];
		foreach (array_unique($body['user_uuids'], SORT_REGULAR) as $i => $user_uuid) {
			$sql = "select count(*) from v_users where domain_uuid = :domain_uuid and user_uuid = :user_uuid ";
			if (!is_uuid($user_uuid) || (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'user_uuid' => $user_uuid], 'column') === 0) {
				$errors["user_uuids[$i]"] = 'No user with this uuid in this domain.';
				continue;
			}
			$user_uuids[] = $user_uuid;
		}
		$this->stop_on_errors($errors);
		return $user_uuids;
	}

	/**
	 * Assign users to an extension.
	 *
	 * @param bool $replace Remove the users assigned before
	 */
	private function store_users(string $extension_uuid, array $user_uuids, bool $replace): void {
		if ($replace) {
			$array = ['extension_users' => [['extension_uuid' => $extension_uuid, 'domain_uuid' => $this->domain_uuid]]];
			$this->delete_rows($array, ['extension_user_delete'], self::app_name, self::app_uuid);
		}
		if (empty($user_uuids)) {
			return;
		}
		$rows = [];
		foreach ($user_uuids as $user_uuid) {
			$rows[] = ['extension_user_uuid' => uuid(), 'domain_uuid' => $this->domain_uuid, 'user_uuid' => $user_uuid, 'extension_uuid' => $extension_uuid];
		}
		$permissions = permissions::new();
		$permissions->add('extension_user_add', 'temp');
		try {
			$this->save(['extension_users' => $rows], self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete('extension_user_add', 'temp');
		}
	}

	/**
	 * Remove the fields the user may not read from a full row.
	 */
	private function visible(array $row): array {
		return array_intersect_key($row, array_flip(array_merge($this->columns(), ['user_uuids'])));
	}

	/**
	 * Validate the request body and return the fields to save.
	 */
	private function input(array $body): array {
		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);

		//the extension and alias are used as the SIP user id
		foreach (['extension', 'number_alias'] as $name) {
			if (isset($input[$name]) && $input[$name] !== '' && !preg_match('/^[A-Za-z0-9_.+*#-]+$/', $input[$name])) {
				$errors[$name] = 'May only contain letters, digits and _ . + * # -';
			}
		}

		$this->stop_on_errors($errors);
		return $input;
	}

	/**
	 * Stop with 409 if the extension or alias is used by another extension in the domain.
	 */
	private function check_unique(array $input, ?string $exclude_uuid): void {
		foreach (['extension', 'number_alias'] as $name) {
			if (!isset($input[$name]) || $input[$name] === '') {
				continue;
			}
			$sql = "select count(*) from v_extensions ";
			$sql .= "where domain_uuid = :domain_uuid ";
			$sql .= "and (extension = :number or number_alias = :number) ";
			$parameters = ['domain_uuid' => $this->domain_uuid, 'number' => $input[$name]];
			if ($exclude_uuid !== null) {
				$sql .= "and extension_uuid <> :extension_uuid ";
				$parameters['extension_uuid'] = $exclude_uuid;
			}
			if ((int)$this->database->select($sql, $parameters, 'column') !== 0) {
				throw new api_exception(409, 'conflict', "The $name '" . $input[$name] . "' is already in use.");
			}
		}
	}

	/**
	 * Make FreeSWITCH and the provisioning files pick up a change.
	 *
	 * @param array $rows       Extension rows before and/or after the change
	 * @param bool  $reload_acl True when the cidr field was involved
	 */
	private function after_change(array $rows, bool $reload_acl): void {
		//clear the cached directory entries
		$cache = new cache;
		foreach ($rows as $row) {
			$cache->delete('directory:' . $row['extension'] . '@' . $row['user_context']);
			if (!empty($row['number_alias'])) {
				$cache->delete('directory:' . $row['number_alias'] . '@' . $row['user_context']);
			}
		}

		//reload the access control list
		if ($reload_acl) {
			$event_socket = event_socket::create();
			if ($event_socket->is_connected()) {
				event_socket::api('reloadacl');
			}
		}

		//write the directory XML where the switch reads it from files
		$switch_extensions = $this->settings->get('switch', 'extensions', '/etc/freeswitch/directory');
		if (!empty($switch_extensions) && is_writable($switch_extensions)) {
			$extension = new extension(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
			$extension->xml();
		}

		//write the provision files of the devices that have a line for the extension
		$numbers = array_values(array_unique(array_column($rows, 'extension')));
		$parameters = ['domain_uuid' => $this->domain_uuid];
		$names = [];
		foreach ($numbers as $i => $number) {
			$names[] = ':user_id_' . $i;
			$parameters['user_id_' . $i] = $number;
		}
		$sql = "select distinct device_uuid from v_device_lines ";
		$sql .= "where domain_uuid = :domain_uuid and user_id in (" . implode(', ', $names) . ") ";
		$devices = $this->database->select($sql, $parameters, 'all');
		$this->write_provision(array_column(is_array($devices) ? $devices : [], 'device_uuid'));
	}

}

?>
