<?php

/**
 * /v1/conferences
 *
 * A conference is a simple conference room: an extension number that puts
 * every caller in the same room, with an optional PIN.
 *
 *   POST /v1/conferences
 *   {"conference_name": "Sales", "conference_extension": "200", "conference_pin_number": "4821"}
 *
 * Follows app/conferences/conference_edit.php, including the dialplan it
 * creates for the conference number. The users assigned to a conference
 * (v_conference_users) are not handled; they are only removed together with
 * their conference. The GUI has no limit setting for conferences, so none is
 * enforced.
 */
class api_conferences extends api_resource {

	const app_name = 'conferences';
	const app_uuid = 'b81412e8-7253-91f4-e48e-42fc2c9a38d9';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'conference_name' => ['string', null],
		'conference_extension' => ['string', null],
		'conference_pin_number' => ['string', null],
		'conference_profile' => ['string', null],
		'conference_flags' => ['string', null],
		'conference_email_address' => ['string', 'conference_email_address'],
		'conference_account_code' => ['string', 'conference_account_code'],
		'conference_order' => ['integer', null],
		'conference_context' => ['string', 'conference_context'],
		'conference_enabled' => ['boolean', null],
		'conference_description' => ['string', null],
	];

	const read_only = ['conference_uuid', 'domain_uuid', 'dialplan_uuid', 'insert_date', 'update_date'];

	/**
	 * GET /v1/conferences?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('conference_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(conference_name) like :search or conference_extension like :search or lower(conference_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_conferences " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_conferences " . $where;
		$sql .= "order by conference_extension asc, conference_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');

		api_response::collection(is_array($rows) ? $rows : [], $total, $limit, $offset);
	}

	/**
	 * GET /v1/conferences/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('conference_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/conferences
	 */
	public function create(): void {
		$this->require_permission('conference_add');
		$input = $this->input();

		$errors = [];
		foreach (['conference_name', 'conference_extension'] as $name) {
			if (!isset($input[$name]) || $input[$name] === '') {
				$errors[$name] = 'Required.';
			}
		}
		$this->stop_on_errors($errors);
		$this->check_unique($input['conference_extension'], null);

		//build the record with the defaults of the GUI form
		$record = $input + [
			'conference_pin_number' => '',
			'conference_profile' => 'default',
			'conference_flags' => '',
			'conference_order' => '0',
			'conference_context' => $this->domain_name,
			'conference_enabled' => 'true',
			'conference_description' => '',
		];
		foreach (['conference_profile' => 'default', 'conference_order' => '0', 'conference_context' => $this->domain_name, 'conference_enabled' => 'true'] as $name => $default) {
			if ($record[$name] === '') {
				$record[$name] = $default;
			}
		}
		$this->check_profile($record['conference_profile']);
		$record['conference_uuid'] = uuid();
		$record['domain_uuid'] = $this->domain_uuid;
		$record['dialplan_uuid'] = uuid();

		$this->store($record, []);

		api_response::data($this->find($record['conference_uuid']), 201);
	}

	/**
	 * PUT or PATCH /v1/conferences/<uuid>
	 * Only the fields that are sent are changed.
	 */
	public function update(string $id): void {
		$this->require_permission('conference_edit');
		$before = $this->find($id, true);
		$input = $this->input();
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		foreach (['conference_name', 'conference_extension', 'conference_profile', 'conference_enabled', 'conference_context'] as $name) {
			if (array_key_exists($name, $input) && $input[$name] === '') {
				$errors[$name] = 'Cannot be empty.';
			}
		}
		$this->stop_on_errors($errors);
		if (isset($input['conference_profile'])) {
			$this->check_profile($input['conference_profile']);
		}
		if (isset($input['conference_extension']) && $input['conference_extension'] !== $before['conference_extension']) {
			$this->check_unique($input['conference_extension'], $id);
		}

		//the dialplan is rebuilt from the whole record
		$record = $input + [
			'conference_name' => (string)$before['conference_name'],
			'conference_extension' => (string)$before['conference_extension'],
			'conference_pin_number' => (string)$before['conference_pin_number'],
			'conference_profile' => !empty($before['conference_profile']) ? $before['conference_profile'] : 'default',
			'conference_flags' => (string)$before['conference_flags'],
			'conference_context' => !empty($before['conference_context']) ? $before['conference_context'] : $this->domain_name,
			'conference_enabled' => $before['conference_enabled'] ? 'true' : 'false',
			'conference_description' => (string)$before['conference_description'],
		];
		$record['conference_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		$record['dialplan_uuid'] = is_uuid($before['dialplan_uuid']) ? $before['dialplan_uuid'] : uuid();

		//remove dialplan details left from older versions, as the GUI does
		if (is_uuid($before['dialplan_uuid'])) {
			$array = ['dialplan_details' => [['dialplan_uuid' => $before['dialplan_uuid'], 'domain_uuid' => $this->domain_uuid]]];
			$this->delete_rows($array, ['dialplan_detail_delete'], self::app_name, self::app_uuid);
		}

		$this->store($record, [(string)$before['conference_context']]);
		api_response::data($this->find($id));
	}

	/**
	 * DELETE /v1/conferences/<uuid>
	 * Removes the conference with its user assignments and dialplan.
	 */
	public function delete(string $id): void {
		$this->require_permission('conference_delete');
		$row = $this->find($id);

		$array = [];
		$array['conferences'][0]['conference_uuid'] = $id;
		$array['conferences'][0]['domain_uuid'] = $this->domain_uuid;
		$array['conference_users'][0]['conference_uuid'] = $id;
		$array['conference_users'][0]['domain_uuid'] = $this->domain_uuid;
		$temporary = ['conference_user_delete'];
		if (is_uuid($row['dialplan_uuid'])) {
			$array['dialplans'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplans'][0]['domain_uuid'] = $this->domain_uuid;
			$array['dialplan_details'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplan_details'][0]['domain_uuid'] = $this->domain_uuid;
			$temporary[] = 'dialplan_delete';
			$temporary[] = 'dialplan_detail_delete';
		}
		$this->delete_rows($array, $temporary, self::app_name, self::app_uuid);

		$sql = "select count(*) from v_conferences where conference_uuid = :conference_uuid ";
		if ((int)$this->database->select($sql, ['conference_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The conference could not be deleted.');
		}

		$this->clear_cache([(string)$row['conference_context']]);
		api_response::send(204);
	}

	/**
	 * Save the conference with its dialplan, then make FreeSWITCH reload the
	 * dialplan.
	 *
	 * @param array $record   Whole conference record
	 * @param array $contexts Other dialplan contexts to clear from the cache
	 */
	private function store(array $record, array $contexts): void {
		//conference pin number
		$pin_number = $record['conference_pin_number'] !== '' ? '+' . $record['conference_pin_number'] : '';

		//dialplan
		$xml = "<extension name=\"" . $this->xml_attribute($record['conference_name']) . "\" continue=\"\" uuid=\"" . $this->xml_attribute($record['dialplan_uuid']) . "\">\n";
		$xml .= "	<condition field=\"destination_number\" expression=\"^" . $this->xml_attribute($record['conference_extension']) . "$\">\n";
		$xml .= "		<action application=\"answer\" data=\"\"/>\n";
		$xml .= "		<action application=\"set\" data=\"conference_uuid=" . $this->xml_attribute($record['conference_uuid']) . "\" inline=\"true\"/>\n";
		$xml .= "		<action application=\"set\" data=\"conference_extension=" . $this->xml_attribute($record['conference_extension']) . "\" inline=\"true\"/>\n";
		$xml .= "		<action application=\"conference\" data=\"" . $this->xml_attribute($record['conference_extension']) . "@" . $this->xml_attribute($this->domain_name) . "@" . $this->xml_attribute($record['conference_profile'] . $pin_number) . "+flags{'" . $this->xml_attribute($record['conference_flags']) . "'}\"/>\n";
		$xml .= "	</condition>\n";
		$xml .= "</extension>\n";

		$dialplan = [
			'dialplan_uuid' => $record['dialplan_uuid'],
			'domain_uuid' => $this->domain_uuid,
			'dialplan_name' => $record['conference_name'],
			'dialplan_number' => $record['conference_extension'],
			'dialplan_context' => $record['conference_context'],
			'app_uuid' => self::app_uuid,
			'dialplan_xml' => $xml,
			'dialplan_continue' => 'false',
			'dialplan_order' => '333',
			'dialplan_enabled' => $record['conference_enabled'],
			'dialplan_description' => $record['conference_description'],
		];

		//save, with temporary permissions for the dialplan as the GUI does
		$permissions = permissions::new();
		$permissions->add('dialplan_add', 'temp');
		$permissions->add('dialplan_edit', 'temp');
		try {
			$this->save(['conferences' => [$record], 'dialplans' => [$dialplan]], self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete('dialplan_add', 'temp');
			$permissions->delete('dialplan_edit', 'temp');
		}

		$contexts[] = $record['conference_context'];
		$this->clear_cache($contexts);
	}

	/**
	 * Clear the dialplan of the domain and of the given contexts from the cache.
	 */
	private function clear_cache(array $contexts): void {
		$contexts[] = $this->domain_name;
		$cache = new cache($this->settings);
		foreach (array_unique(array_filter($contexts, 'strlen')) as $context) {
			$cache->delete('dialplan:' . $context);
		}
	}

	private function columns(bool $all = false): string {
		$columns = array_merge(self::read_only, array_keys(self::fields));
		//the pin number is only for users who may edit conferences
		if (!$all && !permission_exists('conference_edit')) {
			$columns = array_values(array_diff($columns, ['conference_pin_number']));
		}
		return implode(', ', $columns);
	}

	private function find(string $id, bool $all = false): array {
		$sql = "select " . $this->columns($all) . " from v_conferences ";
		$sql .= "where domain_uuid = :domain_uuid and conference_uuid = :conference_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'conference_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Conference not found.');
		}
		return $row;
	}

	/**
	 * The profile must be one the GUI offers: enabled and not the sla profile.
	 */
	private function check_profile(string $profile): void {
		$sql = "select count(*) from v_conference_profiles ";
		$sql .= "where profile_enabled = true and profile_name <> 'sla' and profile_name = :profile_name ";
		if ((int)$this->database->select($sql, ['profile_name' => $profile], 'column') === 0) {
			throw new api_exception(422, 'validation_failed', 'One or more fields are invalid.', ['conference_profile' => 'Must be the name of an enabled conference profile.']);
		}
	}

	/**
	 * The number must not be used by an extension, a ring group or another conference in the domain.
	 */
	private function check_unique(string $number, ?string $exclude_uuid): void {
		$parameters = ['domain_uuid' => $this->domain_uuid, 'number' => $number];
		$sql = "select count(*) from v_extensions where domain_uuid = :domain_uuid and (extension = :number or number_alias = :number) ";
		$in_use = (int)$this->database->select($sql, $parameters, 'column') !== 0;
		if (!$in_use) {
			$sql = "select count(*) from v_ring_groups where domain_uuid = :domain_uuid and ring_group_extension = :number ";
			$in_use = (int)$this->database->select($sql, $parameters, 'column') !== 0;
		}
		if (!$in_use) {
			$sql = "select count(*) from v_conferences where domain_uuid = :domain_uuid and conference_extension = :number ";
			if ($exclude_uuid !== null) {
				$sql .= "and conference_uuid <> :conference_uuid ";
				$parameters['conference_uuid'] = $exclude_uuid;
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
	 * @return array Fields to save
	 */
	private function input(): array {
		$errors = [];
		$input = $this->convert($this->request->body, self::fields, self::read_only, $errors);

		$formats = [
			'conference_name' => ['/^[A-Za-z0-9\- ]+$/', 'May only contain letters, digits, spaces and dashes.'],
			'conference_extension' => ['/^[0-9]+$/', 'May only contain digits.'],
			'conference_pin_number' => ['/^[0-9]+$/', 'May only contain digits.'],
			'conference_profile' => ['/^[A-Za-z0-9_\-]+$/', 'Must be the name of an enabled conference profile.'],
			'conference_flags' => ['/^[a-z0-9_\-]+([|,][a-z0-9_\-]+)*$/', 'Must be conference member flags separated by |, for example mute|deaf.'],
			'conference_account_code' => ['/^[A-Za-z0-9._@\-]+$/', 'May only contain letters, digits, dot, underscore, @ and dash.'],
			'conference_context' => ['/^[A-Za-z0-9._\-]+$/', 'May only contain letters, digits, dot, underscore and dash.'],
		];
		foreach ($formats as $name => [$pattern, $message]) {
			if (isset($input[$name]) && $input[$name] !== '' && !preg_match($pattern, $input[$name])) {
				$errors[$name] = $message;
			}
		}
		if (isset($input['conference_email_address']) && $input['conference_email_address'] !== '' && !valid_email($input['conference_email_address'])) {
			$errors['conference_email_address'] = 'Must be a valid email address.';
		}
		if (isset($input['conference_order']) && $input['conference_order'] !== '' && (int)$input['conference_order'] > 999) {
			$errors['conference_order'] = 'Must be between 0 and 999.';
		}
		$this->stop_on_errors($errors);
		return $input;
	}

}

?>
