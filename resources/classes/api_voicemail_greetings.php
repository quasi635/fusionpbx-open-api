<?php

/**
 * /v1/voicemail_greetings
 *
 * The recorded greetings of a voicemail box (greeting_1.wav to greeting_9.wav
 * in the directory of the box) and which one the box plays
 * (v_voicemails.greeting_id).
 *
 * Follows app/voicemail_greetings/voicemail_greetings.php (list, upload,
 * download, select, delete), the name and description of
 * voicemail_greeting_edit.php and voicemail_greetings::delete().
 *
 * As on the GUI page, a user needs voicemail_view or must have the box's
 * extension assigned. The GUI only checks that on the list; here it applies
 * to every action.
 *
 * Left out: making a greeting from text (text to speech), transcribing a
 * greeting, and replacing the audio of an existing greeting (delete it and
 * upload a new one).
 */
class api_voicemail_greetings extends api_resource {

	const app_name = 'voicemail_greetings';
	const app_uuid = 'e4b4fbee-9e4d-8e46-3810-91ba663db0c2';

	/**
	 * Fields of an update: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'greeting_name' => ['string', 'voicemail_greeting_edit'],
		'greeting_description' => ['string', 'voicemail_greeting_edit'],
		'selected' => ['boolean', null],
	];

	/**
	 * Fields of the data part of an upload
	 */
	const create_fields = [
		'voicemail_uuid' => ['string', null],
		'greeting_id' => ['integer', null],
		'greeting_name' => ['string', null],
		'greeting_description' => ['string', null],
		'selected' => ['boolean', null],
	];

	const read_only = [
		'voicemail_greeting_uuid', 'domain_uuid', 'voicemail_uuid', 'voicemail_id', 'greeting_id', 'greeting_filename',
		'file_exists', 'file_type', 'file_size', 'file_storage', 'insert_date', 'update_date',
	];

	/**
	 * The permission that gives access to the greetings of every box of the
	 * domain, as on voicemail_greetings.php
	 */
	const all_boxes_permission = 'voicemail_view';

	const extensions = ['wav', 'mp3', 'ogg'];

	/**
	 * A box has greetings 1 to 9
	 */
	const maximum = 9;

	/**
	 * GET /v1/voicemail_greetings?voicemail_uuid=<uuid>&limit=50&offset=0
	 */
	public function index(): void {
		$this->require_permission('voicemail_greeting_view');
		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, 1000000);

		$voicemail_uuid = $this->request->query['voicemail_uuid'] ?? '';
		if (!is_string($voicemail_uuid) || !is_uuid($voicemail_uuid)) {
			throw new api_exception(400, 'invalid_parameter', "The 'voicemail_uuid' parameter is required and must be a UUID.");
		}
		$box = $this->messages()->box('voicemail_uuid', $voicemail_uuid, self::all_boxes_permission);

		$where = "where domain_uuid = :domain_uuid and voicemail_id = :voicemail_id ";
		$parameters = ['domain_uuid' => $this->domain_uuid, 'voicemail_id' => $box['voicemail_id']];
		$total = (int)$this->database->select("select count(*) from v_voicemail_greetings " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_voicemail_greetings " . $where;
		$sql .= "order by greeting_id asc, voicemail_greeting_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');

		$data = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			$data[] = $this->output($row, $box);
		}
		api_response::collection($data, $total, $limit, $offset);
	}

	/**
	 * GET /v1/voicemail_greetings/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('voicemail_greeting_view');
		[$row, $box] = $this->find($id);
		api_response::data($this->output($row, $box));
	}

	/**
	 * GET /v1/voicemail_greetings/<uuid>/file
	 */
	public function member_get(string $id, string $name): void {
		if ($name !== 'file') {
			throw new api_exception(404, 'not_found', 'Resource not found.');
		}
		$this->require_permission('voicemail_greeting_view');
		if (!permission_exists('voicemail_greeting_play') && !permission_exists('voicemail_greeting_download')) {
			throw new api_exception(403, 'forbidden', "This user does not have the 'voicemail_greeting_download' permission.");
		}
		[$row, $box] = $this->find($id);
		$filename = $this->filename($row);
		if ($filename === null) {
			throw new api_exception(404, 'not_found', 'File not found.');
		}
		$content_type = api_response::audio_type(pathinfo($filename, PATHINFO_EXTENSION));

		//the audio is in the database when the voicemail storage type is base64
		if ($this->settings->get('voicemail', 'storage_type', '') == 'base64') {
			$sql = "select greeting_base64 from v_voicemail_greetings ";
			$sql .= "where domain_uuid = :domain_uuid and voicemail_greeting_uuid = :voicemail_greeting_uuid ";
			$base64 = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'voicemail_greeting_uuid' => $row['voicemail_greeting_uuid']], 'column');
			if (is_string($base64) && $base64 !== '') {
				$content = base64_decode($base64, false);
				unset($base64);
				if ($content === false || $content === '') {
					throw new api_exception(404, 'not_found', 'File not found.');
				}
				$this->messages()->send_content($content, $content_type, $filename);
			}
		}

		//otherwise it is a file in the directory of the box
		$directory = $this->messages()->directory((string)$box['voicemail_id']);
		if ($directory === null) {
			throw new api_exception(404, 'not_found', 'File not found.');
		}
		$path = $this->file_within($directory . '/' . $filename, $this->messages()->domain_directory());
		api_response::file($path, $content_type, $filename);
	}

	/**
	 * POST /v1/voicemail_greetings (multipart/form-data: file and data)
	 * Uploads a greeting as the upload on voicemail_greetings.php does.
	 */
	public function create(): void {
		$this->require_permission('voicemail_greeting_view');
		$this->require_permission('voicemail_greeting_upload');

		//the fields
		$errors = [];
		$ignore = array_values(array_diff(self::read_only, array_keys(self::create_fields)));
		$input = $this->convert($this->request->body, self::create_fields, $ignore, $errors);
		if (!isset($input['voicemail_uuid']) || !is_uuid($input['voicemail_uuid'])) {
			$errors['voicemail_uuid'] = 'Required; the UUID of the voicemail box.';
		}
		if (isset($input['greeting_id']) && $input['greeting_id'] !== '' && ((int)$input['greeting_id'] < 1 || (int)$input['greeting_id'] > self::maximum)) {
			$errors['greeting_id'] = 'Must be 1 to ' . self::maximum . '.';
		}
		if (isset($input['greeting_name'])) {
			$input['greeting_name'] = str_replace("'", '', $input['greeting_name']);
		}
		$this->stop_on_errors($errors);

		//the box and its directory
		$box = $this->messages()->box('voicemail_uuid', $input['voicemail_uuid'], self::all_boxes_permission);
		$voicemail_id = (string)$box['voicemail_id'];
		$directory = $this->messages()->directory($voicemail_id);
		if ($directory === null) {
			throw new api_exception(422, 'validation_failed', 'The number of this voicemail box is not numeric, so it cannot have greetings.');
		}

		//the file
		$file = $this->uploaded_audio('file', self::extensions);

		//the greeting ids in use, by a row or by a file
		$sql = "select greeting_id from v_voicemail_greetings where domain_uuid = :domain_uuid and voicemail_id = :voicemail_id ";
		$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'voicemail_id' => $voicemail_id], 'all');
		$used = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			$used[(int)$row['greeting_id']] = true;
		}
		if (count(is_array($rows) ? $rows : []) >= self::maximum) {
			throw new api_exception(409, 'limit_reached', 'A voicemail box can have at most ' . self::maximum . ' greetings.');
		}
		for ($i = 1; $i <= self::maximum; $i++) {
			foreach (self::extensions as $extension) {
				if (file_exists($directory . '/greeting_' . $i . '.' . $extension)) {
					$used[$i] = true;
				}
			}
		}

		//the requested greeting id, or the next free one
		if (isset($input['greeting_id']) && $input['greeting_id'] !== '') {
			$greeting_id = (int)$input['greeting_id'];
			if (isset($used[$greeting_id])) {
				throw new api_exception(409, 'conflict', "Greeting $greeting_id of this voicemail box already exists.");
			}
		}
		else {
			$greeting_id = null;
			for ($i = 1; $i <= self::maximum; $i++) {
				if (!isset($used[$i])) {
					$greeting_id = $i;
					break;
				}
			}
			if ($greeting_id === null) {
				throw new api_exception(409, 'limit_reached', 'A voicemail box can have at most ' . self::maximum . ' greetings.');
			}
		}
		$greeting_filename = 'greeting_' . $greeting_id . '.' . $file['extension'];

		//the directory of the box must be inside the voicemail directory of the domain
		$real_domain_directory = realpath($this->messages()->domain_directory());
		if ($real_domain_directory === false || !is_dir($real_domain_directory)) {
			error_log('api: voicemail directory of the domain not found');
			throw new api_exception(500, 'upload_failed', 'The greeting could not be stored.');
		}
		if (!file_exists($directory) && !@mkdir($directory, 0770, false)) {
			error_log('api: unable to create ' . $directory);
			throw new api_exception(500, 'upload_failed', 'The greeting could not be stored.');
		}
		$real_directory = realpath($directory);
		if ($real_directory === false || !is_dir($real_directory) || dirname($real_directory) !== $real_domain_directory) {
			throw new api_exception(500, 'upload_failed', 'The greeting could not be stored.');
		}

		//move the uploaded greeting
		$path = $real_directory . '/' . $greeting_filename;
		if (file_exists($path) || is_link($path) || !move_uploaded_file($file['tmp_name'], $path)) {
			error_log('api: unable to store ' . $path);
			throw new api_exception(500, 'upload_failed', 'The greeting could not be stored.');
		}

		//build the insert array
		$voicemail_greeting_uuid = uuid();
		$record['voicemail_greeting_uuid'] = $voicemail_greeting_uuid;
		$record['domain_uuid'] = $this->domain_uuid;
		$record['voicemail_id'] = $voicemail_id;
		$record['greeting_id'] = (string)$greeting_id;
		$record['greeting_name'] = ($input['greeting_name'] ?? '') !== '' ? $input['greeting_name'] : 'Greeting ' . $greeting_id;
		$record['greeting_filename'] = $greeting_filename;
		$record['greeting_description'] = $input['greeting_description'] ?? '';
		if ($this->settings->get('voicemail', 'storage_type', '') == 'base64') {
			$record['greeting_base64'] = base64_encode((string)file_get_contents($path));
		}
		$array['voicemail_greetings'][0] = $record;

		//the GUI makes an uploaded greeting the active greeting of the box
		if (($input['selected'] ?? 'true') === 'true') {
			$array['voicemails'][0] = $this->selection($box, (string)$greeting_id);
		}

		//save; remove the file again if the row cannot be saved
		try {
			$this->save_with($array, ['voicemail_greeting_add', 'voicemail_greeting_edit', 'voicemail_edit']);
		}
		catch (Throwable $e) {
			$this->remove_file($real_directory, $greeting_filename);
			throw $e;
		}

		[$row, $box] = $this->find($voicemail_greeting_uuid);
		api_response::data($this->output($row, $box), 201);
	}

	/**
	 * PUT or PATCH /v1/voicemail_greetings/<uuid>
	 * Name and description, and "selected" to make it the greeting the box
	 * plays (true) or to go back to the default greeting (false).
	 */
	public function update(string $id): void {
		$this->require_permission('voicemail_greeting_view');
		[$row, $box] = $this->find($id);

		$errors = [];
		$input = $this->convert($this->request->body, self::fields, self::read_only, $errors);
		if (isset($input['greeting_name'])) {
			$input['greeting_name'] = str_replace("'", '', $input['greeting_name']);
			if ($input['greeting_name'] === '') {
				$errors['greeting_name'] = 'Required.';
			}
		}
		$this->stop_on_errors($errors);
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$array = [];
		$record = array_intersect_key($input, ['greeting_name' => true, 'greeting_description' => true]);
		if (!empty($record)) {
			$record['voicemail_greeting_uuid'] = $row['voicemail_greeting_uuid'];
			$record['domain_uuid'] = $this->domain_uuid;
			$array['voicemail_greetings'][0] = $record;
		}

		//select the greeting for the box, as the "set" action of voicemail_greetings.php
		$temporary = [];
		if (isset($input['selected'])) {
			$selected = $this->is_selected($row, $box);
			if ($input['selected'] === 'true' && !$selected) {
				$array['voicemails'][0] = $this->selection($box, (string)(int)$row['greeting_id']);
			}
			if ($input['selected'] === 'false' && $selected) {
				$array['voicemails'][0] = $this->selection($box, '');
			}
			$temporary = ['voicemail_edit'];
		}

		if (!empty($array)) {
			$this->save_with($array, $temporary);
		}

		[$row, $box] = $this->find($id);
		api_response::data($this->output($row, $box));
	}

	/**
	 * DELETE /v1/voicemail_greetings/<uuid>
	 * Removes the file and the row as voicemail_greetings::delete(); a box
	 * that was playing the greeting goes back to the default greeting.
	 */
	public function delete(string $id): void {
		$this->require_permission('voicemail_greeting_view');
		$this->require_permission('voicemail_greeting_delete');
		[$row, $box] = $this->find($id);

		//delete the recording file
		$filename = $this->filename($row);
		$directory = $this->messages()->directory((string)$box['voicemail_id']);
		if ($filename !== null && $directory !== null) {
			$this->remove_file($directory, $filename);
		}

		//reset the box to the default greeting if it was playing this one
		if ($this->is_selected($row, $box)) {
			$array = ['voicemails' => [$this->selection($box, '')]];
			$this->save_with($array, ['voicemail_edit']);
		}

		//delete the row
		$array = [];
		$array['voicemail_greetings'][0]['voicemail_greeting_uuid'] = $row['voicemail_greeting_uuid'];
		$array['voicemail_greetings'][0]['domain_uuid'] = $this->domain_uuid;
		$this->delete_rows($array, [], self::app_name, self::app_uuid);

		api_response::send(204);
	}

	/**
	 * The messages resource holds the rules for which boxes a user may see
	 * and where the files of a box are.
	 */
	private function messages(): api_voicemail_messages {
		return $this->resource('api_voicemail_messages');
	}

	/**
	 * The voicemails row that sets the greeting the box plays; an empty
	 * greeting id is the default greeting.
	 */
	private function selection(array $box, string $greeting_id): array {
		return [
			'voicemail_uuid' => $box['voicemail_uuid'],
			'domain_uuid' => $this->domain_uuid,
			'greeting_id' => $greeting_id,
		];
	}

	private function is_selected(array $row, array $box): bool {
		return is_numeric($row['greeting_id']) && is_numeric($box['greeting_id']) && (int)$row['greeting_id'] === (int)$box['greeting_id'];
	}

	/**
	 * Save with temporary permissions, as the GUI page does.
	 */
	private function save_with(array $array, array $temporary): void {
		$permissions = permissions::new();
		foreach ($temporary as $permission) {
			$permissions->add($permission, 'temp');
		}
		try {
			$this->save($array, self::app_name, self::app_uuid);
		}
		finally {
			foreach ($temporary as $permission) {
				$permissions->delete($permission, 'temp');
			}
		}
	}

	/**
	 * Remove one greeting file from the directory of a box. The name must be
	 * a greeting file name and the file a regular file directly in that
	 * directory, inside the voicemail directory of the domain.
	 */
	private function remove_file(string $directory, string $filename): void {
		if (!preg_match('/^greeting_[1-9]\.(wav|mp3|ogg)$/', $filename)) {
			return;
		}
		$path = $directory . '/' . $filename;
		$real_directory = realpath($directory);
		if ($real_directory === false || is_link($path)) {
			return;
		}
		try {
			$real_path = $this->file_within($path, $this->messages()->domain_directory());
		}
		catch (api_exception $e) {
			return;
		}
		if (dirname($real_path) !== $real_directory) {
			return;
		}
		@unlink($real_path);
	}

	/**
	 * The file name of a greeting, or null when the stored name is not a
	 * greeting file name.
	 */
	private function filename(array $row): ?string {
		$filename = (string)($row['greeting_filename'] ?? '');
		return preg_match('/^greeting_[1-9]\.(wav|mp3|ogg)$/', $filename) ? $filename : null;
	}

	/**
	 * The columns of a greeting. The audio itself is not selected, only
	 * whether the database holds it.
	 */
	private function columns(): string {
		$sql = "voicemail_greeting_uuid, domain_uuid, voicemail_id, greeting_id, greeting_name, greeting_description, ";
		$sql .= "greeting_filename, (greeting_base64 is not null and greeting_base64 <> '') as in_database, ";
		$sql .= "insert_date, update_date";
		return $sql;
	}

	/**
	 * Get a greeting of the current domain and its box, which must be a box
	 * the user may see.
	 *
	 * @return array [greeting row, box row]
	 */
	private function find(string $id): array {
		if (!is_uuid($id)) {
			throw new api_exception(404, 'not_found', 'Voicemail greeting not found.');
		}
		$sql = "select " . $this->columns() . " from v_voicemail_greetings ";
		$sql .= "where domain_uuid = :domain_uuid and voicemail_greeting_uuid = :voicemail_greeting_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'voicemail_greeting_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Voicemail greeting not found.');
		}
		try {
			$box = $this->messages()->box('voicemail_id', (string)$row['voicemail_id'], self::all_boxes_permission);
		}
		catch (api_exception $e) {
			throw new api_exception(404, 'not_found', 'Voicemail greeting not found.');
		}
		return [$row, $box];
	}

	/**
	 * The record as the API returns it.
	 */
	private function output(array $row, array $box): array {
		//where the audio is: the database when the storage type is base64 and the row holds it, otherwise a file
		$storage = null;
		$size = null;
		$filename = $this->filename($row);
		$in_database = $row['in_database'] === true || $row['in_database'] === 't' || $row['in_database'] === 'true' || $row['in_database'] === 1;
		if ($filename !== null && $in_database && $this->settings->get('voicemail', 'storage_type', '') == 'base64') {
			$storage = 'database';
		}
		elseif ($filename !== null) {
			$directory = $this->messages()->directory((string)$box['voicemail_id']);
			if ($directory !== null && is_file($directory . '/' . $filename)) {
				try {
					$path = $this->file_within($directory . '/' . $filename, $this->messages()->domain_directory());
					$storage = 'file';
					$size = (int)filesize($path);
				}
				catch (api_exception $e) {
					//not a file of this domain
				}
			}
		}

		return [
			'voicemail_greeting_uuid' => $row['voicemail_greeting_uuid'],
			'domain_uuid' => $row['domain_uuid'],
			'voicemail_uuid' => $box['voicemail_uuid'],
			'voicemail_id' => $row['voicemail_id'],
			'greeting_id' => is_numeric($row['greeting_id']) ? (int)$row['greeting_id'] : null,
			'greeting_name' => $row['greeting_name'],
			'greeting_description' => $row['greeting_description'],
			'greeting_filename' => $row['greeting_filename'],
			'selected' => $this->is_selected($row, $box),
			'file_exists' => $storage !== null,
			'file_type' => $filename === null ? null : pathinfo($filename, PATHINFO_EXTENSION),
			'file_size' => $size,
			'file_storage' => $storage,
			'insert_date' => $row['insert_date'],
			'update_date' => $row['update_date'],
		];
	}

}

?>
