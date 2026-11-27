<?php

/**
 * /v1/paging_groups
 *
 * A paging group is an extension number that, when dialed, makes a list of
 * extensions answer automatically and play the caller over their speakers
 * (page) or lets them talk back (intercom).
 *
 *   POST /v1/paging_groups
 *   {"paging_group_name": "Sales floor", "paging_group_extension": "400",
 *    "destinations": [{"destination_number": "101"}, {"destination_number": "102"}]}
 *
 * Follows app/paging_groups/paging_group_edit.php, including the dialplan it
 * creates for the group's number (page.lua).
 *
 * Differences from the GUI:
 * - The number must not be in use by an extension, a ring group or another
 *   paging group of the domain; the GUI does not check.
 * - A destination must be the number of an extension of the domain; the GUI
 *   takes any text. Number ranges ("101-105") are not handled.
 * - Only enabled destinations are put in the dialplan, and the hangup hook
 *   is only added when paging_group_hangup_all is true. The GUI puts every
 *   destination in and adds the hook for any value that is not empty.
 * - The dialplan cache is cleared after a change, and delete also removes
 *   the destinations and the dialplan; the GUI does neither.
 * - The fields the form only shows with a permission need that permission
 *   here, and a field that is not sent keeps its value (the form saves a
 *   hidden field as empty).
 *
 * Left out: copy, and toggle (send paging_group_enabled). There is no limit
 * setting for paging groups.
 */
class api_paging_groups extends api_resource {

	const app_name = 'paging_groups';
	const app_uuid = 'bae044dd-e773-471c-a890-5220ebca3bc9';

	/**
	 * The app_uuid paging_group_edit.php gives the dialplan (it is the one
	 * of ring groups). Kept the same so a group saved here and one saved in
	 * the GUI have the same dialplan record.
	 */
	const dialplan_app_uuid = '1d61fb65-1eec-bc73-a6ee-a6203b4fe6f2';

	const types = ['page', 'intercom'];
	const announcement_sources = ['none', 'sound', 'recording'];
	const timeouts = [15, 30, 60, 90, 120, 180, 300, 600, 900];

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'paging_group_name' => ['string', null],
		'paging_group_extension' => ['string', null],
		'paging_group_type' => ['string', null],
		'paging_group_pin_number' => ['string', null],
		'paging_group_announcement_source' => ['string', null],
		'paging_group_announcement_sound' => ['string', null],
		'paging_group_announcement_recording_uuid' => ['string', null],
		'paging_group_caller_id_name' => ['string', 'paging_group_caller_id_name'],
		'paging_group_caller_id_number' => ['string', 'paging_group_caller_id_number'],
		'paging_group_delay' => ['boolean', 'paging_group_delay'],
		'paging_group_destination_status' => ['boolean', 'paging_group_destination_status'],
		'paging_group_hangup_all' => ['boolean', 'paging_group_hangup_all'],
		'paging_group_timeout' => ['integer', null],
		'paging_group_enabled' => ['boolean', null],
		'paging_group_description' => ['string', null],
	];

	const read_only = ['paging_group_uuid', 'domain_uuid', 'dialplan_uuid', 'insert_date', 'update_date'];

	const booleans = ['paging_group_delay', 'paging_group_destination_status', 'paging_group_hangup_all', 'paging_group_enabled'];

	const destination_fields = [
		'destination_number' => ['string', null],
		'destination_enabled' => ['boolean', null],
		'destination_description' => ['string', null],
	];

	/**
	 * GET /v1/paging_groups?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('paging_group_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(paging_group_name) like :search or paging_group_extension like :search or lower(paging_group_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_paging_groups " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_paging_groups " . $where;
		$sql .= "order by paging_group_extension asc, paging_group_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];

		api_response::collection(array_map([$this, 'format'], $rows), $total, $limit, $offset);
	}

	/**
	 * GET /v1/paging_groups/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('paging_group_view');
		api_response::data($this->format($this->find($id)));
	}

	/**
	 * POST /v1/paging_groups
	 */
	public function create(): void {
		$this->require_permission('paging_group_add');
		[$input, $destinations] = $this->input(null);

		$errors = [];
		foreach (['paging_group_name', 'paging_group_extension'] as $name) {
			if (!isset($input[$name]) || $input[$name] === '') {
				$errors[$name] = 'Required.';
			}
		}
		$this->stop_on_errors($errors);
		$this->check_unique($input['paging_group_extension'], null);

		//build the record with the defaults of the form
		$record = $input + [
			'paging_group_type' => 'page',
			'paging_group_announcement_source' => 'none',
			'paging_group_enabled' => 'true',
		];
		if (permission_exists('paging_group_hangup_all') && !isset($record['paging_group_hangup_all'])) {
			$record['paging_group_hangup_all'] = 'true';
		}
		$record['paging_group_uuid'] = uuid();
		$record['domain_uuid'] = $this->domain_uuid;
		$record['dialplan_uuid'] = uuid();

		$this->store($record, $destinations ?? [], $destinations ?? []);
		api_response::data($this->format($this->find($record['paging_group_uuid'])), 201);
	}

	/**
	 * PUT or PATCH /v1/paging_groups/<uuid>
	 * Only the fields that are sent are changed. If "destinations" is sent it
	 * replaces all of the group's destinations.
	 */
	public function update(string $id): void {
		$this->require_permission('paging_group_edit');
		$before = $this->find($id);
		$before['destinations'] = $this->destinations($id);
		[$input, $destinations] = $this->input($before);
		if (empty($input) && $destinations === null) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		foreach (['paging_group_name', 'paging_group_extension'] as $name) {
			if (array_key_exists($name, $input) && $input[$name] === '') {
				$errors[$name] = 'Cannot be empty.';
			}
		}
		$this->stop_on_errors($errors);
		if (isset($input['paging_group_extension']) && $input['paging_group_extension'] !== $before['paging_group_extension']) {
			$this->check_unique($input['paging_group_extension'], $id);
		}

		//the dialplan is rebuilt from the whole record
		$record = $input;
		foreach (array_keys(self::fields) as $name) {
			if (array_key_exists($name, $record)) {
				continue;
			}
			$value = $before[$name];
			if (in_array($name, self::booleans, true)) {
				$value = $value === null ? '' : ($value === true || $value === 'true' ? 'true' : 'false');
			}
			$record[$name] = (string)$value;
		}
		$record['paging_group_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		$record['dialplan_uuid'] = is_uuid($before['dialplan_uuid']) ? $before['dialplan_uuid'] : uuid();

		//replace the destinations
		if ($destinations !== null) {
			if (!empty($before['destinations'])) {
				$this->require_permission('paging_group_destination_delete');
				$array = ['paging_group_destinations' => [['paging_group_uuid' => $id, 'domain_uuid' => $this->domain_uuid]]];
				$this->delete_rows($array, [], self::app_name, self::app_uuid);
			}
			$dialed = $destinations;
		}
		else {
			$dialed = [];
			foreach ($before['destinations'] as $destination) {
				$dialed[] = ['destination_number' => (string)$destination['destination_number'], 'destination_enabled' => $destination['destination_enabled'] === false ? 'false' : 'true'];
			}
		}

		$this->store($record, $destinations ?? [], $dialed);
		api_response::data($this->format($this->find($id)));
	}

	/**
	 * DELETE /v1/paging_groups/<uuid>
	 * Removes the paging group with its destinations and dialplan.
	 */
	public function delete(string $id): void {
		$this->require_permission('paging_group_delete');
		$row = $this->find($id);

		$array = [];
		foreach (['paging_groups', 'paging_group_destinations'] as $table) {
			$array[$table][0]['paging_group_uuid'] = $id;
			$array[$table][0]['domain_uuid'] = $this->domain_uuid;
		}
		$temporary = ['paging_group_destination_delete'];
		if (is_uuid($row['dialplan_uuid'])) {
			$array['dialplans'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplans'][0]['domain_uuid'] = $this->domain_uuid;
			$array['dialplan_details'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplan_details'][0]['domain_uuid'] = $this->domain_uuid;
			$temporary[] = 'dialplan_delete';
			$temporary[] = 'dialplan_detail_delete';
		}
		$this->delete_rows($array, $temporary, self::app_name, self::app_uuid);

		$sql = "select count(*) from v_paging_groups where paging_group_uuid = :paging_group_uuid ";
		if ((int)$this->database->select($sql, ['paging_group_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The paging group could not be deleted.');
		}

		$this->clear_cache();
		api_response::send(204);
	}

	/**
	 * Save the paging group with its dialplan, then make FreeSWITCH reload
	 * the dialplan.
	 *
	 * @param array $record       The whole record; every field of the fields constant that the dialplan uses
	 * @param array $destinations Destination rows to insert
	 * @param array $dialed       All destinations of the group after the save, for the dialplan
	 */
	private function store(array $record, array $destinations, array $dialed): void {
		//destinations
		if (!empty($destinations)) {
			$this->require_permission('paging_group_destination_add');
			foreach ($destinations as $destination) {
				$destination['paging_group_destination_uuid'] = uuid();
				$destination['paging_group_uuid'] = $record['paging_group_uuid'];
				$destination['domain_uuid'] = $this->domain_uuid;
				$record['paging_group_destinations'][] = $destination;
			}
		}

		$xml = $this->dialplan_xml($record, $dialed);

		$dialplan = [
			'domain_uuid' => $this->domain_uuid,
			'dialplan_uuid' => $record['dialplan_uuid'],
			'dialplan_name' => $record['paging_group_name'],
			'dialplan_number' => $record['paging_group_extension'],
			'dialplan_context' => $this->domain_name,
			'dialplan_continue' => 'false',
			'dialplan_xml' => $xml,
			'dialplan_order' => '240',
			'dialplan_enabled' => ($record['paging_group_enabled'] ?? '') === 'false' ? 'false' : 'true',
			'dialplan_description' => $record['paging_group_description'] ?? '',
			'app_uuid' => self::dialplan_app_uuid,
		];

		//save, with temporary permissions for the dialplan
		$permissions = permissions::new();
		$permissions->add('dialplan_add', 'temp');
		$permissions->add('dialplan_edit', 'temp');
		try {
			$this->save(['paging_groups' => [$record], 'dialplans' => [$dialplan]], self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete('dialplan_add', 'temp');
			$permissions->delete('dialplan_edit', 'temp');
		}

		$this->clear_cache();
	}

	/**
	 * The dialplan xml of the group, as paging_group_edit.php builds it.
	 */
	private function dialplan_xml(array $record, array $dialed): string {
		//the numbers page.lua calls
		$numbers = [];
		foreach ($dialed as $destination) {
			if (($destination['destination_enabled'] ?? 'true') !== 'false' && preg_match('/^[0-9]{1,20}$/D', (string)$destination['destination_number'])) {
				$numbers[] = $destination['destination_number'];
			}
		}

		//the announcement played before the page: a sound file or a recording of the domain
		$source = $record['paging_group_announcement_source'] ?? 'none';
		$recording_filename = null;
		if ($source === 'sound' && ($record['paging_group_announcement_sound'] ?? '') !== '') {
			$recording_filename = '$${sounds_dir}/' . $this->xml_attribute($record['paging_group_announcement_sound']);
		}
		elseif ($source === 'recording' && is_uuid($record['paging_group_announcement_recording_uuid'] ?? '')) {
			$sql = "select recording_filename from v_recordings where domain_uuid = :domain_uuid and recording_uuid = :recording_uuid ";
			$filename = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'recording_uuid' => $record['paging_group_announcement_recording_uuid']], 'column');
			if (!empty($filename) && basename((string)$filename) === (string)$filename) {
				$recording_filename = $this->xml_attribute($this->settings->get('switch', 'recordings') . '/' . $this->domain_name . '/' . $filename);
			}
		}

		//dialplan
		$mute = ($record['paging_group_type'] ?? '') === 'intercom' ? 'false' : 'true';
		$timeout = (int)($record['paging_group_timeout'] ?? 0);
		$xml = "<extension name=\"" . $this->xml_attribute($record['paging_group_name']) . "\">\n";
		$xml .= "	<condition field=\"destination_number\" expression=\"^" . $this->xml_attribute($record['paging_group_extension']) . "\$\" >\n";
		$xml .= "		<action application=\"set\" data=\"caller_id_name=" . $this->xml_attribute($record['paging_group_caller_id_name'] ?? '') . "\" />\n";
		$xml .= "		<action application=\"set\" data=\"caller_id_number=" . $this->xml_attribute($record['paging_group_caller_id_number'] ?? '') . "\" />\n";
		$xml .= "		<action application=\"set\" data=\"pin_number=" . $this->xml_attribute($record['paging_group_pin_number'] ?? '') . "\" />\n";
		$xml .= "		<action application=\"set\" data=\"destinations=" . $this->xml_attribute(implode(',', $numbers)) . "\" />\n";
		$xml .= "		<action application=\"set\" data=\"moderator=false\" />\n";
		$xml .= "		<action application=\"set\" data=\"mute=" . $mute . "\" />\n";
		$xml .= "		<action application=\"set\" data=\"delay=" . $this->xml_attribute($record['paging_group_delay'] ?? '') . "\" />\n";
		$xml .= "		<action application=\"set\" data=\"check_destination_status=" . $this->xml_attribute($record['paging_group_destination_status'] ?? '') . "\" />\n";
		if (($record['paging_group_hangup_all'] ?? '') === 'true') {
			$xml .= "		<action application=\"set\" data=\"api_hangup_hook=conference page-\${destination_number}@\${domain_name} hup all\" />\n";
		}
		if ($timeout > 0) {
			$xml .= "		<action application=\"set\" data=\"execute_on_answer=sched_hangup +" . $timeout . " allotted_timeout\" />\n";
		}
		if ($recording_filename !== null) {
			$xml .= "		<action application=\"set\" data=\"recording_filename=" . $recording_filename . "\"/>\n";
		}
		$xml .= "		<action application=\"lua\" data=\"page.lua\" />\n";
		$xml .= "	</condition>\n";
		$xml .= "</extension>\n";
		return $xml;
	}

	/**
	 * The dialplan is in the context of the domain, as the GUI saves it.
	 */
	private function clear_cache(): void {
		$cache = new cache($this->settings);
		$cache->delete('dialplan:' . $this->domain_name);
	}

	private function columns(): string {
		return implode(', ', array_merge(self::read_only, array_keys(self::fields)));
	}

	private function find(string $id): array {
		$sql = "select " . $this->columns() . " from v_paging_groups ";
		$sql .= "where domain_uuid = :domain_uuid and paging_group_uuid = :paging_group_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'paging_group_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Paging group not found.');
		}
		return $row;
	}

	/**
	 * A database row as it is returned, with its destinations. The PIN is
	 * only given to users who may edit paging groups.
	 */
	private function format(array $row): array {
		$row['paging_group_timeout'] = is_numeric($row['paging_group_timeout']) ? (int)$row['paging_group_timeout'] : null;
		if (!permission_exists('paging_group_edit')) {
			unset($row['paging_group_pin_number']);
		}
		$row['destinations'] = $this->destinations($row['paging_group_uuid']);
		return $row;
	}

	private function destinations(string $paging_group_uuid): array {
		$sql = "select paging_group_destination_uuid, " . implode(', ', array_keys(self::destination_fields)) . " from v_paging_group_destinations ";
		$sql .= "where domain_uuid = :domain_uuid and paging_group_uuid = :paging_group_uuid ";
		$sql .= "order by destination_number asc, paging_group_destination_uuid asc ";
		$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'paging_group_uuid' => $paging_group_uuid], 'all');
		return is_array($rows) ? $rows : [];
	}

	/**
	 * The number must not be used by an extension, a ring group or another
	 * paging group in the domain.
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
			$sql = "select count(*) from v_paging_groups where domain_uuid = :domain_uuid and paging_group_extension = :number ";
			if ($exclude_uuid !== null) {
				$sql .= "and paging_group_uuid <> :paging_group_uuid ";
				$parameters['paging_group_uuid'] = $exclude_uuid;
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
	 * @param array|null $before The group as it is now, on an update
	 *
	 * @return array [fields to save, destinations or null when not sent]
	 */
	private function input(?array $before): array {
		$body = $this->request->body;
		$destinations_body = $body['destinations'] ?? null;
		$has_destinations = array_key_exists('destinations', $body);
		unset($body['destinations']);

		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);

		//everything below ends up in the dialplan; the number is used as a regular expression there, so digits only
		if (isset($input['paging_group_extension']) && $input['paging_group_extension'] !== '' && !preg_match('/^[0-9]{1,20}$/D', $input['paging_group_extension'])) {
			$errors['paging_group_extension'] = 'May only contain digits; 20 at most.';
		}
		if (isset($input['paging_group_type']) && !in_array($input['paging_group_type'], self::types, true)) {
			$errors['paging_group_type'] = 'Must be one of: ' . implode(', ', self::types) . '.';
		}
		//one PIN or several separated by commas; page.lua asks for 2 to 20 digits
		if (isset($input['paging_group_pin_number']) && $input['paging_group_pin_number'] !== '' && !preg_match('/^[0-9]{2,20}(,[0-9]{2,20})*$/D', $input['paging_group_pin_number'])) {
			$errors['paging_group_pin_number'] = 'Must be 2 to 20 digits; several PINs are separated by commas.';
		}
		if (isset($input['paging_group_caller_id_name']) && $input['paging_group_caller_id_name'] !== '' && !preg_match('/^[A-Za-z0-9 ._\-]{1,64}$/D', $input['paging_group_caller_id_name'])) {
			$errors['paging_group_caller_id_name'] = 'May only contain letters, digits, spaces and . _ -; 64 characters at most.';
		}
		if (isset($input['paging_group_caller_id_number']) && $input['paging_group_caller_id_number'] !== '' && !preg_match('/^\+?[0-9*#]{1,32}$/D', $input['paging_group_caller_id_number'])) {
			$errors['paging_group_caller_id_number'] = 'May only contain digits, * and #, with an optional leading +; 32 characters at most.';
		}
		if (isset($input['paging_group_timeout']) && $input['paging_group_timeout'] !== '' && !in_array((int)$input['paging_group_timeout'], self::timeouts, true)) {
			$errors['paging_group_timeout'] = 'Must be one of: ' . implode(', ', self::timeouts) . ', or null.';
		}

		//the announcement: the source and what it needs, taken together with what is saved
		if (isset($input['paging_group_announcement_source']) && $input['paging_group_announcement_source'] === '') {
			$input['paging_group_announcement_source'] = 'none';
		}
		$source = $input['paging_group_announcement_source'] ?? ($before['paging_group_announcement_source'] ?? 'none');
		if (isset($input['paging_group_announcement_source']) && !in_array($source, self::announcement_sources, true)) {
			$errors['paging_group_announcement_source'] = 'Must be one of: ' . implode(', ', self::announcement_sources) . '.';
		}
		$sound = $input['paging_group_announcement_sound'] ?? '';
		if ($sound !== '') {
			if (!preg_match('#^[A-Za-z0-9_.\-]+(/[A-Za-z0-9_.\-]+)*$#D', $sound) || strpos($sound, '..') !== false || !$this->sound_exists($sound)) {
				$errors['paging_group_announcement_sound'] = 'Not a sound file of the switch, for example ivr/ivr-welcome.wav.';
			}
		}
		$recording_uuid = $input['paging_group_announcement_recording_uuid'] ?? '';
		if ($recording_uuid !== '') {
			$sql = "select count(*) from v_recordings where domain_uuid = :domain_uuid and recording_uuid = :recording_uuid ";
			if (!is_uuid($recording_uuid) || (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'recording_uuid' => $recording_uuid], 'column') === 0) {
				$errors['paging_group_announcement_recording_uuid'] = 'No recording with this uuid in this domain.';
			}
		}
		if ($source === 'sound' && ($input['paging_group_announcement_sound'] ?? ($before['paging_group_announcement_sound'] ?? '')) == '') {
			$errors['paging_group_announcement_sound'] = $errors['paging_group_announcement_sound'] ?? "Required when paging_group_announcement_source is 'sound'.";
		}
		if ($source === 'recording' && ($input['paging_group_announcement_recording_uuid'] ?? ($before['paging_group_announcement_recording_uuid'] ?? '')) == '') {
			$errors['paging_group_announcement_recording_uuid'] = $errors['paging_group_announcement_recording_uuid'] ?? "Required when paging_group_announcement_source is 'recording'.";
		}

		//destinations: the extensions that are paged
		$destinations = null;
		if ($has_destinations) {
			if (!is_array($destinations_body) || !array_is_list($destinations_body)) {
				$errors['destinations'] = 'Must be a list.';
			}
			elseif (count($destinations_body) > 200) {
				$errors['destinations'] = 'At most 200 destinations.';
			}
			else {
				$destinations = [];
				$seen = [];
				foreach ($destinations_body as $i => $destination_body) {
					if (!is_array($destination_body) || array_is_list($destination_body)) {
						$errors["destinations[$i]"] = 'Must be an object.';
						continue;
					}
					$destination_errors = [];
					$destination = $this->convert($destination_body, self::destination_fields, ['paging_group_destination_uuid'], $destination_errors);
					foreach ($destination_errors as $name => $message) {
						$errors["destinations[$i].$name"] = $message;
					}
					$number = $destination['destination_number'] ?? '';
					if (!preg_match('/^[0-9]{1,20}$/D', $number)) {
						$errors["destinations[$i].destination_number"] = 'Required. The number of an extension; digits only.';
						continue;
					}
					$sql = "select count(*) from v_extensions where domain_uuid = :domain_uuid and (extension = :number or number_alias = :number) ";
					if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'number' => $number], 'column') === 0) {
						$errors["destinations[$i].destination_number"] = 'Not an extension in this domain.';
						continue;
					}
					if (isset($seen[$number])) {
						$errors["destinations[$i].destination_number"] = 'This number is in the list more than once.';
						continue;
					}
					$seen[$number] = true;
					if (($destination['destination_enabled'] ?? '') === '') {
						$destination['destination_enabled'] = 'true';
					}
					$destinations[] = $destination;
				}
			}
		}

		$this->stop_on_errors($errors);
		return [$input, $destinations];
	}

	/**
	 * Is the sound one of the list the edit page offers?
	 */
	private function sound_exists(string $sound): bool {
		$sounds = new sounds(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
		$sounds->sound_types = ['sounds'];
		$list = $sounds->get();
		foreach ($list['sounds'] ?? [] as $row) {
			if (($row['value'] ?? $row) === $sound) {
				return true;
			}
		}
		return false;
	}

}

?>
