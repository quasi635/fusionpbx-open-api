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
 *
 * Call forward, follow me and do not disturb follow
 * app/call_forward/call_forward_edit.php: the same columns and follow me
 * rows, its feature permissions (call_forward, follow_me, do_not_disturb and
 * the follow_me_* ones), and its follow-up work (feature event notify,
 * presence event for the DND lamp, directory cache). Stricter than the page:
 * a number that is not digits and * is rejected instead of being stripped, an
 * enabled forward needs a destination, and turning on one of do not disturb,
 * forward all and follow me turns the other two off, as the toggle methods
 * of the call_forward, follow_me and do_not_disturb classes do. Left out:
 * do_not_disturb::user_status() (call center agent status and the user
 * status), which the page no longer calls either.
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
	 * Call forward, follow me and do not disturb fields:
	 * name => [type, permission needed to change it]. A field sent with the
	 * value it already has is skipped and needs no permission.
	 */
	const forward_fields = [
		'do_not_disturb' => ['boolean', 'do_not_disturb'],
		'forward_all_enabled' => ['boolean', 'call_forward'],
		'forward_all_destination' => ['number', 'call_forward'],
		'forward_busy_enabled' => ['boolean', 'call_forward'],
		'forward_busy_destination' => ['number', 'call_forward'],
		'forward_no_answer_enabled' => ['boolean', 'call_forward'],
		'forward_no_answer_destination' => ['number', 'call_forward'],
		'forward_user_not_registered_enabled' => ['boolean', 'call_forward'],
		'forward_user_not_registered_destination' => ['number', 'call_forward'],
		'follow_me_enabled' => ['boolean', 'follow_me'],
	];

	/**
	 * The forward types; each has an _enabled and a _destination field.
	 */
	const forward_types = ['forward_all', 'forward_busy', 'forward_no_answer', 'forward_user_not_registered'];

	/**
	 * Only one of these can be on at a time.
	 */
	const exclusive = ['do_not_disturb', 'forward_all_enabled', 'follow_me_enabled'];

	/**
	 * Read-only fields returned in addition to the writable ones.
	 */
	const read_only = [
		'extension_uuid', 'domain_uuid',
		'follow_me_uuid',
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
		$forwarding = $this->forwarding_input($body, null);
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
		$record = $input + $forwarding['columns'] + $defaults;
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
		$this->save_forwarding($array, $forwarding);
		if ($user_uuids !== null) {
			$this->store_users($extension_uuid, $user_uuids, false);
		}
		$row = $this->find($extension_uuid, true);
		if ($voicemail !== null) {
			$voicemails->make_directory($voicemail_id);
		}
		$this->after_change([$row], isset($input['cidr']));
		if ($forwarding['changed']) {
			$this->after_forwarding($row, $forwarding['do_not_disturb']);
		}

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
		$forwarding = $this->forwarding_input($body, $before);
		$input = $this->input($body);
		if (empty($input) && !$forwarding['changed'] && $user_uuids !== null) {
			//only the assigned users change
			$this->store_users($id, $user_uuids, true);
			api_response::data($this->visible($this->find($id, true)));
		}
		if (empty($input) && !$forwarding['changed'] && $forwarding['sent']) {
			//the call forward, follow me and do not disturb values sent are the ones already stored
			api_response::data($this->visible($before));
		}
		if (empty($input) && !$forwarding['changed']) {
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
		$record = $input + $forwarding['columns'];
		$record['extension_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		if (!empty($record['mwi_account']) && strpos($record['mwi_account'], '@') === false) {
			$record['mwi_account'] .= '@' . $this->domain_name;
		}

		//save
		$array = ['extensions' => [$record]];
		$this->save_forwarding($array, $forwarding);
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
		if ($forwarding['changed']) {
			$this->after_forwarding($after, $forwarding['do_not_disturb']);
		}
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
		$columns = array_merge(self::read_only, array_keys(self::forward_fields), array_keys(self::fields));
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
		$row['follow_me'] = is_uuid($row['follow_me_uuid']) ? $this->follow_me($row['follow_me_uuid']) : null;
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
		return array_intersect_key($row, array_flip(array_merge($this->columns(), ['user_uuids', 'follow_me'])));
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
	 * The follow me settings of an extension, as returned in "follow_me".
	 *
	 * @return array|null Null when the follow me row does not exist
	 */
	private function follow_me(string $follow_me_uuid): ?array {
		$sql = "select cid_name_prefix, cid_number_prefix, follow_me_ignore_busy from v_follow_me ";
		$sql .= "where domain_uuid = :domain_uuid and follow_me_uuid = :follow_me_uuid ";
		$parameters = ['domain_uuid' => $this->domain_uuid, 'follow_me_uuid' => $follow_me_uuid];
		$row = $this->database->select($sql, $parameters, 'row');
		if (empty($row) || !is_array($row)) {
			return null;
		}
		$sql = "select follow_me_destination, follow_me_delay, follow_me_timeout, follow_me_prompt from v_follow_me_destinations ";
		$sql .= "where domain_uuid = :domain_uuid and follow_me_uuid = :follow_me_uuid ";
		$sql .= "order by follow_me_order asc, follow_me_destination_uuid asc ";
		$rows = $this->database->select($sql, $parameters, 'all');
		$destinations = [];
		foreach (is_array($rows) ? $rows : [] as $destination) {
			$destinations[] = [
				'destination_number' => (string)$destination['follow_me_destination'],
				'delay' => (int)$destination['follow_me_delay'],
				'timeout' => (int)$destination['follow_me_timeout'],
				'prompt' => in_array((string)$destination['follow_me_prompt'], ['1', '2'], true),
			];
		}
		return [
			'cid_name_prefix' => ($row['cid_name_prefix'] ?? '') === '' ? null : (string)$row['cid_name_prefix'],
			'cid_number_prefix' => ($row['cid_number_prefix'] ?? '') === '' ? null : (string)$row['cid_number_prefix'],
			'ignore_busy' => $row['follow_me_ignore_busy'] === true || $row['follow_me_ignore_busy'] === 'true',
			'destinations' => $destinations,
		];
	}

	/**
	 * Take the call forward, follow me and do not disturb fields out of a
	 * request body, validate them and work out what has to be saved, as
	 * call_forward_edit.php does.
	 *
	 * @param array      $body   The request body; the fields handled here are removed from it
	 * @param array|null $before The stored extension with its "follow_me", or null for a new one
	 *
	 * @return array columns (extension columns to save), follow_me (row to save
	 *               with its destinations, or null), delete (uuids of the
	 *               destination rows that are replaced), sent, changed and
	 *               do_not_disturb (true when that value changes)
	 */
	private function forwarding_input(array &$body, ?array $before): array {
		$errors = [];
		$sent = array_intersect_key($body, self::forward_fields);
		$follow_me_body = $body['follow_me'] ?? null;
		$was_sent = !empty($sent) || array_key_exists('follow_me', $body);

		//a forward to the extension itself would loop
		$own = [];
		foreach ([$before['extension'] ?? null, $before['number_alias'] ?? null, $body['extension'] ?? null, $body['number_alias'] ?? null] as $number) {
			if ((is_string($number) || is_int($number)) && trim((string)$number) !== '') {
				$own[] = trim((string)$number);
			}
		}
		$body = array_diff_key($body, self::forward_fields, ['follow_me' => null]);

		//the stored values; a boolean that was never set counts as false
		$current = [];
		foreach (self::forward_fields as $name => [$type, $permission]) {
			$value = $before[$name] ?? null;
			$current[$name] = $type === 'boolean' ? (($value === true || $value === 'true') ? 'true' : 'false') : trim((string)$value);
		}

		//the values that change
		$changes = [];
		foreach ($sent as $name => $value) {
			[$type, $permission] = self::forward_fields[$name];
			if ($type === 'boolean') {
				if ($value !== null && !is_bool($value)) {
					$errors[$name] = 'Must be true or false.';
					continue;
				}
				$value = $value === true ? 'true' : 'false';
			}
			else {
				if ((is_string($value) || is_int($value)) && trim((string)$value) === $current[$name]) {
					continue;
				}
				$value = $this->number($value, $name, $own, true, $errors);
				if ($value === null) {
					continue;
				}
			}
			if ($value === $current[$name]) {
				continue;
			}
			if (!permission_exists($permission)) {
				throw new api_exception(403, 'forbidden', "Setting '$name' requires the '$permission' permission.");
			}
			$changes[$name] = $value;
		}

		//the follow me settings: the stored ones with the ones that were sent over them
		$follow_me_uuid = is_uuid($before['follow_me_uuid'] ?? null) ? $before['follow_me_uuid'] : null;
		$base = $before['follow_me'] ?? null;
		if (!is_array($base)) {
			$base = ['cid_name_prefix' => null, 'cid_number_prefix' => null, 'ignore_busy' => false, 'destinations' => []];
		}
		$wanted = $base;
		if ($follow_me_body !== null) {
			if (!is_array($follow_me_body) || (!empty($follow_me_body) && array_is_list($follow_me_body))) {
				throw new api_exception(422, 'validation_failed', "The 'follow_me' field must be an object.");
			}
			foreach ($follow_me_body as $key => $value) {
				if ($key === 'cid_name_prefix' || $key === 'cid_number_prefix') {
					if ($value === null || $value === $base[$key]) {
						$wanted[$key] = $value;
					}
					elseif (!is_string($value) && !is_int($value)) {
						$errors["follow_me.$key"] = 'Must be a string.';
					}
					elseif (!preg_match('/^[A-Za-z0-9 _.:#*+()&\/-]{0,64}$/', trim((string)$value))) {
						$errors["follow_me.$key"] = 'At most 64 characters: letters, digits, spaces and _ . : # * + ( ) & / -';
					}
					else {
						$wanted[$key] = trim((string)$value) === '' ? null : trim((string)$value);
					}
				}
				elseif ($key === 'ignore_busy') {
					if ($value !== null && !is_bool($value)) {
						$errors['follow_me.ignore_busy'] = 'Must be true or false.';
					}
					else {
						$wanted[$key] = $value === true;
					}
				}
				elseif ($key === 'destinations') {
					$stored_numbers = array_column($base['destinations'], 'destination_number');
					$wanted[$key] = $this->follow_me_destinations($value, array_diff($own, $stored_numbers), $stored_numbers, $errors);
				}
				else {
					$errors["follow_me.$key"] = 'Unknown field.';
				}
			}
		}
		$follow_me_changed = empty($errors) && $wanted !== $base;
		$destinations_changed = $follow_me_changed && $wanted['destinations'] !== $base['destinations'];

		//the permissions the page checks for follow me
		if ($follow_me_changed) {
			$needed = ['follow_me'];
			if ($wanted['cid_name_prefix'] !== $base['cid_name_prefix']) {
				$needed[] = 'follow_me_cid_name_prefix';
			}
			if ($wanted['cid_number_prefix'] !== $base['cid_number_prefix']) {
				$needed[] = 'follow_me_cid_number_prefix';
			}
			if ($wanted['ignore_busy'] !== $base['ignore_busy']) {
				$needed[] = 'follow_me_ignore_busy';
			}
			if ($destinations_changed && in_array(true, array_column($wanted['destinations'], 'prompt'), true)) {
				$needed[] = 'follow_me_prompt';
			}
			foreach ($needed as $permission) {
				if (!permission_exists($permission)) {
					throw new api_exception(403, 'forbidden', "Changing these 'follow_me' settings requires the '$permission' permission.");
				}
			}
		}

		//do not disturb, forward all and follow me exclude each other: turning one on turns the others off
		$turned_on = [];
		foreach (self::exclusive as $name) {
			if (($changes[$name] ?? null) === 'true') {
				$turned_on[] = $name;
			}
		}
		if (count($turned_on) > 1) {
			foreach ($turned_on as $name) {
				$errors[$name] = 'Only one of ' . implode(', ', self::exclusive) . ' can be turned on.';
			}
		}
		elseif (count($turned_on) === 1) {
			foreach (array_diff(self::exclusive, $turned_on) as $name) {
				if (($changes[$name] ?? $current[$name]) === 'true') {
					$changes[$name] = 'false';
				}
				if (($changes[$name] ?? null) === $current[$name]) {
					unset($changes[$name]);
				}
			}
		}
		$final = $changes + $current;

		//an enabled forward needs a destination
		foreach (self::forward_types as $type) {
			$touched = isset($changes[$type . '_enabled']) || isset($changes[$type . '_destination']);
			if ($touched && $final[$type . '_enabled'] === 'true' && $final[$type . '_destination'] === '') {
				$name = isset($changes[$type . '_destination']) && !isset($changes[$type . '_enabled']) ? $type . '_destination' : $type . '_enabled';
				$errors[$name] = "A destination is required while $type is enabled.";
			}
		}

		//follow me needs at least one destination, the page turns it off without one
		if ((isset($changes['follow_me_enabled']) || $destinations_changed) && $final['follow_me_enabled'] === 'true' && empty($wanted['destinations'])) {
			$name = isset($changes['follow_me_enabled']) ? 'follow_me_enabled' : 'follow_me.destinations';
			$errors[$name] = 'Follow me needs at least one destination while it is enabled.';
		}
		$this->stop_on_errors($errors);

		//the follow me row is saved when its settings change, and its enabled column follows the extension
		$columns = $changes;
		$follow_me = null;
		$delete = [];
		if ($follow_me_changed || (isset($changes['follow_me_enabled']) && $follow_me_uuid !== null)) {
			if ($follow_me_uuid === null) {
				$follow_me_uuid = uuid();
				$columns['follow_me_uuid'] = $follow_me_uuid;
			}
			$columns['follow_me_enabled'] = $final['follow_me_enabled'];
			$follow_me['domain_uuid'] = $this->domain_uuid;
			$follow_me['follow_me_uuid'] = $follow_me_uuid;
			$follow_me['follow_me_enabled'] = $final['follow_me_enabled'];
			if ($follow_me_changed) {
				$follow_me['cid_name_prefix'] = $wanted['cid_name_prefix'];
				$follow_me['cid_number_prefix'] = $wanted['cid_number_prefix'];
				$follow_me['follow_me_ignore_busy'] = $wanted['ignore_busy'] ? 'true' : 'false';
			}
			if ($destinations_changed) {
				//the stored destinations are replaced by new rows
				if ($before !== null) {
					$sql = "select follow_me_destination_uuid from v_follow_me_destinations ";
					$sql .= "where domain_uuid = :domain_uuid and follow_me_uuid = :follow_me_uuid ";
					$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'follow_me_uuid' => $follow_me_uuid], 'all');
					$delete = array_column(is_array($rows) ? $rows : [], 'follow_me_destination_uuid');
				}
				foreach ($wanted['destinations'] as $order => $destination) {
					$follow_me['follow_me_destinations'][] = [
						'domain_uuid' => $this->domain_uuid,
						'follow_me_uuid' => $follow_me_uuid,
						'follow_me_destination_uuid' => uuid(),
						'follow_me_destination' => $destination['destination_number'],
						'follow_me_delay' => (string)$destination['delay'],
						'follow_me_prompt' => $destination['prompt'] ? '1' : null,
						'follow_me_timeout' => (string)$destination['timeout'],
						'follow_me_order' => (string)$order,
					];
				}
			}
		}

		return [
			'columns' => $columns,
			'follow_me' => $follow_me,
			'delete' => $delete,
			'sent' => $was_sent,
			'changed' => !empty($columns) || $follow_me !== null,
			'do_not_disturb' => isset($changes['do_not_disturb']),
		];
	}

	/**
	 * Validate the "destinations" list of "follow_me".
	 *
	 * @param array $own    The numbers of the extension itself, which are refused
	 * @param array $stored Destination numbers stored now, which are accepted as they are
	 *
	 * @return array The destinations in the form follow_me() returns them
	 */
	private function follow_me_destinations($value, array $own, array $stored, array &$errors): array {
		$max = (int)$this->settings->get('follow_me', 'max_destinations', 5);
		if (!is_array($value) || !array_is_list($value)) {
			$errors['follow_me.destinations'] = 'Must be a list.';
			return [];
		}
		if (count($value) > $max) {
			$errors['follow_me.destinations'] = "At most $max destinations.";
			return [];
		}
		$destinations = [];
		foreach ($value as $i => $item) {
			$path = "follow_me.destinations[$i]";
			if (!is_array($item) || array_is_list($item)) {
				$errors[$path] = 'Must be an object with a destination_number.';
				continue;
			}
			foreach (array_keys(array_diff_key($item, array_flip(['destination_number', 'delay', 'timeout', 'prompt']))) as $key) {
				$errors["$path.$key"] = 'Unknown field.';
			}
			$number = $item['destination_number'] ?? null;
			if (!is_string($number) || !in_array($number, $stored, true)) {
				$number = $this->number($number, "$path.destination_number", $own, false, $errors);
			}
			$seconds = [];
			foreach (['delay' => 0, 'timeout' => (int)$this->settings->get('follow_me', 'timeout', 30)] as $key => $default) {
				$seconds[$key] = $item[$key] ?? $default;
				if (is_string($seconds[$key]) && preg_match('/^\d{1,3}$/', $seconds[$key])) {
					$seconds[$key] = (int)$seconds[$key];
				}
				if (!is_int($seconds[$key]) || $seconds[$key] < 0 || $seconds[$key] > 100) {
					$errors["$path.$key"] = 'Must be a whole number of seconds from 0 to 100.';
					$seconds[$key] = $default;
				}
			}
			$prompt = $item['prompt'] ?? false;
			if (!is_bool($prompt)) {
				$errors["$path.prompt"] = 'Must be true or false.';
			}
			$destinations[] = [
				'destination_number' => (string)$number,
				'delay' => $seconds['delay'],
				'timeout' => $seconds['timeout'],
				'prompt' => $prompt === true,
			];
		}
		return $destinations;
	}

	/**
	 * Validate a number calls are sent to. The page removes every character
	 * other than digits and *; here such a number is refused.
	 *
	 * @param array $own      The numbers of the extension itself, which are refused
	 * @param bool  $optional Allow an empty value, returned as ''
	 *
	 * @return string|null Null when the value is invalid
	 */
	private function number($value, string $name, array $own, bool $optional, array &$errors): ?string {
		if ($value === null) {
			$value = '';
		}
		if (!is_string($value) && !is_int($value)) {
			$errors[$name] = 'Must be a string.';
			return null;
		}
		$value = trim((string)$value);
		if ($value === '' && $optional) {
			return '';
		}
		if (!preg_match('/^[0-9*]{1,64}$/', $value)) {
			$errors[$name] = 'Must be 1 to 64 digits; * is also allowed.';
			return null;
		}
		if (in_array($value, $own, true)) {
			$errors[$name] = 'Cannot be the extension itself.';
			return null;
		}
		return $value;
	}

	/**
	 * Save the extension array together with the follow me rows worked out
	 * by forwarding_input(), then remove the destination rows that were
	 * replaced.
	 */
	private function save_forwarding(array $array, array $forwarding): void {
		if ($forwarding['follow_me'] === null) {
			$this->save($array, self::app_name, self::app_uuid);
			return;
		}

		//the follow me permission was checked; grant the table permissions, as the follow_me class does
		$array['follow_me'] = [$forwarding['follow_me']];
		$temporary = ['follow_me_add', 'follow_me_edit', 'follow_me_destination_add', 'follow_me_destination_edit'];
		$permissions = permissions::new();
		foreach ($temporary as $name) {
			$permissions->add($name, 'temp');
		}
		try {
			$this->save($array, self::app_name, self::app_uuid);
		}
		finally {
			foreach ($temporary as $name) {
				$permissions->delete($name, 'temp');
			}
		}

		//database::save() leaves the old destination rows in place
		if (!empty($forwarding['delete'])) {
			$rows = [];
			foreach ($forwarding['delete'] as $follow_me_destination_uuid) {
				$rows[] = ['follow_me_destination_uuid' => $follow_me_destination_uuid, 'domain_uuid' => $this->domain_uuid];
			}
			$this->delete_rows(['follow_me_destinations' => $rows], ['follow_me_destination_delete'], self::app_name, self::app_uuid);
		}
	}

	/**
	 * Tell the phones about new call forward and do not disturb settings, as
	 * call_forward_edit.php does after saving. A failure here is logged and
	 * does not fail the request, the change is saved by then.
	 *
	 * @param array $row            The extension after the change
	 * @param bool  $do_not_disturb True when do not disturb changed
	 */
	private function after_forwarding(array $row, bool $do_not_disturb): void {
		//the values are put in event socket commands
		$extension = (string)$row['extension'];
		if (!preg_match('/^[A-Za-z0-9_.+*#-]+$/', $extension) || !preg_match('/^[A-Za-z0-9.-]+$/', $this->domain_name)) {
			return;
		}
		$dnd = $row['do_not_disturb'] === true || $row['do_not_disturb'] === 'true';
		$feature_sync = filter_var($this->settings->get('device', 'feature_sync', false), FILTER_VALIDATE_BOOLEAN);
		if (!$feature_sync && !$do_not_disturb) {
			return;
		}

		try {
			$event_socket = event_socket::create();
			if (!$event_socket->is_connected()) {
				return;
			}

			//send feature event notify to the phone
			if ($feature_sync && class_exists('feature_event_notify')) {
				$call_timeout = is_numeric($row['call_timeout'] ?? null) ? (int)$row['call_timeout'] : 30;
				$feature_event_notify = new feature_event_notify;
				$feature_event_notify->domain_name = $this->domain_name;
				$feature_event_notify->extension = $extension;
				$feature_event_notify->do_not_disturb = $dnd ? 'true' : 'false';
				$feature_event_notify->ring_count = (int)ceil($call_timeout / 6);
				foreach (['forward_all', 'forward_busy', 'forward_no_answer'] as $type) {
					$enabled = $row[$type . '_enabled'] === true || $row[$type . '_enabled'] === 'true';
					$destination = (string)$row[$type . '_destination'];
					$feature_event_notify->{$type . '_enabled'} = $enabled ? 'true' : 'false';
					//freeswitch does not send the NOTIFY when a destination is empty, so 0 is sent
					$feature_event_notify->{$type . '_destination'} = preg_match('/^[0-9*]+$/', $destination) ? $destination : '0';
				}
				$feature_event_notify->send_notify();
			}

			//send the presence event that turns the DND lamp on or off
			if ($do_not_disturb) {
				$answer_state = null;
				if ($dnd) {
					$answer_state = 'confirmed';
				}
				elseif (!(new presence)->active($extension . '@' . $this->domain_name)) {
					$answer_state = 'terminated';
				}
				if ($answer_state !== null) {
					$cmd = "sendevent PRESENCE_IN\n";
					$cmd .= "proto: sip\n";
					$cmd .= "login: " . $extension . "@" . $this->domain_name . "\n";
					$cmd .= "from: " . $extension . "@" . $this->domain_name . "\n";
					$cmd .= "status: Active (1 waiting)\n";
					$cmd .= "rpid: unknown\n";
					$cmd .= "event_type: presence\n";
					$cmd .= "alt_event_type: dialog\n";
					$cmd .= "event_count: 1\n";
					$cmd .= "unique-id: " . uuid() . "\n";
					$cmd .= "Presence-Call-Direction: outbound\n";
					$cmd .= "answer-state: " . $answer_state . "\n";
					event_socket::command($cmd);
				}
			}
		}
		catch (Throwable $e) {
			error_log('api: call forward notify failed: ' . $e->getMessage());
		}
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
		//clear the cached directory entries; extension_edit.php uses the user context
		//in the key, call_forward_edit.php and the switch use the domain name
		$cache = new cache;
		foreach ($rows as $row) {
			foreach (array_unique([(string)$row['user_context'], $this->domain_name]) as $host) {
				$cache->delete('directory:' . $row['extension'] . '@' . $host);
				if (!empty($row['number_alias'])) {
					$cache->delete('directory:' . $row['number_alias'] . '@' . $host);
				}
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
