<?php

/**
 * /v1/voicemail_messages
 *
 * The messages left in voicemail boxes: list, fetch, download the audio, mark
 * as saved or new, set the transcription text, and delete.
 *
 * Follows app/voicemails/voicemail_messages.php, voicemail_message_toggle.php
 * and the message methods of the voicemail class (messages(),
 * message_download(), message_saved(), message_toggle(), message_delete(),
 * message_waiting()).
 *
 * Which boxes a user gets is the rule of voicemail::voicemails(): the boxes
 * of the extensions assigned to the user, and any box of the domain for a
 * user with the voicemail_delete permission.
 *
 * Left out: resending the email of a message, running the server's own
 * transcription of a message (a client can store text it produced itself in
 * message_transcription), downloading the recorded intro of a message, and
 * creating messages.
 */
class api_voicemail_messages extends api_resource {

	const app_name = 'voicemail';
	const app_uuid = 'b523c2d2-64cd-46f1-9520-ca4b4098e044';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'message_status' => ['string', null],
		//checked in update(), not by convert(): it is longer than a normal string and may have line breaks
		'message_transcription' => ['string', 'voicemail_message_transcribe'],
	];

	/**
	 * The most characters a transcription may have
	 */
	const transcription_limit = 20000;

	const read_only = [
		'voicemail_message_uuid', 'domain_uuid', 'voicemail_uuid', 'voicemail_id', 'created_epoch', 'created_date',
		'read_epoch', 'caller_id_name', 'caller_id_number', 'message_length', 'message_priority',
		'file_exists', 'file_type', 'file_size', 'file_storage',
	];

	/**
	 * Query parameters of the list; domain_uuid is read by api_auth
	 */
	const filters = ['voicemail_uuid', 'status', 'start', 'end', 'order', 'limit', 'offset', 'domain_uuid'];

	/**
	 * The permission that lets a user work with every box of the domain,
	 * as in voicemail::voicemails()
	 */
	const all_boxes_permission = 'voicemail_delete';

	/**
	 * GET /v1/voicemail_messages?voicemail_uuid=&status=&start=&end=&order=&limit=50&offset=0
	 */
	public function index(): void {
		$this->require_permission('voicemail_message_view');
		$query = $this->request->query;

		//reject unknown parameters so a mistyped filter does not return unfiltered messages
		foreach ($query as $name => $value) {
			if (!in_array($name, self::filters, true)) {
				throw new api_exception(400, 'invalid_parameter', "Unknown parameter '$name'.");
			}
			if (!is_string($value)) {
				throw new api_exception(400, 'invalid_parameter', "The '$name' parameter must be a single value.");
			}
		}
		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, 1000000);

		$where = "where m.domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;

		//one box, or every box the user may see
		$voicemail_uuid = $query['voicemail_uuid'] ?? '';
		if ($voicemail_uuid !== '') {
			if (!is_uuid($voicemail_uuid)) {
				throw new api_exception(400, 'invalid_parameter', "The 'voicemail_uuid' parameter must be a UUID.");
			}
			$box = $this->box('voicemail_uuid', $voicemail_uuid, self::all_boxes_permission);
			$where .= "and m.voicemail_uuid = :voicemail_uuid ";
			$parameters['voicemail_uuid'] = $box['voicemail_uuid'];
		}
		elseif (!permission_exists(self::all_boxes_permission)) {
			$voicemail_ids = $this->assigned_ids();
			if (empty($voicemail_ids)) {
				api_response::collection([], 0, $limit, $offset);
			}
			$names = [];
			foreach ($voicemail_ids as $i => $voicemail_id) {
				$names[] = ':voicemail_id_' . $i;
				$parameters['voicemail_id_' . $i] = $voicemail_id;
			}
			$where .= "and v.voicemail_id in (" . implode(', ', $names) . ") ";
		}

		//status
		$status = $query['status'] ?? '';
		if ($status === 'new') {
			$where .= "and (m.message_status is null or m.message_status = '') ";
		}
		elseif ($status === 'saved' || $status === 'deleted') {
			$where .= "and m.message_status = :message_status ";
			$parameters['message_status'] = $status;
		}
		elseif ($status !== '') {
			throw new api_exception(400, 'invalid_parameter', "The 'status' parameter must be 'new', 'saved' or 'deleted'.");
		}

		//date range on the time the message was left
		$time_zone = $this->time_zone();
		$start = ($query['start'] ?? '') === '' ? null : $this->date_time('start', $query['start'], $time_zone);
		$end = ($query['end'] ?? '') === '' ? null : $this->date_time('end', $query['end'], $time_zone);
		if ($start !== null && $end !== null && $end < $start) {
			throw new api_exception(400, 'invalid_parameter', "The 'end' parameter must not be before 'start'.");
		}
		if ($start !== null) {
			$where .= "and m.created_epoch >= :start_epoch ";
			$parameters['start_epoch'] = $start->getTimestamp();
		}
		if ($end !== null) {
			$where .= "and m.created_epoch <= :end_epoch ";
			$parameters['end_epoch'] = $end->getTimestamp();
		}

		//order
		$order = $query['order'] ?? '';
		if ($order === '') {
			$order = 'desc';
		}
		if ($order !== 'asc' && $order !== 'desc') {
			throw new api_exception(400, 'invalid_parameter', "The 'order' parameter must be 'asc' or 'desc'.");
		}

		$total = (int)$this->database->select("select count(*) " . $this->from() . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . $this->from() . $where;
		$sql .= "order by m.created_epoch " . $order . ", m.voicemail_message_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');

		$data = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			$data[] = $this->output($row);
		}
		api_response::collection($data, $total, $limit, $offset);
	}

	/**
	 * GET /v1/voicemail_messages/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('voicemail_message_view');
		api_response::data($this->output($this->find($id)));
	}

	/**
	 * GET /v1/voicemail_messages/<uuid>/file[?mark_saved=true]
	 *
	 * Sends the audio. The GUI marks a message as saved whenever it is
	 * downloaded or played; here that only happens with mark_saved=true, so
	 * a GET does not change anything unless the client asks for it.
	 */
	public function member_get(string $id, string $name): void {
		if ($name !== 'file') {
			throw new api_exception(404, 'not_found', 'Resource not found.');
		}
		$this->require_permission('voicemail_message_view');
		$mark_saved = $this->request->query['mark_saved'] ?? 'false';
		if ($mark_saved !== 'true' && $mark_saved !== 'false') {
			throw new api_exception(400, 'invalid_parameter', "The 'mark_saved' parameter must be 'true' or 'false'.");
		}
		$row = $this->find($id);
		$filename = 'msg_' . $row['voicemail_message_uuid'];

		//the audio is in the database when the voicemail storage type is base64
		$content = null;
		if ($this->settings->get('voicemail', 'storage_type', '') == 'base64') {
			$sql = "select message_base64 from v_voicemail_messages ";
			$sql .= "where domain_uuid = :domain_uuid and voicemail_message_uuid = :voicemail_message_uuid ";
			$base64 = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'voicemail_message_uuid' => $row['voicemail_message_uuid']], 'column');
			if (is_string($base64) && $base64 !== '') {
				$content = base64_decode($base64, false);
				unset($base64);
				if ($content === false || $content === '') {
					throw new api_exception(404, 'not_found', 'File not found.');
				}
			}
		}

		//otherwise it is a file in the directory of the box
		$path = null;
		if ($content === null) {
			$file = $this->message_file($row);
			if ($file === null) {
				throw new api_exception(404, 'not_found', 'File not found.');
			}
			$path = $this->file_within($file['path'], $this->domain_directory());
			$extension = $file['extension'];
		}
		else {
			$extension = $this->content_extension($content);
		}

		//mark the message as saved when asked to, as voicemail::message_saved()
		if ($mark_saved === 'true' && $row['message_status'] !== 'saved') {
			$this->set_fields($row, 'saved', null);
		}

		if ($path !== null) {
			api_response::file($path, api_response::audio_type($extension), $filename . '.' . $extension);
		}
		$this->send_content($content, api_response::audio_type($extension), $filename . '.' . $extension);
	}

	/**
	 * PUT or PATCH /v1/voicemail_messages/<uuid>
	 * {"message_status": "saved"} or {"message_status": "new"}
	 * {"message_transcription": "Hi, this is Jane ..."}; null or "" clears it
	 */
	public function update(string $id): void {
		$this->require_permission('voicemail_message_view');
		$row = $this->find($id);
		$body = $this->request->body;
		$errors = [];

		//the transcription is text made elsewhere (the server's own transcription is not run)
		$transcription = null;
		if (array_key_exists('message_transcription', $body)) {
			if (!permission_exists('voicemail_message_transcribe')) {
				throw new api_exception(403, 'forbidden', "Setting 'message_transcription' requires the 'voicemail_message_transcribe' permission.");
			}
			$value = $body['message_transcription'];
			unset($body['message_transcription']);
			if ($value === null) {
				$transcription = '';
			}
			elseif (!is_string($value)) {
				$errors['message_transcription'] = 'Must be a string.';
			}
			else {
				$value = trim(str_replace(["\r\n", "\r"], "\n", $value));
				if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > self::transcription_limit || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $value)) {
					$errors['message_transcription'] = 'Must be at most ' . self::transcription_limit . ' characters with no control characters other than line breaks and tabs.';
				}
				else {
					$transcription = $value;
				}
			}
		}

		$input = $this->convert($body, self::fields, self::read_only, $errors);
		if (isset($input['message_status']) && !in_array($input['message_status'], ['saved', 'new'], true)) {
			$errors['message_status'] = "Must be 'saved' or 'new'.";
		}
		$this->stop_on_errors($errors);
		if (!isset($input['message_status']) && $transcription === null) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$this->set_fields($row, $input['message_status'] ?? null, $transcription);
		api_response::data($this->output($this->find($id)));
	}

	/**
	 * DELETE /v1/voicemail_messages/<uuid>
	 * Removes the files of the message and its row, as voicemail::message_delete().
	 */
	public function delete(string $id): void {
		$this->require_permission('voicemail_message_delete');
		$row = $this->find($id);

		//delete the recording, its intro and the combined file
		$directory = $this->directory((string)$row['voicemail_id']);
		if ($directory !== null) {
			$uuid = $row['voicemail_message_uuid'];
			$this->remove_files($directory, ['intro_msg_' . $uuid, 'intro_' . $uuid, 'msg_' . $uuid]);
		}

		//delete the row
		$array['voicemail_messages'][0]['domain_uuid'] = $this->domain_uuid;
		$array['voicemail_messages'][0]['voicemail_uuid'] = $row['voicemail_uuid'];
		$array['voicemail_messages'][0]['voicemail_message_uuid'] = $row['voicemail_message_uuid'];
		$this->delete_rows($array, ['voicemail_message_delete'], self::app_name, self::app_uuid);

		//update the message waiting indicator
		$this->message_waiting($row['voicemail_uuid'], (string)$row['voicemail_id']);

		api_response::send(204);
	}

	/**
	 * Get a voicemail box of the current domain that the user may work with,
	 * or stop with 404. Also used by api_voicemail_greetings.
	 *
	 * @param string $column     voicemail_uuid or voicemail_id
	 * @param string $value      The uuid or the box number
	 * @param string $permission The permission that gives access to every box of the domain
	 *
	 * @return array voicemail_uuid, voicemail_id, greeting_id
	 */
	public function box(string $column, string $value, string $permission): array {
		if ($column !== 'voicemail_uuid' && $column !== 'voicemail_id') {
			throw new api_exception(404, 'not_found', 'Voicemail not found.');
		}
		$sql = "select voicemail_uuid, voicemail_id, greeting_id from v_voicemails ";
		$sql .= "where domain_uuid = :domain_uuid and " . $column . " = :value ";
		$sql .= "order by voicemail_uuid asc limit 1 ";
		$box = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'value' => $value], 'row');
		if (empty($box) || !is_array($box)) {
			throw new api_exception(404, 'not_found', 'Voicemail not found.');
		}
		if (!permission_exists($permission) && !in_array((string)$box['voicemail_id'], $this->assigned_ids(), true)) {
			throw new api_exception(404, 'not_found', 'Voicemail not found.');
		}
		return $box;
	}

	/**
	 * The box numbers of the extensions assigned to the user: the number
	 * alias when it is numeric, otherwise the extension, as in
	 * voicemail::voicemails().
	 *
	 * @return array Box numbers as strings
	 */
	public function assigned_ids(): array {
		if (!is_uuid($this->user_uuid)) {
			return [];
		}
		$sql = "select e.extension, e.number_alias ";
		$sql .= "from v_extensions e, v_extension_users eu ";
		$sql .= "where e.extension_uuid = eu.extension_uuid ";
		$sql .= "and eu.user_uuid = :user_uuid ";
		$sql .= "and e.domain_uuid = :domain_uuid ";
		$rows = $this->database->select($sql, ['user_uuid' => $this->user_uuid, 'domain_uuid' => $this->domain_uuid], 'all');
		$voicemail_ids = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			$voicemail_ids[] = (string)(is_numeric($row['number_alias']) ? $row['number_alias'] : $row['extension']);
		}
		return array_values(array_unique($voicemail_ids));
	}

	/**
	 * The directory that holds the voicemail files of the current domain.
	 * Every file the voicemail resources read or remove must be inside it.
	 */
	public function domain_directory(): string {
		//the domain name becomes a directory name, so it must be a plain host name
		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', (string)$this->domain_name) || strpos($this->domain_name, '..') !== false) {
			throw new api_exception(404, 'not_found', 'File not found.');
		}
		return rtrim($this->settings->get('switch', 'voicemail', '/var/lib/freeswitch/storage/voicemail'), '/') . '/default/' . $this->domain_name;
	}

	/**
	 * The directory of a box, or null when the box number is not digits only.
	 */
	public function directory(string $voicemail_id): ?string {
		if (!ctype_digit($voicemail_id)) {
			return null;
		}
		return $this->domain_directory() . '/' . $voicemail_id;
	}

	/**
	 * Remove files from the directory of a box. Only regular files directly
	 * in that directory, named <prefix>.<extension>, are removed.
	 *
	 * @param string $directory The directory of the box, from directory()
	 * @param array  $prefixes  File names without the extension
	 */
	public function remove_files(string $directory, array $prefixes): void {
		$real_directory = realpath($directory);
		if ($real_directory === false) {
			return;
		}
		foreach ($prefixes as $prefix) {
			if (!preg_match('/^[A-Za-z0-9_-]+$/', $prefix)) {
				continue;
			}
			foreach (glob($directory . '/' . $prefix . '.*') ?: [] as $file) {
				if (!preg_match('/^' . preg_quote($prefix, '/') . '\.[A-Za-z0-9]{1,5}$/', basename($file)) || is_link($file)) {
					continue;
				}
				try {
					$real_path = $this->file_within($file, $this->domain_directory());
				}
				catch (api_exception $e) {
					continue;
				}
				if (dirname($real_path) !== $real_directory) {
					continue;
				}
				@unlink($real_path);
			}
		}
	}

	/**
	 * Send the message waiting indicator update the GUI sends after a change.
	 */
	public function message_waiting(string $voicemail_uuid, string $voicemail_id): void {
		//the box number and domain name go into an event socket command
		if (!ctype_digit($voicemail_id) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', (string)$this->domain_name)) {
			return;
		}
		try {
			$voicemail = new voicemail(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
			$voicemail->voicemail_uuid = $voicemail_uuid;
			$voicemail->voicemail_id = $voicemail_id;
			$voicemail->message_waiting();
		}
		catch (Throwable $e) {
			error_log('api: voicemail mwi failed: ' . $e->getMessage());
		}
	}

	/**
	 * Send audio that is held in memory and stop, with the headers of
	 * api_response::file().
	 */
	public function send_content(string $content, ?string $content_type, string $filename): void {
		$filename = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename($filename));
		while (ob_get_level() > 0) {
			ob_end_clean();
		}
		http_response_code(200);
		header('Cache-Control: no-store');
		header('Content-Type: ' . ($content_type ?? 'application/octet-stream'));
		header('Content-Length: ' . strlen($content));
		header('Content-Disposition: attachment; filename="' . $filename . '"');
		header('X-Content-Type-Options: nosniff');
		echo $content;
		exit;
	}

	/**
	 * Set the status of a message, as voicemail::message_saved() and
	 * message_toggle(), its transcription, as voicemail::message_transcribe(),
	 * or both in one save. The message waiting indicator is updated when the
	 * status was set.
	 *
	 * @param array       $row           The message, from find()
	 * @param string|null $status        saved or new; null leaves it alone
	 * @param string|null $transcription The text, '' to clear it; null leaves it alone
	 */
	private function set_fields(array $row, ?string $status, ?string $transcription): void {
		$array['voicemail_messages'][0]['voicemail_message_uuid'] = $row['voicemail_message_uuid'];
		if ($status !== null) {
			$array['voicemail_messages'][0]['message_status'] = $status === 'saved' ? 'saved' : '';
		}
		if ($transcription !== null) {
			$array['voicemail_messages'][0]['message_transcription'] = $transcription;
		}

		//there is no voicemail_message_edit permission; the GUI grants it for the save
		$permissions = permissions::new();
		$permissions->add('voicemail_message_edit', 'temp');
		try {
			$this->save($array, self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete('voicemail_message_edit', 'temp');
		}

		if ($status !== null) {
			$this->message_waiting($row['voicemail_uuid'], (string)$row['voicemail_id']);
		}
	}

	private function from(): string {
		return "from v_voicemail_messages as m join v_voicemails as v on v.voicemail_uuid = m.voicemail_uuid and v.domain_uuid = m.domain_uuid ";
	}

	/**
	 * The columns of a message. The audio itself is never selected here,
	 * only whether the database holds it and its first bytes for the type.
	 */
	private function columns(): string {
		$sql = "m.voicemail_message_uuid, m.domain_uuid, m.voicemail_uuid, v.voicemail_id, ";
		$sql .= "m.created_epoch, to_timestamp(m.created_epoch) as created_date, m.read_epoch, ";
		$sql .= "m.caller_id_name, m.caller_id_number, m.message_length, m.message_status, m.message_priority, ";
		$sql .= "m.message_transcription, ";
		$sql .= "(m.message_base64 is not null and m.message_base64 <> '') as in_database, ";
		$sql .= "substr(m.message_base64, 1, 4) as base64_start ";
		return $sql;
	}

	/**
	 * Get a message of the current domain in a box the user may see.
	 */
	private function find(string $id): array {
		if (!is_uuid($id)) {
			throw new api_exception(404, 'not_found', 'Voicemail message not found.');
		}
		$sql = "select " . $this->columns() . $this->from();
		$sql .= "where m.domain_uuid = :domain_uuid and m.voicemail_message_uuid = :voicemail_message_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'voicemail_message_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Voicemail message not found.');
		}
		if (!permission_exists(self::all_boxes_permission) && !in_array((string)$row['voicemail_id'], $this->assigned_ids(), true)) {
			throw new api_exception(404, 'not_found', 'Voicemail message not found.');
		}
		return $row;
	}

	/**
	 * The audio file of a message on disk: wav first, then mp3, as
	 * voicemail::message_download().
	 *
	 * @return array|null path, extension
	 */
	private function message_file(array $row): ?array {
		$directory = $this->directory((string)$row['voicemail_id']);
		if ($directory === null || !is_uuid($row['voicemail_message_uuid'])) {
			return null;
		}
		foreach (['wav', 'mp3'] as $extension) {
			$path = $directory . '/msg_' . $row['voicemail_message_uuid'] . '.' . $extension;
			if (is_file($path)) {
				return ['path' => $path, 'extension' => $extension];
			}
		}
		return null;
	}

	/**
	 * The type of audio held in the database, from its first bytes.
	 */
	private function content_extension(string $content): string {
		if (strncmp($content, 'RIFF', 4) === 0) {
			return 'wav';
		}
		if (strncmp($content, 'OggS', 4) === 0) {
			return 'ogg';
		}
		return 'mp3';
	}

	/**
	 * The record as the API returns it.
	 */
	private function output(array $row): array {
		//where the audio is: the database when the storage type is base64 and the row holds it, otherwise a file
		$storage = null;
		$type = null;
		$size = null;
		$in_database = $row['in_database'] === true || $row['in_database'] === 't' || $row['in_database'] === 'true' || $row['in_database'] === 1;
		if ($in_database && $this->settings->get('voicemail', 'storage_type', '') == 'base64') {
			$storage = 'database';
			$start = (string)($row['base64_start'] ?? '');
			//base64 of RIFF, OggS; anything else is taken to be mp3
			$type = $start === 'UklG' ? 'wav' : ($start === 'T2dn' ? 'ogg' : 'mp3');
		}
		else {
			$file = $this->message_file($row);
			if ($file !== null) {
				try {
					$path = $this->file_within($file['path'], $this->domain_directory());
					$storage = 'file';
					$type = $file['extension'];
					$size = (int)filesize($path);
				}
				catch (api_exception $e) {
					//not a file of this domain
				}
			}
		}

		$status = (string)($row['message_status'] ?? '');
		return [
			'voicemail_message_uuid' => $row['voicemail_message_uuid'],
			'domain_uuid' => $row['domain_uuid'],
			'voicemail_uuid' => $row['voicemail_uuid'],
			'voicemail_id' => $row['voicemail_id'],
			'created_epoch' => is_numeric($row['created_epoch']) ? (int)$row['created_epoch'] : null,
			'created_date' => $row['created_date'],
			'read_epoch' => is_numeric($row['read_epoch']) ? (int)$row['read_epoch'] : null,
			'caller_id_name' => $row['caller_id_name'],
			'caller_id_number' => $row['caller_id_number'],
			'message_length' => is_numeric($row['message_length']) ? (int)$row['message_length'] : null,
			'message_status' => $status === '' ? 'new' : $status,
			'message_priority' => $row['message_priority'],
			'message_transcription' => ($row['message_transcription'] ?? '') === '' ? null : $row['message_transcription'],
			'file_exists' => $storage !== null,
			'file_type' => $type,
			'file_size' => $size,
			'file_storage' => $storage,
		];
	}

	/**
	 * The domain's time zone, used for a date-time sent without an offset.
	 */
	private function time_zone(): DateTimeZone {
		try {
			return new DateTimeZone((string)$this->settings->get('domain', 'time_zone', date_default_timezone_get()));
		}
		catch (Throwable $e) {
			return new DateTimeZone(date_default_timezone_get());
		}
	}

	/**
	 * Parse an ISO 8601 date or date-time, as api_call_records does.
	 */
	private function date_time(string $name, string $value, DateTimeZone $time_zone): DateTimeImmutable {
		//an unencoded + in a query string arrives as a space
		$value = preg_replace('/(\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?) (\d{2}:?\d{2})$/', '$1+$2', $value);
		$pattern = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}(?::?\d{2})?)?)?$/';
		if (preg_match($pattern, $value)) {
			//refuse dates PHP would roll over, such as 2026-02-31
			$year = (int)substr($value, 0, 4);
			if ($year >= 1970 && checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), $year)) {
				try {
					return new DateTimeImmutable($value, $time_zone);
				}
				catch (Throwable $e) {
					//reported below
				}
			}
		}
		throw new api_exception(400, 'invalid_parameter', "The '$name' parameter must be an ISO 8601 date-time, for example 2026-11-27T09:00:00Z.");
	}

}

?>
