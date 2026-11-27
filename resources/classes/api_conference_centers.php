<?php

/**
 * /v1/conference_centers
 *
 * A conference center is an extension number that asks the caller for a PIN
 * and puts them in the conference room the PIN belongs to. The rooms are a
 * separate resource, /v1/conference_rooms.
 *
 *   POST /v1/conference_centers
 *   {"conference_center_name": "Meetings", "conference_center_extension": "250"}
 *
 * Follows app/conference_centers/conference_center_edit.php, including the
 * dialplan it creates for the conference center's number. Conference
 * sessions and recordings and copying a conference center are not handled.
 * Unlike the GUI, a conference center that still has rooms is not deleted.
 * The GUI has no limit setting for conference centers, so none is enforced.
 */
class api_conference_centers extends api_resource {

	const app_name = 'conference_centers';
	const app_uuid = '8d083f5a-f726-42a8-9ffa-8d28f848f10e';

	//the app the GUI files conference center dialplans under (Conferences)
	const dialplan_app_uuid = 'b81412e8-7253-91f4-e48e-42fc2c9a38d9';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'conference_center_name' => ['string', null],
		'conference_center_extension' => ['string', null],
		'conference_center_greeting' => ['string', null],
		'conference_center_pin_length' => ['integer', null],
		'conference_center_enabled' => ['boolean', null],
		'conference_center_description' => ['string', null],
	];

	const read_only = ['conference_center_uuid', 'domain_uuid', 'dialplan_uuid', 'insert_date', 'update_date'];

	/**
	 * GET /v1/conference_centers?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('conference_center_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(conference_center_name) like :search or conference_center_extension like :search or lower(conference_center_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_conference_centers " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_conference_centers " . $where;
		$sql .= "order by conference_center_extension asc, conference_center_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');

		api_response::collection(is_array($rows) ? $rows : [], $total, $limit, $offset);
	}

	/**
	 * GET /v1/conference_centers/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('conference_center_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/conference_centers
	 */
	public function create(): void {
		$this->require_permission('conference_center_add');
		$input = $this->input();

		$errors = [];
		foreach (['conference_center_name', 'conference_center_extension'] as $name) {
			if (!isset($input[$name]) || $input[$name] === '') {
				$errors[$name] = 'Required.';
			}
		}
		$this->stop_on_errors($errors);
		$this->check_unique($input['conference_center_extension'], null);

		//build the record with the defaults of the GUI form
		$record = $input + [
			'conference_center_greeting' => '',
			'conference_center_pin_length' => '9',
			'conference_center_enabled' => 'true',
			'conference_center_description' => '',
		];
		foreach (['conference_center_pin_length' => '9', 'conference_center_enabled' => 'true'] as $name => $default) {
			if ($record[$name] === '') {
				$record[$name] = $default;
			}
		}
		$record['conference_center_uuid'] = uuid();
		$record['domain_uuid'] = $this->domain_uuid;
		$record['dialplan_uuid'] = uuid();

		$this->store($record);
		api_response::data($this->find($record['conference_center_uuid']), 201);
	}

	/**
	 * PUT or PATCH /v1/conference_centers/<uuid>
	 * Only the fields that are sent are changed.
	 */
	public function update(string $id): void {
		$this->require_permission('conference_center_edit');
		$before = $this->find($id);
		$input = $this->input();
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		foreach (['conference_center_name', 'conference_center_extension', 'conference_center_pin_length', 'conference_center_enabled'] as $name) {
			if (array_key_exists($name, $input) && $input[$name] === '') {
				$errors[$name] = 'Cannot be empty.';
			}
		}
		$this->stop_on_errors($errors);
		if (isset($input['conference_center_extension']) && $input['conference_center_extension'] !== $before['conference_center_extension']) {
			$this->check_unique($input['conference_center_extension'], $id);
		}

		//the dialplan is rebuilt from the whole record
		$record = $input + [
			'conference_center_name' => (string)$before['conference_center_name'],
			'conference_center_extension' => (string)$before['conference_center_extension'],
			'conference_center_pin_length' => (string)(int)$before['conference_center_pin_length'],
			'conference_center_enabled' => $before['conference_center_enabled'] ? 'true' : 'false',
			'conference_center_description' => (string)$before['conference_center_description'],
		];
		$record['conference_center_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		$record['dialplan_uuid'] = is_uuid($before['dialplan_uuid']) ? $before['dialplan_uuid'] : uuid();

		$this->store($record);
		api_response::data($this->find($id));
	}

	/**
	 * DELETE /v1/conference_centers/<uuid>
	 * Removes the conference center and its dialplan. A conference center
	 * that still has rooms is refused with 409; delete the rooms or move them
	 * to another conference center first.
	 */
	public function delete(string $id): void {
		$this->require_permission('conference_center_delete');
		$row = $this->find($id);

		$sql = "select count(*) from v_conference_rooms where domain_uuid = :domain_uuid and conference_center_uuid = :conference_center_uuid ";
		$rooms = (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'conference_center_uuid' => $id], 'column');
		if ($rooms !== 0) {
			throw new api_exception(409, 'conflict', 'The conference center still has ' . $rooms . ' conference room(s). Delete or move them first.');
		}

		$array = [];
		$array['conference_centers'][0]['conference_center_uuid'] = $id;
		$array['conference_centers'][0]['domain_uuid'] = $this->domain_uuid;
		$temporary = [];
		if (is_uuid($row['dialplan_uuid'])) {
			$array['dialplan_details'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplan_details'][0]['domain_uuid'] = $this->domain_uuid;
			$array['dialplans'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplans'][0]['domain_uuid'] = $this->domain_uuid;
			$temporary = ['dialplan_detail_delete', 'dialplan_delete'];
		}
		$this->delete_rows($array, $temporary, self::app_name, self::app_uuid);

		$sql = "select count(*) from v_conference_centers where conference_center_uuid = :conference_center_uuid ";
		if ((int)$this->database->select($sql, ['conference_center_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The conference center could not be deleted.');
		}

		$this->clear_cache();
		api_response::send(204);
	}

	/**
	 * Save the conference center with its dialplan, then make FreeSWITCH
	 * reload the dialplan.
	 */
	private function store(array $record): void {
		//dialplan; with a pin length of 2 or 3 the PIN can be dialed after the number
		$pin_length = (int)$record['conference_center_pin_length'];
		$xml = "<extension name=\"" . $this->xml_attribute($record['conference_center_name']) . "\" continue=\"\" uuid=\"" . $this->xml_attribute($record['dialplan_uuid']) . "\">\n";
		if ($pin_length > 1 && $pin_length < 4) {
			$xml .= "	<condition field=\"destination_number\" expression=\"^(" . $this->xml_attribute($record['conference_center_extension']) . ")(\d{" . $pin_length . "})$\" break=\"on-true\">\n";
			$xml .= "		<action application=\"set\" data=\"destination_number=$1\"/>\n";
			$xml .= "		<action application=\"set\" data=\"pin_number=$2\"/>\n";
			$xml .= "		<action application=\"lua\" data=\"app.lua conference_center\"/>\n";
			$xml .= "	</condition>\n";
		}
		$xml .= "	<condition field=\"destination_number\" expression=\"^" . $this->xml_attribute($record['conference_center_extension']) . "$\">\n";
		$xml .= "		<action application=\"lua\" data=\"app.lua conference_center\"/>\n";
		$xml .= "	</condition>\n";
		$xml .= "</extension>\n";

		$dialplan = [
			'domain_uuid' => $this->domain_uuid,
			'dialplan_uuid' => $record['dialplan_uuid'],
			'dialplan_name' => $record['conference_center_name'],
			'dialplan_number' => $record['conference_center_extension'],
			'dialplan_context' => $this->domain_name,
			'dialplan_continue' => 'false',
			'dialplan_xml' => $xml,
			'dialplan_order' => '333',
			'dialplan_enabled' => $record['conference_center_enabled'],
			'dialplan_description' => $record['conference_center_description'],
			'app_uuid' => self::dialplan_app_uuid,
		];

		//save, with temporary permissions for the dialplan as the GUI does
		$permissions = permissions::new();
		$permissions->add('dialplan_add', 'temp');
		$permissions->add('dialplan_edit', 'temp');
		try {
			$this->save(['conference_centers' => [$record], 'dialplans' => [$dialplan]], self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete('dialplan_add', 'temp');
			$permissions->delete('dialplan_edit', 'temp');
		}

		$this->clear_cache();
	}

	private function clear_cache(): void {
		$cache = new cache($this->settings);
		$cache->delete('dialplan:' . $this->domain_name);
	}

	private function columns(): string {
		return implode(', ', array_merge(self::read_only, array_keys(self::fields)));
	}

	private function find(string $id): array {
		$sql = "select " . $this->columns() . " from v_conference_centers ";
		$sql .= "where domain_uuid = :domain_uuid and conference_center_uuid = :conference_center_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'conference_center_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Conference center not found.');
		}
		return $row;
	}

	/**
	 * The number must not be used by an extension, a ring group or another conference center in the domain.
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
			$sql = "select count(*) from v_conference_centers where domain_uuid = :domain_uuid and conference_center_extension = :number ";
			if ($exclude_uuid !== null) {
				$sql .= "and conference_center_uuid <> :conference_center_uuid ";
				$parameters['conference_center_uuid'] = $exclude_uuid;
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

		if (isset($input['conference_center_extension']) && $input['conference_center_extension'] !== '' && !preg_match('/^[0-9]+$/', $input['conference_center_extension'])) {
			$errors['conference_center_extension'] = 'May only contain digits.';
		}
		if (isset($input['conference_center_pin_length']) && $input['conference_center_pin_length'] !== '') {
			$pin_length = (int)$input['conference_center_pin_length'];
			if ($pin_length < 1 || $pin_length > 20) {
				$errors['conference_center_pin_length'] = 'Must be between 1 and 20.';
			}
			$input['conference_center_pin_length'] = (string)$pin_length;
		}

		//the greeting must be a recording, phrase or sound the GUI offers
		if (isset($input['conference_center_greeting']) && $input['conference_center_greeting'] !== '') {
			$sounds = new sounds(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
			$sounds->sound_types = ['recordings', 'phrases', 'sounds'];
			$sounds->full_path = ['recordings'];
			$found = false;
			foreach ($sounds->get() as $type) {
				if (in_array($input['conference_center_greeting'], array_column($type, 'value'), true)) {
					$found = true;
					break;
				}
			}
			if (!$found) {
				$errors['conference_center_greeting'] = "Must be a recording (full path), a phrase ('phrase:<uuid>') or a sound file of this domain.";
			}
		}

		$this->stop_on_errors($errors);
		return $input;
	}

}

?>
