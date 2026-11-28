<?php

/**
 * /v1/voicemails
 *
 * A voicemail box is normally created and deleted with its extension
 * (api_extensions). A box can also be created here for a number that has no
 * extension, such as a general mailbox, and deleted here on its own.
 *
 *   POST /v1/voicemails
 *   {"voicemail_id": "500", "voicemail_mail_to": "info@example.com"}
 *
 * Follows app/voicemails/voicemail_edit.php, voicemail::voicemail_delete()
 * and the voicemail part of app/extensions/extension_edit.php. Voicemail
 * options, forward destinations and the greeting are not handled here (the
 * greeting is set through api_voicemail_greetings).
 */
class api_voicemails extends api_resource {

	const app_name = 'voicemail';
	const app_uuid = 'b523c2d2-64cd-46f1-9520-ca4b4098e044';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'voicemail_password' => ['string', null],
		'voicemail_mail_to' => ['string', null],
		'voicemail_file' => ['string', 'voicemail_file'],
		'voicemail_local_after_email' => ['boolean', 'voicemail_local_after_email'],
		'voicemail_transcription_enabled' => ['boolean', 'voicemail_transcription_enabled'],
		'voicemail_tutorial' => ['boolean', null],
		'voicemail_enabled' => ['boolean', null],
		'voicemail_description' => ['string', null],
	];

	const read_only = ['voicemail_uuid', 'domain_uuid', 'voicemail_id', 'insert_date', 'update_date'];

	/**
	 * GET /v1/voicemails?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_access('voicemail_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (voicemail_id like :search or lower(voicemail_mail_to) like :search or lower(voicemail_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_voicemails " . $where, $parameters, 'column');
		$sql = "select " . implode(', ', $this->columns()) . " from v_voicemails " . $where;
		$sql .= "order by voicemail_id asc, voicemail_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');

		api_response::collection(is_array($rows) ? $rows : [], $total, $limit, $offset);
	}

	/**
	 * GET /v1/voicemails/<uuid>
	 */
	public function show(string $id): void {
		$this->require_access('voicemail_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/voicemails
	 * "voicemail_id" is the number of the box. The PIN is generated when
	 * "voicemail_password" is not sent, and is always in the response.
	 */
	public function create(): void {
		$this->require_access('voicemail_add');
		$body = $this->request->body;
		$voicemail_id = $body['voicemail_id'] ?? null;
		unset($body['voicemail_id']);
		$this->input($body);

		if (is_int($voicemail_id)) {
			$voicemail_id = (string)$voicemail_id;
		}
		if (!is_string($voicemail_id) || !ctype_digit($voicemail_id) || strlen($voicemail_id) > 20) {
			$this->stop_on_errors(['voicemail_id' => 'Required. Digits only, 20 at most.']);
		}
		$sql = "select count(*) from v_voicemails where domain_uuid = :domain_uuid and voicemail_id = :voicemail_id ";
		if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'voicemail_id' => $voicemail_id], 'column') !== 0) {
			throw new api_exception(409, 'conflict', "Voicemail box '$voicemail_id' already exists.");
		}

		$record = $this->record($voicemail_id, $body, '');
		$this->save(['voicemails' => [$record]], self::app_name, self::app_uuid);
		$this->make_directory($voicemail_id);

		//a new box always returns its PIN
		$row = $this->find($record['voicemail_uuid']);
		$row['voicemail_password'] = $record['voicemail_password'];
		api_response::data($row, 201);
	}

	/**
	 * PUT or PATCH /v1/voicemails/<uuid>
	 * Only the fields that are sent are changed.
	 */
	public function update(string $id): void {
		$this->require_access('voicemail_edit');
		$this->find($id);
		$input = $this->input($this->request->body);
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}
		if (array_key_exists('voicemail_password', $input) && $input['voicemail_password'] === '') {
			throw new api_exception(422, 'validation_failed', "The 'voicemail_password' field cannot be empty.");
		}

		$record = $input;
		$record['voicemail_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		$this->save(['voicemails' => [$record]], self::app_name, self::app_uuid);

		api_response::data($this->find($id));
	}

	/**
	 * DELETE /v1/voicemails/<uuid>
	 * Removes the box with its options, messages, greetings and files. An
	 * extension with the same number is not changed.
	 */
	public function delete(string $id): void {
		$this->require_access('voicemail_delete');
		$row = $this->find($id);
		$this->remove_boxes([$id => (string)$row['voicemail_id']]);

		$sql = "select count(*) from v_voicemails where voicemail_uuid = :voicemail_uuid ";
		if ((int)$this->database->select($sql, ['voicemail_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The voicemail box could not be deleted.');
		}
		api_response::send(204);
	}

	/**
	 * Build the record for a new voicemail box, with the
	 * defaults the GUI uses. If a box with the number already exists in the
	 * domain it is reused.
	 *
	 * @param string $voicemail_id The extension number or alias
	 * @param array  $body         Optional fields from the request
	 * @param string $description  The description when the request has none
	 */
	public function record(string $voicemail_id, array $body, string $description): array {
		$input = $this->input($body);

		$sql = "select voicemail_uuid from v_voicemails where domain_uuid = :domain_uuid and voicemail_id = :voicemail_id ";
		$voicemail_uuid = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'voicemail_id' => $voicemail_id], 'column');
		$exists = is_uuid($voicemail_uuid);
		if ($exists) {
			$this->require_permission('voicemail_edit');
		}

		$defaults = [
			'voicemail_mail_to' => '',
			'voicemail_file' => $this->settings->get('voicemail', 'voicemail_file', 'attach'),
			'voicemail_local_after_email' => $this->settings->get('voicemail', 'keep_local', true) ? 'true' : 'false',
			'voicemail_transcription_enabled' => $this->settings->get('voicemail', 'transcription_enabled_default', false) ? 'true' : 'false',
			'voicemail_tutorial' => $exists ? 'false' : 'true',
			'voicemail_enabled' => $this->settings->get('voicemail', 'enabled_default', true) ? 'true' : 'false',
			'voicemail_description' => $description,
		];
		$record = $input + $defaults;
		if (empty($record['voicemail_password'])) {
			$record['voicemail_password'] = generate_password((int)$this->settings->get('voicemail', 'password_length', 6), 1);
		}
		$record['voicemail_uuid'] = $exists ? $voicemail_uuid : uuid();
		$record['domain_uuid'] = $this->domain_uuid;
		$record['voicemail_id'] = $voicemail_id;
		return $record;
	}

	/**
	 * Create the directory FreeSWITCH stores the box's messages in.
	 */
	public function make_directory(string $voicemail_id): void {
		$directory = $this->directory($voicemail_id);
		if (!file_exists($directory) && !@mkdir($directory, 0770, true)) {
			error_log('api: unable to create ' . $directory);
		}
	}

	/**
	 * Delete the voicemail boxes with these numbers in the current domain,
	 * with their options, messages, greetings and files, as
	 * voicemail::voicemail_delete() does.
	 *
	 * @param array $voicemail_ids Numeric voicemail ids
	 */
	public function remove(array $voicemail_ids): void {
		$boxes = [];
		foreach (array_unique($voicemail_ids) as $voicemail_id) {
			if (!is_numeric($voicemail_id)) {
				continue;
			}
			$sql = "select voicemail_uuid from v_voicemails where domain_uuid = :domain_uuid and voicemail_id = :voicemail_id ";
			$voicemail_uuid = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'voicemail_id' => (string)$voicemail_id], 'column');
			if (is_uuid($voicemail_uuid)) {
				$boxes[$voicemail_uuid] = (string)$voicemail_id;
			}
		}
		$this->remove_boxes($boxes);
	}

	/**
	 * Delete boxes of the current domain.
	 *
	 * @param array $boxes voicemail_uuid => voicemail_id
	 */
	private function remove_boxes(array $boxes): void {
		$array = [];
		$x = 0;
		foreach ($boxes as $voicemail_uuid => $voicemail_id) {
			//remove the message and greeting files; a number that is not numeric has no directory
			if (is_numeric($voicemail_id)) {
				$directory = $this->directory($voicemail_id);
				if (is_dir($directory)) {
					foreach (glob($directory . '/*.*') ?: [] as $file) {
						@unlink($file);
					}
					@rmdir($directory);
				}
				$array['voicemail_greetings'][$x]['voicemail_id'] = $voicemail_id;
				$array['voicemail_greetings'][$x]['domain_uuid'] = $this->domain_uuid;
			}

			//build the delete array
			foreach (['voicemails', 'voicemail_options', 'voicemail_messages', 'voicemail_destinations'] as $table) {
				$array[$table][$x]['voicemail_uuid'] = $voicemail_uuid;
				$array[$table][$x]['domain_uuid'] = $this->domain_uuid;
			}
			$x++;
			$array['voicemail_destinations'][$x]['voicemail_uuid_copy'] = $voicemail_uuid;
			$array['voicemail_destinations'][$x]['domain_uuid'] = $this->domain_uuid;
			$x++;
		}
		if (!empty($array)) {
			$temporary = ['voicemail_option_delete', 'voicemail_message_delete', 'voicemail_destination_delete', 'voicemail_greeting_delete'];
			$this->delete_rows($array, $temporary, self::app_name, self::app_uuid);
		}
	}

	/**
	 * The API works on every box in the domain, so it needs the domain-wide
	 * voicemail permission as well as the action's own permission.
	 */
	private function require_access(string $permission): void {
		$this->require_permission($permission);
		$this->require_permission('voicemail_domain');
	}

	private function directory(string $voicemail_id): string {
		return $this->settings->get('switch', 'voicemail', '/var/lib/freeswitch/storage/voicemail') . '/default/' . $this->domain_name . '/' . $voicemail_id;
	}

	/**
	 * Columns the user may read; the password needs voicemail_edit.
	 */
	private function columns(): array {
		$columns = array_merge(self::read_only, array_keys(self::fields));
		if (!permission_exists('voicemail_edit')) {
			$columns = array_values(array_diff($columns, ['voicemail_password']));
		}
		return $columns;
	}

	private function find(string $id): array {
		$sql = "select " . implode(', ', $this->columns()) . " from v_voicemails ";
		$sql .= "where domain_uuid = :domain_uuid and voicemail_uuid = :voicemail_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'voicemail_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Voicemail not found.');
		}
		return $row;
	}

	/**
	 * Validate fields and return the ones to save.
	 */
	private function input(array $body): array {
		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);
		if (isset($input['voicemail_password']) && $input['voicemail_password'] !== '' && !ctype_digit($input['voicemail_password'])) {
			$errors['voicemail_password'] = 'Must contain digits only.';
		}
		if (isset($input['voicemail_mail_to'])) {
			$input['voicemail_mail_to'] = str_replace(' ', '', $input['voicemail_mail_to']);
		}
		if (isset($input['voicemail_file']) && !in_array($input['voicemail_file'], ['', 'link', 'attach'], true)) {
			$errors['voicemail_file'] = "Must be 'attach', 'link' or empty (listen by phone only).";
		}
		$this->stop_on_errors($errors);
		return $input;
	}

}

?>
