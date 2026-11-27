<?php

/**
 * /v1/call_recordings
 *
 * The recordings of calls: the call records that have a recording.
 *
 *   GET    /v1/call_recordings?start=2026-11-01&search=1916
 *   GET    /v1/call_recordings/<uuid>
 *   GET    /v1/call_recordings/<uuid>/file
 *   DELETE /v1/call_recordings/<uuid>
 *
 * Follows app/call_recordings/call_recordings.php, download.php and the
 * call_recordings class: the same view (view_call_recordings, which is
 * v_xml_cdr where a recording is set, without the ring group legs that lost
 * the race), the same search, the same permissions (call_recording_view,
 * call_recording_play or call_recording_download for the file,
 * call_recording_delete) and, like the page, no per-user rule: a user with
 * call_recording_view sees every recording of the domain. <uuid> is the
 * call record's xml_cdr_uuid.
 *
 * Delete does what call_recordings::delete() does, rebuilt here because that
 * method validates a form token: remove the file, then clear record_path,
 * record_name and record_length on the call record. The call record and its
 * transcript stay.
 *
 * It extends api_call_records for the time window, the parameter parsing,
 * the transcript and the check that confines a recording to the current
 * domain's recordings directory.
 *
 * Differences from the GUI:
 * - The list always has a time window on the date of the call; the last 24
 *   hours when no start is given.
 * - The path of the file on the server is not returned.
 * - A file is only sent or removed when it is a wav, mp3 or ogg file inside
 *   the current domain's recordings directory; the GUI takes any path the
 *   call record holds. HTTP range requests are not supported.
 * - The change delete makes to the call record is recorded in Database
 *   Transactions; the GUI saves it without.
 *
 * Left out: recordings of all domains (call_recording_all), downloading
 * several recordings as a zip file, queuing a transcription
 * (call_recording_transcribe), sorting on other columns, and base64 storage
 * (the view has no such column).
 */
class api_call_recordings extends api_call_records {

	//the call record is what delete changes, as in call_recordings::delete()
	const xml_cdr_app_name = 'xml_cdr';
	const xml_cdr_app_uuid = '4a085c51-7635-ff03-f67b-86e834422848';

	/**
	 * Returned columns: name => sql. The names are the ones of the view.
	 */
	const recording_columns = [
		'call_recording_uuid' => 'r.call_recording_uuid',
		'domain_uuid' => 'r.domain_uuid',
		'call_direction' => 'r.call_direction',
		'caller_id_name' => 'r.caller_id_name',
		'caller_id_number' => 'r.caller_id_number',
		'caller_destination' => 'r.caller_destination',
		'destination_number' => 'r.destination_number',
		'call_recording_name' => 'r.call_recording_name',
		'call_recording_length' => 'r.call_recording_length',
		'call_recording_date' => 'r.call_recording_date',
	];

	const recording_filters = ['start', 'end', 'search', 'call_direction', 'caller_id_number', 'destination_number', 'order', 'limit', 'offset', 'domain_uuid'];

	/**
	 * GET /v1/call_recordings
	 */
	public function index(): void {
		$this->require_permission('call_recording_view');

		//reject unknown parameters so a mistyped filter does not return unfiltered recordings
		foreach ($this->request->query as $name => $value) {
			if (!in_array($name, self::recording_filters, true)) {
				throw new api_exception(400, 'invalid_parameter', "Unknown parameter '$name'.");
			}
			if (!is_string($value)) {
				throw new api_exception(400, 'invalid_parameter', "The '$name' parameter must be a single value.");
			}
		}

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, 1000000);
		$order = $this->filter('order') ?? 'desc';
		if ($order !== 'asc' && $order !== 'desc') {
			throw new api_exception(400, 'invalid_parameter', "The 'order' parameter must be 'asc' or 'desc'.");
		}

		//time window on the date of the call; the last 24 hours unless a start is given
		$time_zone = $this->time_zone();
		$end = $this->filter('end') === null ? null : $this->date_time('end', $this->filter('end'), $time_zone);
		if ($this->filter('start') !== null) {
			$start = $this->date_time('start', $this->filter('start'), $time_zone);
		}
		else {
			$start = ($end ?? new DateTimeImmutable('now'))->modify('-24 hours');
		}
		if ($end !== null && $end < $start) {
			throw new api_exception(400, 'invalid_parameter', "The 'end' parameter must not be before 'start'.");
		}

		$where = "where r.domain_uuid = :domain_uuid ";
		$parameters = ['domain_uuid' => $this->domain_uuid];
		$where .= "and r.call_recording_date >= :date_begin::timestamptz ";
		$parameters['date_begin'] = $start->format('Y-m-d H:i:s.uP');
		if ($end !== null) {
			$where .= "and r.call_recording_date <= :date_end::timestamptz ";
			$parameters['date_end'] = $end->format('Y-m-d H:i:s.uP');
		}

		//filters
		$direction = $this->filter('call_direction');
		if ($direction !== null) {
			if (!in_array($direction, self::directions, true)) {
				throw new api_exception(400, 'invalid_parameter', "The 'call_direction' parameter must be one of: " . implode(', ', self::directions) . '.');
			}
			$where .= "and r.call_direction = :call_direction ";
			$parameters['call_direction'] = $direction;
		}
		foreach (['caller_id_number', 'destination_number'] as $name) {
			$value = $this->filter($name);
			if ($value !== null) {
				if (!preg_match('/^[A-Za-z0-9+*#._@\-]{1,64}$/', $value)) {
					throw new api_exception(400, 'invalid_parameter', "The '$name' parameter may only contain letters, digits and + * # . _ @ - (64 at most).");
				}
				//a * matches any characters
				if (strpos($value, '*') !== false) {
					$where .= "and r." . $name . " like :" . $name . " ";
					$parameters[$name] = str_replace('*', '%', $this->like($value));
				}
				else {
					$where .= "and r." . $name . " = :" . $name . " ";
					$parameters[$name] = $value;
				}
			}
		}

		//the search of the GUI list, except the path of the file
		$search = $this->filter('search');
		if ($search !== null) {
			if (strlen($search) > 100 || preg_match('/[\x00-\x1f\x7f]/', $search)) {
				throw new api_exception(400, 'invalid_parameter', "The 'search' parameter must be at most 100 characters with no control characters.");
			}
			$where .= "and (";
			$where .= "lower(r.call_direction) like :search ";
			$where .= "or lower(r.caller_id_name) like :search ";
			$where .= "or lower(r.caller_id_number) like :search ";
			$where .= "or lower(r.caller_destination) like :search ";
			$where .= "or lower(r.destination_number) like :search ";
			$where .= "or lower(r.call_recording_name) like :search ";
			$where .= ") ";
			$parameters['search'] = '%' . $this->like(mb_strtolower($search, 'UTF-8')) . '%';
		}

		//count without reading the whole table: stop at the "cdr > limit" setting, which the GUI list pages up to
		$cap = (int)$this->settings->get('cdr', 'limit', 0);
		if ($cap > 0) {
			$sql = "select count(*) from (select 1 from view_call_recordings as r " . $where . "limit " . $cap . ") as t ";
		}
		else {
			$sql = "select count(*) from view_call_recordings as r " . $where;
		}
		$total = (int)$this->database->select($sql, $parameters, 'column');

		//one row more than asked for shows whether there is a next page
		$sql = "select " . $this->recording_select_list() . " from view_call_recordings as r ";
		$sql .= $where;
		$sql .= "order by r.call_recording_date " . $order . ", r.call_recording_uuid " . $order . " ";
		$sql .= "limit " . ($limit + 1) . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		$has_more = count($rows) > $limit;
		if ($has_more) {
			array_pop($rows);
		}
		$total_capped = $cap > 0 && $total >= $cap;
		if (!empty($rows)) {
			$total = max($total, $offset + count($rows) + ($has_more ? 1 : 0));
		}

		$this->respond($rows, $total, $limit, $offset, $total_capped, $has_more, $start, $end);
	}

	/**
	 * GET /v1/call_recordings/<uuid>
	 * The columns of the list, whether the file is there, and the transcript
	 * for a user who may open the call's details page, where the GUI shows it.
	 */
	public function show(string $id): void {
		$this->require_permission('call_recording_view');
		$row = $this->recording($id, $this->recording_select_list() . ", r.call_recording_path");

		//the GUI only shows the play and download buttons when the file exists
		$row['file_exists'] = false;
		try {
			$this->recording_file($row['call_recording_path'], $row['call_recording_name']);
			$row['file_exists'] = true;
		}
		catch (api_exception $e) {
			//not there, or not a file the API serves
		}
		unset($row['call_recording_path']);

		if (permission_exists('xml_cdr_details')) {
			$row['transcription'] = $this->transcription($id);
		}
		api_response::data($row);
	}

	/**
	 * GET /v1/call_recordings/<uuid>/file
	 * The recording as a file, named like the GUI's download: by the
	 * "call_recordings > record_name" setting when it is set.
	 */
	public function member_get(string $id, string $name): void {
		if ($name !== 'file') {
			throw new api_exception(404, 'not_found', 'Resource not found.');
		}
		$this->require_permission('call_recording_view');
		if (!permission_exists('call_recording_play') && !permission_exists('call_recording_download')) {
			throw new api_exception(403, 'forbidden', "This user does not have the 'call_recording_download' permission.");
		}
		$row = $this->recording($id, "r.call_recording_uuid, r.caller_id_name, r.caller_id_number, r.caller_destination, r.destination_number, r.call_recording_name, r.call_recording_path, r.call_recording_date, r.call_direction");
		$file = $this->recording_file($row['call_recording_path'], $row['call_recording_name']);

		//the name of the download
		$download_name = (string)$row['call_recording_name'];
		$template = (string)$this->settings->get('call_recordings', 'record_name', '');
		if ($template !== '') {
			try {
				$date = (new DateTimeImmutable((string)$row['call_recording_date']))->setTimezone($this->time_zone());
			}
			catch (Throwable $e) {
				$date = null;
			}
			$download_name = strtr($template, [
				'${uuid}' => (string)$row['call_recording_uuid'],
				'${caller_id_name}' => (string)$row['caller_id_name'],
				'${caller_id_number}' => (string)$row['caller_id_number'],
				'${caller_destination}' => (string)$row['caller_destination'],
				'${destination_number}' => (string)$row['destination_number'],
				'${date}' => (string)$row['call_recording_date'],
				'${call_direction}' => (string)$row['call_direction'],
				'${year}' => $date === null ? '' : $date->format('Y'),
				'${month_name}' => $date === null ? '' : $date->format('F'),
				'${month_number}' => $date === null ? '' : $date->format('m'),
				'${day}' => $date === null ? '' : $date->format('d'),
				'${time}' => $date === null ? '' : $date->format('His'),
			]);
			$download_name = preg_replace('#[^a-zA-Z0-9_\-\.]#', '', $download_name);
			if ($download_name === '' || $download_name[0] === '.') {
				$download_name = (string)$row['call_recording_name'];
			}
		}
		api_response::file($file, api_response::audio_type(pathinfo($file, PATHINFO_EXTENSION)), $download_name);
	}

	/**
	 * DELETE /v1/call_recordings/<uuid>
	 * Removes the file and clears the recording on the call record.
	 */
	public function delete(string $id): void {
		$this->require_permission('call_recording_delete');
		$row = $this->recording($id, "r.call_recording_uuid, r.call_recording_name, r.call_recording_path");

		//delete the file on the file system, when it is there
		if (is_file(rtrim((string)$row['call_recording_path'], '/') . '/' . $row['call_recording_name'])) {
			try {
				$file = $this->recording_file($row['call_recording_path'], $row['call_recording_name']);
			}
			catch (api_exception $e) {
				throw new api_exception(409, 'conflict', "The recording's file is not an audio file inside this domain's recordings directory, so it was not deleted.");
			}
			if (!@unlink($file)) {
				error_log('api: could not delete the call recording ' . $file);
				throw new api_exception(500, 'delete_failed', 'The recording file could not be deleted.');
			}
		}

		//remove record_path, record_name and record_length
		$array = [];
		$array['xml_cdr'][0]['xml_cdr_uuid'] = $row['call_recording_uuid'];
		$array['xml_cdr'][0]['record_path'] = null;
		$array['xml_cdr'][0]['record_name'] = null;
		$array['xml_cdr'][0]['record_length'] = null;

		//save, with the temporary permission the GUI class adds
		$permissions = permissions::new();
		$permissions->add('xml_cdr_edit', 'temp');
		try {
			$this->save($array, self::xml_cdr_app_name, self::xml_cdr_app_uuid);
		}
		finally {
			$permissions->delete('xml_cdr_edit', 'temp');
		}
		api_response::send(204);
	}

	/**
	 * One recording of the current domain, or 404.
	 *
	 * @param string $id      The call_recording_uuid
	 * @param string $columns The select list
	 */
	private function recording(string $id, string $columns): array {
		if (!preg_match(self::uuid_pattern, $id)) {
			throw new api_exception(404, 'not_found', 'Call recording not found.');
		}
		$sql = "select " . $columns . " from view_call_recordings as r ";
		$sql .= "where r.domain_uuid = :domain_uuid and r.call_recording_uuid = :call_recording_uuid ";
		$sql .= "limit 1 ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'call_recording_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Call recording not found.');
		}
		return $row;
	}

	/**
	 * The columns of the list. has_transcription is what the GUI list uses to
	 * show its transcription button, with the same conditions.
	 */
	private function recording_select_list(): string {
		$list = [];
		foreach (self::recording_columns as $name => $sql) {
			$list[] = $sql . ' as ' . $name;
		}
		if (permission_exists('call_recording_transcribe') && $this->transcribe_enabled()) {
			$list[] = "(r.call_recording_transcription is not null) as has_transcription";
		}
		return implode(', ', $list);
	}

	/**
	 * Escape the wildcards of a like pattern.
	 */
	private function like(string $value): string {
		return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
	}

}

?>
