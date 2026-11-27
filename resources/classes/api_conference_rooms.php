<?php

/**
 * /v1/conference_rooms
 *
 * A conference room belongs to a conference center. Callers dial the
 * conference center's number and enter the room's moderator or participant
 * PIN to join it.
 *
 *   POST /v1/conference_rooms
 *   {"conference_center_uuid": "<uuid>", "conference_room_name": "Board"}
 *
 *   GET /v1/conference_rooms?conference_center_uuid=<uuid>
 *
 * Follows app/conference_centers/conference_room_edit.php. A room has no
 * dialplan of its own; FreeSWITCH reads the rooms from the database on each
 * call. As in the GUI the user who creates a room is assigned to it. Other
 * user assignments (v_conference_room_users) are not handled; they are only
 * removed together with their room. Conference sessions and recordings are
 * not handled, and the "recording started" announcement the GUI plays into a
 * running conference when a room is saved with record on is not sent. The
 * GUI has no limit setting for conference rooms, so none is enforced.
 */
class api_conference_rooms extends api_resource {

	const app_name = 'conference_centers';
	const app_uuid = '8d083f5a-f726-42a8-9ffa-8d28f848f10e';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'conference_center_uuid' => ['string', null],
		'conference_room_name' => ['string', null],
		'moderator_pin' => ['string', null],
		'participant_pin' => ['string', null],
		'profile' => ['string', 'conference_room_profile'],
		'record' => ['boolean', 'conference_room_record'],
		'max_members' => ['integer', 'conference_room_max_members'],
		'start_datetime' => ['string', null],
		'stop_datetime' => ['string', null],
		'wait_mod' => ['boolean', 'conference_room_wait_mod'],
		'moderator_endconf' => ['boolean', 'conference_room_moderator_endconf'],
		'announce_name' => ['boolean', 'conference_room_announce_name'],
		'announce_count' => ['boolean', 'conference_room_announce_count'],
		'announce_recording' => ['boolean', 'conference_room_announce_recording'],
		'mute' => ['boolean', 'conference_room_mute'],
		'sounds' => ['boolean', 'conference_room_sounds'],
		'email_address' => ['string', 'conference_room_email_address'],
		'account_code' => ['string', 'conference_room_account_code'],
		'enabled' => ['boolean', 'conference_room_enabled'],
		'description' => ['string', null],
	];

	const read_only = ['conference_room_uuid', 'domain_uuid', 'created', 'created_by', 'insert_date', 'update_date'];

	/**
	 * The values of the GUI form for a new room
	 */
	const defaults = [
		'profile' => 'default',
		'record' => 'false',
		'max_members' => '0',
		'wait_mod' => 'true',
		'moderator_endconf' => 'false',
		'announce_name' => 'true',
		'announce_count' => 'true',
		'announce_recording' => 'true',
		'mute' => 'false',
		'sounds' => 'false',
		'enabled' => 'true',
	];

	/**
	 * GET /v1/conference_rooms?limit=50&offset=0&search=&conference_center_uuid=
	 */
	public function index(): void {
		$this->require_permission('conference_room_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$parameters = [];
		$where = $this->scope($parameters);
		$conference_center_uuid = $this->request->query['conference_center_uuid'] ?? '';
		if ($conference_center_uuid !== '') {
			if (!is_string($conference_center_uuid) || !is_uuid($conference_center_uuid)) {
				throw new api_exception(400, 'invalid_parameter', "The 'conference_center_uuid' parameter must be a uuid.");
			}
			$where .= "and r.conference_center_uuid = :conference_center_uuid ";
			$parameters['conference_center_uuid'] = $conference_center_uuid;
		}
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(r.conference_room_name) like :search or lower(r.account_code) like :search or lower(r.description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_conference_rooms as r " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_conference_rooms as r " . $where;
		$sql .= "order by r.conference_room_name asc, r.conference_room_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');

		api_response::collection(is_array($rows) ? $rows : [], $total, $limit, $offset);
	}

	/**
	 * GET /v1/conference_rooms/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('conference_room_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/conference_rooms
	 * PINs that are not sent are generated with the conference center's PIN length.
	 */
	public function create(): void {
		$this->require_permission('conference_room_add');
		$input = $this->input();

		if (!isset($input['conference_center_uuid']) || $input['conference_center_uuid'] === '') {
			throw new api_exception(422, 'validation_failed', 'One or more fields are invalid.', ['conference_center_uuid' => 'Required.']);
		}
		$pin_length = $this->pin_length($input['conference_center_uuid']);

		//build the record with the defaults of the GUI form
		$row = $input;
		foreach (self::defaults as $name => $default) {
			if (!isset($row[$name]) || $row[$name] === '') {
				$row[$name] = $default;
			}
		}
		if (!array_key_exists('profile', $input) || $input['profile'] === '') {
			$this->check_profile($row['profile']);
		}

		//pin numbers
		$row['moderator_pin'] = $input['moderator_pin'] ?? '';
		$row['participant_pin'] = $input['participant_pin'] ?? '';
		if ($row['moderator_pin'] === '') {
			$row['moderator_pin'] = $this->generate_pin($pin_length, null, [$row['participant_pin']]);
		}
		if ($row['participant_pin'] === '') {
			$row['participant_pin'] = $this->generate_pin($pin_length, null, [$row['moderator_pin']]);
		}
		$this->check_pins($row['moderator_pin'], $row['participant_pin'], $pin_length, null);

		$row['conference_room_uuid'] = uuid();
		$row['domain_uuid'] = $this->domain_uuid;
		$row['created'] = 'now()';
		$row['created_by'] = $this->user_uuid;
		$array = ['conference_rooms' => [$row]];

		//assign the user to the conference room, as the GUI does
		$temporary = [];
		if (is_uuid($this->user_uuid)) {
			$array['conference_room_users'][0] = [
				'conference_room_user_uuid' => uuid(),
				'domain_uuid' => $this->domain_uuid,
				'conference_room_uuid' => $row['conference_room_uuid'],
				'user_uuid' => $this->user_uuid,
			];
			$temporary[] = 'conference_room_user_add';
		}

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

		//a new room always returns its PINs, as they may have been generated
		api_response::data($this->find($row['conference_room_uuid'], true), 201);
	}

	/**
	 * PUT or PATCH /v1/conference_rooms/<uuid>
	 * Only the fields that are sent are changed. A PIN that is sent empty is
	 * replaced with a generated one.
	 */
	public function update(string $id): void {
		$this->require_permission('conference_room_edit');
		$before = $this->find($id, true);
		$input = $this->input();
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		foreach ($input as $name => $value) {
			if ($value === '' && (in_array($name, ['conference_center_uuid', 'profile'], true) || self::fields[$name][0] === 'boolean')) {
				$errors[$name] = 'Cannot be empty.';
			}
		}
		$this->stop_on_errors($errors);

		//pin numbers
		if (array_key_exists('moderator_pin', $input) || array_key_exists('participant_pin', $input)) {
			$pin_length = $this->pin_length($input['conference_center_uuid'] ?? (string)$before['conference_center_uuid']);
			$moderator_pin = $input['moderator_pin'] ?? (string)$before['moderator_pin'];
			$participant_pin = $input['participant_pin'] ?? (string)$before['participant_pin'];
			if ($moderator_pin === '') {
				$moderator_pin = $this->generate_pin($pin_length, $id, [$participant_pin]);
			}
			if ($participant_pin === '') {
				$participant_pin = $this->generate_pin($pin_length, $id, [$moderator_pin]);
			}
			$this->check_pins($moderator_pin, $participant_pin, $pin_length, $id);
			$input['moderator_pin'] = $moderator_pin;
			$input['participant_pin'] = $participant_pin;
		}

		$row = $input;
		$row['conference_room_uuid'] = $id;
		$row['domain_uuid'] = $this->domain_uuid;
		$this->save(['conference_rooms' => [$row]], self::app_name, self::app_uuid);

		api_response::data($this->find($id));
	}

	/**
	 * DELETE /v1/conference_rooms/<uuid>
	 * Removes the room with its user assignments.
	 */
	public function delete(string $id): void {
		$this->require_permission('conference_room_delete');
		$this->find($id);

		$array = [];
		$array['conference_rooms'][0]['conference_room_uuid'] = $id;
		$array['conference_rooms'][0]['domain_uuid'] = $this->domain_uuid;
		$array['conference_room_users'][0]['conference_room_uuid'] = $id;
		$array['conference_room_users'][0]['domain_uuid'] = $this->domain_uuid;
		$this->delete_rows($array, ['conference_room_user_delete'], self::app_name, self::app_uuid);

		$sql = "select count(*) from v_conference_rooms where conference_room_uuid = :conference_room_uuid ";
		if ((int)$this->database->select($sql, ['conference_room_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The conference room could not be deleted.');
		}

		api_response::send(204);
	}

	private function columns(bool $all = false): string {
		$columns = array_merge(self::read_only, array_keys(self::fields));
		//the PINs are only for users who may edit conference rooms
		if (!$all && !permission_exists('conference_room_edit')) {
			$columns = array_values(array_diff($columns, ['moderator_pin', 'participant_pin']));
		}
		return 'r.' . implode(', r.', $columns);
	}

	/**
	 * The where clause for the rooms this user may see: all of the domain, or
	 * only the assigned ones, as in the conference_centers class.
	 */
	private function scope(array &$parameters): string {
		$where = "where r.domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		if (!permission_exists('conference_room_view_all')) {
			$where .= "and exists (select 1 from v_conference_room_users as u where u.conference_room_uuid = r.conference_room_uuid and u.user_uuid = :user_uuid) ";
			$parameters['user_uuid'] = $this->user_uuid;
		}
		return $where;
	}

	private function find(string $id, bool $all = false): array {
		$parameters = [];
		$sql = "select " . $this->columns($all) . " from v_conference_rooms as r " . $this->scope($parameters);
		$sql .= "and r.conference_room_uuid = :conference_room_uuid ";
		$parameters['conference_room_uuid'] = $id;
		$row = $this->database->select($sql, $parameters, 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Conference room not found.');
		}
		return $row;
	}

	/**
	 * Get the PIN length of a conference center of this domain; 422 when it does not exist.
	 */
	private function pin_length(string $conference_center_uuid): int {
		$sql = "select conference_center_uuid, conference_center_pin_length from v_conference_centers ";
		$sql .= "where domain_uuid = :domain_uuid and conference_center_uuid = :conference_center_uuid ";
		$row = is_uuid($conference_center_uuid) ? $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'conference_center_uuid' => $conference_center_uuid], 'row') : null;
		if (empty($row) || !is_array($row)) {
			throw new api_exception(422, 'validation_failed', 'One or more fields are invalid.', ['conference_center_uuid' => 'Must be the uuid of a conference center in this domain.']);
		}
		$pin_length = (int)$row['conference_center_pin_length'];
		return ($pin_length < 1 || $pin_length > 20) ? 9 : $pin_length;
	}

	/**
	 * Is the PIN used by a room in the domain, other than the given room?
	 */
	private function pin_in_use(string $pin, ?string $exclude_uuid): bool {
		$sql = "select count(*) from v_conference_rooms where domain_uuid = :domain_uuid ";
		$sql .= "and (moderator_pin = :pin or participant_pin = :pin) ";
		$parameters = ['domain_uuid' => $this->domain_uuid, 'pin' => $pin];
		if ($exclude_uuid !== null) {
			$sql .= "and conference_room_uuid <> :conference_room_uuid ";
			$parameters['conference_room_uuid'] = $exclude_uuid;
		}
		return (int)$this->database->select($sql, $parameters, 'column') !== 0;
	}

	/**
	 * Make a PIN that no room in the domain uses.
	 */
	private function generate_pin(int $length, ?string $exclude_uuid, array $taken): string {
		for ($i = 0; $i < 50; $i++) {
			$pin = generate_password($length, 1);
			if (!in_array($pin, $taken, true) && !$this->pin_in_use($pin, $exclude_uuid)) {
				return $pin;
			}
		}
		throw new api_exception(500, 'pin_failed', 'A free PIN could not be generated. Increase the PIN length of the conference center.');
	}

	/**
	 * The checks the GUI makes: both PINs unique in the domain, different
	 * from each other and at least as long as the conference center asks.
	 */
	private function check_pins(string $moderator_pin, string $participant_pin, int $pin_length, ?string $exclude_uuid): void {
		$errors = [];
		foreach (['moderator_pin' => $moderator_pin, 'participant_pin' => $participant_pin] as $name => $pin) {
			if (strlen($pin) < $pin_length) {
				$errors[$name] = 'Must be at least ' . $pin_length . ' digits, the PIN length of the conference center.';
			}
			elseif ($this->pin_in_use($pin, $exclude_uuid)) {
				$errors[$name] = 'Already in use by a conference room. Choose another PIN.';
			}
		}
		if ($moderator_pin === $participant_pin && !isset($errors['participant_pin'])) {
			$errors['participant_pin'] = 'Must be different from the moderator PIN.';
		}
		if (!empty($errors)) {
			$status = in_array('Already in use by a conference room. Choose another PIN.', $errors, true) ? 409 : 422;
			throw new api_exception($status, $status === 409 ? 'conflict' : 'validation_failed', 'One or more fields are invalid.', $errors);
		}
	}

	/**
	 * The profile must be one the GUI offers: enabled and not the sla profile.
	 */
	private function check_profile(string $profile): void {
		$sql = "select count(*) from v_conference_profiles ";
		$sql .= "where profile_enabled = true and profile_name <> 'sla' and profile_name = :profile_name ";
		if ((int)$this->database->select($sql, ['profile_name' => $profile], 'column') === 0) {
			throw new api_exception(422, 'validation_failed', 'One or more fields are invalid.', ['profile' => 'Must be the name of an enabled conference profile.']);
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
			'moderator_pin' => ['/^[0-9]{1,30}$/', 'May only contain digits, at most 30.'],
			'participant_pin' => ['/^[0-9]{1,30}$/', 'May only contain digits, at most 30.'],
			'account_code' => ['/^[A-Za-z0-9._@\-]+$/', 'May only contain letters, digits, dot, underscore, @ and dash.'],
		];
		foreach ($formats as $name => [$pattern, $message]) {
			if (isset($input[$name]) && $input[$name] !== '' && !preg_match($pattern, $input[$name])) {
				$errors[$name] = $message;
			}
		}
		foreach (['start_datetime', 'stop_datetime'] as $name) {
			if (isset($input[$name]) && $input[$name] !== '') {
				$datetime = DateTime::createFromFormat('!Y-m-d H:i', $input[$name]);
				if ($datetime === false || $datetime->format('Y-m-d H:i') !== $input[$name]) {
					$errors[$name] = "Must be a date and time in the form 'YYYY-MM-DD HH:MM'.";
				}
			}
		}
		if (isset($input['email_address']) && $input['email_address'] !== '' && !valid_email($input['email_address'])) {
			$errors['email_address'] = 'Must be a valid email address.';
		}
		$this->stop_on_errors($errors);

		if (isset($input['profile']) && $input['profile'] !== '') {
			$this->check_profile($input['profile']);
		}
		if (isset($input['conference_center_uuid']) && $input['conference_center_uuid'] !== '') {
			$this->pin_length($input['conference_center_uuid']);
		}
		return $input;
	}

}

?>
