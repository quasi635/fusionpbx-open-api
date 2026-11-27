<?php

/**
 * /v1/recordings
 *
 * A recording is an audio prompt of the domain: an IVR greeting, a ring
 * group greeting, an announcement and so on. The audio is a file in
 * <switch recordings>/<domain name>/ and each file has a row in v_recordings.
 *
 *   POST /v1/recordings                 multipart: file, data={"recording_name": "Main greeting"}
 *   POST /v1/recordings                 {"recording_name": "Closed", "text": "We are closed.", "voice": "alloy"}
 *   GET  /v1/recordings/<uuid>/file     the audio
 *   POST /v1/recordings/<uuid>/file     multipart: file, replaces the audio
 *
 * Follows app/recordings/recordings.php (list, upload, download),
 * recording_edit.php (rename, description, text to speech) and the
 * switch_recordings class (delete). When the "recordings > storage_type"
 * setting is "base64" the audio is also kept in the row, as the GUI does.
 *
 * The GUI clears no cache and changes no dialplan after a change to a
 * recording, so the API does not either.
 *
 * Left out: the GUI list page adds a row for every file it finds in the
 * directory (for example one recorded by phone) and moves audio between the
 * row and the directory when the storage type was changed; the API only
 * lists rows. Making the audio again from the text of an existing
 * recording, transcribing an upload, and the recording PIN are also left to
 * the GUI. Things that play a recording refer to it by file name and are
 * not changed when it is renamed, the same as in the GUI.
 */
class api_recordings extends api_resource {

	const app_name = 'recordings';
	const app_uuid = '83913217-c7a2-9e90-925d-a866eb40b60e';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'recording_name' => ['string', null],
		'recording_filename' => ['string', null],
		'recording_description' => ['string', null],
	];

	const read_only = ['recording_uuid', 'domain_uuid', 'recording_voice', 'recording_speed', 'recording_message', 'insert_date', 'update_date', 'storage', 'file_exists', 'file_size'];

	/**
	 * Audio types the GUI accepts for a recording
	 */
	const extensions = ['wav', 'mp3', 'ogg'];

	/**
	 * A file name the API will create: letters, digits, dot, dash and
	 * underscore, starting with a letter or digit, with an audio extension.
	 */
	const filename_pattern = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.(wav|mp3|ogg)$/';

	/**
	 * GET /v1/recordings?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('recording_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(recording_name) like :search or lower(recording_filename) like :search or lower(recording_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_recordings " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_recordings " . $where;
		$sql .= "order by recording_name asc, recording_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');

		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as $index => $row) {
			$rows[$index] = $this->present($row);
		}
		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/recordings/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('recording_view');
		api_response::data($this->present($this->find($id)));
	}

	/**
	 * POST /v1/recordings
	 * A multipart upload makes a recording from the file. A JSON body with
	 * "text" makes the audio with the speech engine.
	 */
	public function create(): void {
		if (!empty($this->request->files)) {
			$this->create_from_upload();
		}
		if (array_key_exists('text', $this->request->body) || array_key_exists('voice', $this->request->body)) {
			$this->create_from_text();
		}
		throw new api_exception(422, 'validation_failed', "Send the audio as multipart/form-data in a part named 'file', or a JSON body with 'recording_name', 'text' and 'voice' to make it from text.");
	}

	/**
	 * PUT or PATCH /v1/recordings/<uuid>
	 * Changes the name, the description and the file name. The file is
	 * renamed on disk when the file name changes.
	 */
	public function update(string $id): void {
		$this->require_permission('recording_edit');
		$before = $this->find($id);

		$errors = [];
		$input = $this->convert($this->request->body, self::fields, self::read_only, $errors);
		if (array_key_exists('recording_name', $input) && $input['recording_name'] === '') {
			$errors['recording_name'] = 'Required.';
		}

		//a new file name must be a safe name with the same audio type
		$rename = false;
		if (array_key_exists('recording_filename', $input) && !isset($errors['recording_filename'])) {
			$new = $input['recording_filename'];
			$old = (string)$before['recording_filename'];
			if ($new === $old) {
				unset($input['recording_filename']);
			}
			elseif (!$this->valid_new_filename($new)) {
				$errors['recording_filename'] = 'Use letters, digits, dot, dash and underscore, starting with a letter or digit and ending in .wav, .mp3 or .ogg.';
			}
			elseif (strtolower(pathinfo($new, PATHINFO_EXTENSION)) !== strtolower(pathinfo($old, PATHINFO_EXTENSION))) {
				$errors['recording_filename'] = 'The extension cannot change; the audio stays the same type.';
			}
			else {
				$rename = true;
			}
		}
		$this->stop_on_errors($errors);
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		//rename the file, when it is in the domain's directory
		if ($rename) {
			$this->require_free_filename($input['recording_filename'], $id);
			$source = $this->existing_file((string)$before['recording_filename']);
			$target = null;
			if ($source !== null) {
				$target = dirname($source) . '/' . $input['recording_filename'];
				if (file_exists($target) || is_link($target) || !rename($source, $target)) {
					throw new api_exception(500, 'rename_failed', 'The file could not be renamed.');
				}
			}
		}

		$record = $input;
		$record['recording_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		try {
			$this->save(['recordings' => [$record]], self::app_name, self::app_uuid);
		}
		catch (api_exception $exception) {
			//not saved: give the file its old name back
			if (isset($source, $target) && is_file($target) && !file_exists($source)) {
				rename($target, $source);
			}
			throw $exception;
		}
		api_response::data($this->present($this->find($id)));
	}

	/**
	 * DELETE /v1/recordings/<uuid>
	 * Removes the row and the file, as switch_recordings::delete() does.
	 */
	public function delete(string $id): void {
		$this->require_permission('recording_delete');
		$row = $this->find($id);

		$array = ['recordings' => [['recording_uuid' => $id, 'domain_uuid' => $this->domain_uuid]]];
		$this->delete_rows($array, [], self::app_name, self::app_uuid);

		$sql = "select count(*) from v_recordings where recording_uuid = :recording_uuid ";
		if ((int)$this->database->select($sql, ['recording_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The recording could not be deleted.');
		}

		//delete the file, unless another recording of the domain uses the same file
		$sql = "select count(*) from v_recordings where domain_uuid = :domain_uuid and recording_filename = :recording_filename ";
		$others = (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'recording_filename' => $row['recording_filename']], 'column');
		$path = $this->existing_file((string)$row['recording_filename']);
		if ($path !== null && $others === 0) {
			@unlink($path);
		}
		api_response::send(204);
	}

	/**
	 * GET /v1/recordings/<uuid>/file
	 * The audio. The GUI allows this with recording_play or recording_download.
	 */
	public function member_get(string $id, string $name): void {
		if ($name !== 'file') {
			throw new api_exception(404, 'not_found', 'Resource not found.');
		}
		if (!permission_exists('recording_play') && !permission_exists('recording_download')) {
			throw new api_exception(403, 'forbidden', "This user does not have the 'recording_download' permission.");
		}
		$row = $this->find($id);
		$filename = (string)$row['recording_filename'];
		$content_type = api_response::audio_type(pathinfo($filename, PATHINFO_EXTENSION));
		if (!$this->valid_stored_filename($filename) || $content_type === null) {
			throw new api_exception(404, 'not_found', 'File not found.');
		}

		//base64 storage: the row holds the audio. The GUI writes it back to the
		//directory before sending it; the API sends it without writing a file.
		if ($this->storage() === 'base64') {
			$sql = "select recording_base64 from v_recordings where domain_uuid = :domain_uuid and recording_uuid = :recording_uuid ";
			$base64 = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'recording_uuid' => $id], 'column');
			if (is_string($base64) && $base64 !== '') {
				$audio = base64_decode($base64, true);
				if ($audio === false || $audio === '') {
					throw new api_exception(404, 'not_found', 'File not found.');
				}
				$this->send_audio($audio, $content_type, $filename);
			}
		}

		$directory = $this->directory();
		api_response::file($this->file_within($directory . '/' . $filename, $directory), $content_type, $filename);
	}

	/**
	 * POST /v1/recordings/<uuid>/file
	 * Replaces the audio of a recording with an uploaded file of the same
	 * type. The file name and the row stay the same, which is what the GUI
	 * does when a file with the name of an existing recording is uploaded.
	 */
	public function member_post(string $id, string $name): void {
		if ($name !== 'file') {
			throw new api_exception(404, 'not_found', 'Resource not found.');
		}
		$this->require_permission('recording_upload');
		$row = $this->find($id);
		$filename = (string)$row['recording_filename'];
		$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
		if (!$this->valid_stored_filename($filename) || !in_array($extension, self::extensions, true)) {
			throw new api_exception(409, 'unsupported', 'The file name of this recording is not one the API can write to.');
		}
		$file = $this->uploaded_audio('file', [$extension]);

		//the target is the recording's own file in the domain's directory
		$directory = $this->writable_directory();
		$existing = $this->existing_file($filename);
		$target = $directory . '/' . $filename;
		if ($existing === null && (file_exists($target) || is_link($target))) {
			throw new api_exception(409, 'unsupported', 'The file of this recording is not a regular file in the recordings directory.');
		}
		if ($existing !== null) {
			$target = $existing;
		}
		if (!move_uploaded_file($file['tmp_name'], $target)) {
			throw new api_exception(500, 'upload_failed', 'The file could not be stored.');
		}

		//base64 storage: keep the copy in the row the same as the file
		if ($this->storage() === 'base64') {
			$record = [
				'recording_uuid' => $id,
				'domain_uuid' => $this->domain_uuid,
				'recording_base64' => base64_encode((string)file_get_contents($target)),
			];
			$this->save_with('recording_edit', $record);
		}
		api_response::data($this->present($this->find($id)));
	}

	/**
	 * Create from an uploaded file, as the upload in recordings.php and the
	 * row the list page then adds for the new file.
	 */
	private function create_from_upload(): void {
		$this->require_permission('recording_upload');
		$file = $this->uploaded_audio('file', self::extensions);

		$errors = [];
		$input = $this->convert($this->request->body, ['recording_name' => ['string', null], 'recording_description' => ['string', null]], [], $errors);
		$this->stop_on_errors($errors);

		//the file name: the GUI replaces underscores and spaces with dashes and removes quotes
		$base = pathinfo($file['name'], PATHINFO_FILENAME);
		$base = str_replace(['_', ' '], '-', $base);
		$filename = $base . '.' . $file['extension'];
		if (!$this->valid_new_filename($filename)) {
			throw new api_exception(422, 'validation_failed', 'The file name is not usable. Use letters, digits, dot and dash, starting with a letter or digit.');
		}
		$this->require_free_filename($filename, null);

		//the name: the GUI makes it from the file name
		$recording_name = $input['recording_name'] ?? '';
		if ($recording_name === '') {
			$recording_name = str_replace(['_', '-'], ' ', pathinfo($filename, PATHINFO_FILENAME));
			$recording_name = ucwords(strtolower(preg_replace('/\s+/', ' ', trim($recording_name))));
		}

		//move the file into the domain's directory
		$directory = $this->writable_directory();
		$target = $directory . '/' . $filename;
		if (file_exists($target) || is_link($target)) {
			throw new api_exception(409, 'conflict', 'A file with this name already exists.');
		}
		if (!move_uploaded_file($file['tmp_name'], $target)) {
			throw new api_exception(500, 'upload_failed', 'The file could not be stored.');
		}

		//add the row; the description defaults to the name of the uploaded file
		$recording_uuid = uuid();
		$record = [
			'domain_uuid' => $this->domain_uuid,
			'recording_uuid' => $recording_uuid,
			'recording_filename' => $filename,
			'recording_name' => $recording_name,
			'recording_description' => array_key_exists('recording_description', $input) ? $input['recording_description'] : $file['name'],
		];
		if ($this->storage() === 'base64') {
			$record['recording_base64'] = base64_encode((string)file_get_contents($target));
		}
		$this->save_with('recording_add', $record);
		api_response::data($this->present($this->find($recording_uuid)), 201);
	}

	/**
	 * Create from text with the speech engine, as recording_edit.php does
	 * for a new recording.
	 */
	private function create_from_text(): void {
		//the page opens with recording_add or recording_edit, saves only with
		//recording_edit, and the insert itself needs recording_add
		$this->require_permission('recording_add');
		$this->require_permission('recording_edit');

		//the speech settings, as the page reads them
		$speech_enabled = class_exists('speech') && $this->settings->get('speech', 'enabled', false);
		$speech_engine = strtolower((string)$this->settings->get('speech', 'engine', ''));
		if (!$speech_enabled || !in_array($speech_engine, ['openai', 'elevenlabs', 'local', 'inworld'], true) || !class_exists('speech_' . $speech_engine)) {
			throw new api_exception(409, 'unsupported', "Text to speech is not enabled on this server (the 'speech > enabled' and 'speech > engine' settings). Upload an audio file instead.");
		}

		//the fields
		$errors = [];
		$types = [
			'recording_name' => ['string', null],
			'recording_description' => ['string', null],
			'voice' => ['string', null],
			'speed' => ['string', null],
		];
		$body = $this->request->body;
		$text = $body['text'] ?? null;
		unset($body['text']);
		foreach (['language', 'model'] as $name) {
			if (array_key_exists($name, $body)) {
				$errors[$name] = 'Not supported: the recordings page does not pass it to the speech engine.';
				unset($body[$name]);
			}
		}
		if (array_key_exists('speed', $body) && (is_int($body['speed']) || is_float($body['speed']))) {
			$body['speed'] = (string)$body['speed'];
		}
		$input = $this->convert($body, $types, [], $errors);
		foreach (['recording_name', 'voice'] as $name) {
			if (!isset($errors[$name]) && (!isset($input[$name]) || $input[$name] === '')) {
				$errors[$name] = 'Required.';
			}
		}
		if (!is_string($text) || trim($text) === '') {
			$errors['text'] = 'Required.';
		}
		elseif (strlen($text) > 4000 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) {
			$errors['text'] = 'Must be at most 4000 characters with no control characters.';
		}
		$this->stop_on_errors($errors);
		$text = trim($text);

		//the voice must be one the engine offers; the page has a free text box only when the engine lists none
		$speech = new speech($this->settings);
		$voices = $speech->get_voices();
		$voice_keys = [];
		array_walk_recursive($voices, function ($value, $key) use (&$voice_keys) { $voice_keys[] = (string)$key; });
		if (!empty($voice_keys) && !in_array($input['voice'], $voice_keys, true)) {
			$errors['voice'] = 'Unknown voice. Use one of: ' . implode(', ', array_slice($voice_keys, 0, 50)) . '.';
		}
		elseif (empty($voice_keys) && !preg_match('/^[A-Za-z0-9._-]{1,100}$/', $input['voice'])) {
			$errors['voice'] = 'Use letters, digits, dot, dash and underscore.';
		}

		//the speed must be one of the engine's options, default 1.0
		$speed_enabled = $speech->is_speed_enabled();
		$speed_options = $speed_enabled ? array_map('strval', array_keys($speech->get_speed_options())) : [];
		$speed = '1.0';
		if (isset($input['speed']) && $input['speed'] !== '') {
			if (!$speed_enabled) {
				$errors['speed'] = 'The speech engine has no speed setting.';
			}
			else {
				$found = false;
				foreach ($speed_options as $option) {
					if (is_numeric($input['speed']) && (float)$option === (float)$input['speed']) {
						$speed = $option;
						$found = true;
						break;
					}
				}
				if (!$found) {
					$errors['speed'] = 'Use one of: ' . implode(', ', $speed_options) . '.';
				}
			}
		}
		$this->stop_on_errors($errors);

		//the file name, made from the name as the page does; the engine's format, wav unless it is mp3
		$extension = $speech->get_format();
		if (!in_array($extension, ['mp3', 'wav'], true)) {
			$extension = 'wav';
		}
		$filename = preg_replace('#[^a-zA-Z0-9_\-]#', '_', $input['recording_name']) . '.' . $extension;
		if (!$this->valid_new_filename($filename)) {
			throw new api_exception(422, 'validation_failed', 'One or more fields are invalid.', ['recording_name' => 'A file name cannot be made from this name. Start it with a letter or digit and use at most 100 characters.']);
		}
		$this->require_free_filename($filename, null);
		$directory = $this->writable_directory();
		$target = $directory . '/' . $filename;
		$temp = $target . '.tmp';
		if (file_exists($target) || is_link($target) || file_exists($temp) || is_link($temp)) {
			throw new api_exception(409, 'conflict', 'A file with this name already exists.');
		}

		//text to audio
		$speech->audio_path = $directory;
		$speech->audio_filename = $filename;
		$speech->audio_voice = $input['voice'];
		if ($speed_enabled) {
			$speech->audio_speed = (float)$speed;
		}
		$speech->audio_message = $text;
		$speech->speech();

		//make the content match the extension and repair the wav header, as the page does
		$source_format = $speech->get_format();
		if (is_file($target)) {
			if ($source_format != $extension) {
				exec('sox --ignore-length -t ' . escapeshellarg($source_format) . ' ' . escapeshellarg($target) . ' -t ' . escapeshellarg($extension) . ' ' . escapeshellarg($temp));
			}
			elseif ($speech_engine == 'openai' && $extension == 'wav') {
				exec('sox --ignore-length ' . escapeshellarg($target) . ' -t wav ' . escapeshellarg($temp));
			}
			if (is_file($temp) && !is_link($temp)) {
				rename($temp, $target);
			}
		}
		clearstatcache();
		if (!is_file($target) || filesize($target) < 1) {
			throw new api_exception(502, 'speech_failed', 'The speech engine did not return audio. Check the speech settings on the server.');
		}

		//add the row
		$recording_uuid = uuid();
		$record = [
			'domain_uuid' => $this->domain_uuid,
			'recording_uuid' => $recording_uuid,
			'recording_filename' => $filename,
			'recording_name' => $input['recording_name'],
		];
		if ($this->storage() === 'base64') {
			$record['recording_base64'] = base64_encode((string)file_get_contents($target));
		}
		$record['recording_voice'] = $input['voice'];
		if ($speed_enabled) {
			$record['recording_speed'] = $speed;
		}
		$record['recording_message'] = $text;
		$record['recording_description'] = $input['recording_description'] ?? '';
		$this->save(['recordings' => [$record]], self::app_name, self::app_uuid);
		api_response::data($this->present($this->find($recording_uuid)), 201);
	}

	/**
	 * Save one recording row with a temporary permission, as the list page
	 * does for the row of an uploaded file.
	 */
	private function save_with(string $permission, array $record): void {
		$permissions = permissions::new();
		$permissions->add($permission, 'temp');
		try {
			$this->save(['recordings' => [$record]], self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete($permission, 'temp');
		}
	}

	/**
	 * "base64" when the audio is also kept in the row, else "file".
	 */
	private function storage(): string {
		return $this->settings->get('recordings', 'storage_type', '') === 'base64' ? 'base64' : 'file';
	}

	/**
	 * The recordings directory of the current domain. It may not exist yet.
	 */
	private function directory(): string {
		$recordings = (string)$this->settings->get('switch', 'recordings', '');
		if ($recordings === '' || $recordings[0] !== '/' || !preg_match('/^[A-Za-z0-9._-]+$/', (string)$this->domain_name) || strpos($this->domain_name, '..') !== false || $this->domain_name[0] === '.') {
			throw new api_exception(409, 'unsupported', 'The recordings directory of this domain cannot be used through the API.');
		}
		return rtrim($recordings, '/') . '/' . $this->domain_name;
	}

	/**
	 * The real path of the domain's recordings directory, made first when
	 * it does not exist, as the upload in the GUI does.
	 */
	private function writable_directory(): string {
		$directory = $this->directory();
		if (!is_dir($directory) && !@mkdir($directory, 0770, false)) {
			throw new api_exception(500, 'upload_failed', 'The recordings directory could not be made.');
		}
		$real = realpath($directory);
		$parent = realpath(dirname($directory));
		if ($real === false || $parent === false || $real !== $parent . '/' . $this->domain_name || !is_writable($real)) {
			throw new api_exception(500, 'upload_failed', 'The recordings directory cannot be written to.');
		}
		return $real;
	}

	/**
	 * The real path of a recording's file, or null when it is not a file
	 * directly in the domain's directory.
	 */
	private function existing_file(string $filename): ?string {
		if (!$this->valid_stored_filename($filename)) {
			return null;
		}
		$directory = $this->directory();
		if (!is_file($directory . '/' . $filename) || is_link($directory . '/' . $filename)) {
			return null;
		}
		try {
			$path = $this->file_within($directory . '/' . $filename, $directory);
		}
		catch (api_exception $exception) {
			return null;
		}
		return (basename($path) === $filename && dirname($path) === realpath($directory)) ? $path : null;
	}

	/**
	 * A file name from the database that is a bare name: no directory, no
	 * traversal, no control characters, not hidden.
	 */
	private function valid_stored_filename(string $filename): bool {
		return $filename !== '' && strlen($filename) <= 200 && $filename[0] !== '.' && basename($filename) === $filename
			&& strpos($filename, '..') === false && !preg_match('/[\x00-\x1f\x7f\/\\\\:]/', $filename);
	}

	/**
	 * A file name the API may create or rename to.
	 */
	private function valid_new_filename(string $filename): bool {
		return preg_match(self::filename_pattern, $filename) === 1 && strpos($filename, '..') === false;
	}

	/**
	 * Stop with 409 when another recording of the domain has the file name.
	 */
	private function require_free_filename(string $filename, ?string $except_uuid): void {
		$sql = "select recording_uuid from v_recordings where domain_uuid = :domain_uuid and lower(recording_filename) = :recording_filename ";
		$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'recording_filename' => strtolower($filename)], 'all');
		foreach (is_array($rows) ? $rows : [] as $row) {
			if ($row['recording_uuid'] !== $except_uuid) {
				throw new api_exception(409, 'conflict', "A recording with the file name '$filename' already exists. Replace its audio with POST /v1/recordings/" . $row['recording_uuid'] . "/file.");
			}
		}
		$directory = $this->directory();
		if (file_exists($directory . '/' . $filename) || is_link($directory . '/' . $filename)) {
			throw new api_exception(409, 'conflict', "A file named '$filename' already exists in the recordings directory.");
		}
	}

	/**
	 * The columns of a row. The audio itself is never selected, only its size.
	 */
	private function columns(): string {
		$columns = "recording_uuid, domain_uuid, recording_filename, recording_name, recording_description, ";
		$columns .= "recording_voice, recording_speed, recording_message, insert_date, update_date, ";
		if ($this->storage() === 'base64') {
			$columns .= "case when recording_base64 is null or recording_base64 = '' then null else length(decode(recording_base64, 'base64')) end as base64_size ";
		}
		else {
			$columns .= "null as base64_size ";
		}
		return $columns;
	}

	/**
	 * Add what is known about the file to a row.
	 */
	private function present(array $row): array {
		$base64_size = $row['base64_size'];
		unset($row['base64_size']);
		$path = $this->existing_file((string)$row['recording_filename']);
		$row['storage'] = $this->storage();
		$row['file_exists'] = $path !== null;
		$row['file_size'] = $path !== null ? (int)filesize($path) : ($base64_size !== null ? (int)$base64_size : null);
		return $row;
	}

	private function find(string $id): array {
		$sql = "select " . $this->columns() . " from v_recordings ";
		$sql .= "where domain_uuid = :domain_uuid and recording_uuid = :recording_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'recording_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Recording not found.');
		}
		return $row;
	}

	/**
	 * Send audio that is held in memory and stop.
	 */
	private function send_audio(string $audio, string $content_type, string $filename): void {
		$filename = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename($filename));
		while (ob_get_level() > 0) {
			ob_end_clean();
		}
		http_response_code(200);
		header('Cache-Control: no-store');
		header('Content-Type: ' . $content_type);
		header('Content-Length: ' . strlen($audio));
		header('Content-Disposition: attachment; filename="' . $filename . '"');
		header('X-Content-Type-Options: nosniff');
		echo $audio;
		exit;
	}

}

?>
