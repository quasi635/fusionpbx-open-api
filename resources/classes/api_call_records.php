<?php

/**
 * /v1/call_records
 *
 * Call detail records (CDR), read-only.
 *
 *   GET /v1/call_records?start=2026-11-27T00:00:00Z&direction=inbound&missed=true
 *   GET /v1/call_records/<uuid>?details=true
 *   GET /v1/call_records/<uuid>/recording
 *
 * Follows app/xml_cdr/xml_cdr.php and xml_cdr_inc.php: the same permissions
 * (xml_cdr_view, the per-column permissions, xml_cdr_b_leg, xml_cdr_lose_race
 * and xml_cdr_cc_agent_leg), and the same rule that a user without
 * xml_cdr_domain only sees the calls of the extensions assigned to them.
 *
 * details=true adds what app/xml_cdr/xml_cdr_details.php shows, with that
 * page's permissions: the call flow summary (built by the xml_cdr and
 * destinations classes, as on the page), the transcript, and a fixed list of
 * the channel variables (xml_cdr_variables) and the audio statistics
 * (xml_cdr_call_stats) from the stored json record.
 *
 * The recording follows app/xml_cdr/download.php and xml_cdr::download(),
 * with the permissions the GUI uses to show its play and download buttons.
 *
 * Differences from the GUI:
 * - The list always has a time window on start_stamp; the last 24 hours when
 *   no start is given. The GUI lists the newest rows with no window.
 * - Like the GUI, the rows are not counted in full: the total stops at the
 *   "cdr > limit" setting. meta.total_capped and meta.has_more tell the
 *   client when there is more.
 * - The details and the recording are only given for a call the list would
 *   show to the user (assigned extensions, legs); the GUI pages only check
 *   the domain.
 * - A recording is only sent from the current domain's recordings directory
 *   and only as wav, mp3 or ogg; the GUI allows the whole recordings
 *   directory. HTTP range requests are not supported.
 *
 * Left out: the raw xml/json record and every variable not listed in
 * detail_variables (SIP authentication, SDP, headers, dialed digits, pin
 * numbers), the channel data, the application log, the raw call flow, call
 * logs, records kept as xml or only in the xml_cdr archive directory, queuing
 * a transcription or a summary, custom "cdr > field" columns, statistics, the
 * archive database ("cdr > archive_database"), listing all domains
 * (xml_cdr_all) and deleting records.
 */
class api_call_records extends api_resource {

	/**
	 * Returned columns: name => [sql, permission needed to see it (null = none)].
	 * The permissions are the ones the GUI list uses to show each column.
	 */
	const columns = [
		'xml_cdr_uuid' => ['c.xml_cdr_uuid', null],
		'domain_uuid' => ['c.domain_uuid', null],
		'direction' => ['c.direction', 'xml_cdr_direction'],
		'leg' => ['c.leg', null],
		'extension_uuid' => ['c.extension_uuid', 'xml_cdr_extension'],
		'extension' => ['e.extension', 'xml_cdr_extension'],
		'caller_id_name' => ['c.caller_id_name', 'xml_cdr_caller_id_name'],
		'caller_id_number' => ['c.caller_id_number', 'xml_cdr_caller_id_number'],
		'caller_destination' => ['c.caller_destination', 'xml_cdr_caller_destination'],
		'destination_number' => ['c.destination_number', 'xml_cdr_destination'],
		'start_stamp' => ['c.start_stamp', 'xml_cdr_start'],
		'answer_stamp' => ['c.answer_stamp', 'xml_cdr_start'],
		'end_stamp' => ['c.end_stamp', 'xml_cdr_start'],
		'duration' => ['c.duration', 'xml_cdr_duration'],
		'billsec' => ['c.billsec', 'xml_cdr_duration'],
		'status' => ['c.status', 'xml_cdr_status'],
		'missed_call' => ['c.missed_call', 'xml_cdr_status'],
		'hangup_cause' => ['c.hangup_cause', 'xml_cdr_hangup_cause'],
		'recording' => ["(coalesce(c.record_path, '') <> '' and coalesce(c.record_name, '') <> '')", 'xml_cdr_recording'],
		'pdd_ms' => ['c.pdd_ms', 'xml_cdr_pdd'],
		'rtp_audio_in_mos' => ['c.rtp_audio_in_mos', 'xml_cdr_mos'],
		'read_codec' => ['c.read_codec', 'xml_cdr_codecs'],
		'write_codec' => ['c.write_codec', 'xml_cdr_codecs'],
		'accountcode' => ['c.accountcode', 'xml_cdr_account_code'],
		'bridge_uuid' => ['c.bridge_uuid', null],
	];

	/**
	 * Accepted query parameters: name => column whose permission is needed to
	 * filter on it (null = none).
	 */
	const filters = [
		'start' => null,
		'end' => null,
		'direction' => 'direction',
		'extension' => 'extension',
		'extension_uuid' => 'extension',
		'caller_id_number' => 'caller_id_number',
		'destination_number' => 'destination_number',
		'status' => 'status',
		'hangup_cause' => 'hangup_cause',
		'missed' => 'missed_call',
		'duration_min' => 'billsec',
		'duration_max' => 'billsec',
		'order' => null,
		'limit' => null,
		'offset' => null,
		'domain_uuid' => null,
	];

	/**
	 * The channel variables of the stored record that details=true returns.
	 * Anything else in the record is never sent: it holds SIP authentication
	 * data, SDP, provider headers, dialed digits and application arguments.
	 */
	const detail_variables = [
		//the call and its legs
		'uuid', 'call_uuid', 'bridge_uuid', 'signal_bond', 'originate_signal_bond', 'originating_leg_uuid',
		'originated_legs', 'last_bridge_to', 'channel_name', 'direction', 'call_direction', 'domain_name',
		'user_context', 'extension_uuid', 'ring_group_uuid', 'ivr_menu_uuid', 'call_center_queue_uuid',
		'accountcode', 'last_app', 'missed_call',
		//caller id
		'caller_id_name', 'caller_id_number', 'caller_destination', 'callee_id_name', 'callee_id_number',
		'effective_caller_id_name', 'effective_caller_id_number', 'outbound_caller_id_name',
		'outbound_caller_id_number', 'origination_callee_id_name',
		//codecs
		'read_codec', 'read_rate', 'write_codec', 'write_rate', 'original_read_codec', 'original_read_rate',
		'rtp_use_codec_name', 'rtp_use_codec_rate', 'rtp_use_codec_ptime', 'rtp_use_codec_channels',
		'ep_codec_string', 'absolute_codec_string', 'dtmf_type',
		//how the call ended
		'hangup_cause', 'hangup_cause_q850', 'sip_hangup_disposition', 'sip_hangup_phrase', 'sip_term_status',
		'sip_term_cause', 'sip_invite_failure_status', 'sip_invite_failure_phrase', 'proto_specific_hangup_cause',
		'bridge_hangup_cause', 'last_bridge_hangup_cause', 'originate_disposition', 'originate_failed_cause',
		'endpoint_disposition', 'DIALSTATUS',
		//network and device
		'sip_user_agent', 'sofia_profile_name', 'sip_call_id', 'sip_network_ip', 'sip_network_port',
		'sip_received_ip', 'sip_received_port', 'sip_via_protocol', 'sip_nat_detected', 'sip_local_network_addr',
		'remote_media_ip', 'remote_media_port', 'local_media_ip', 'local_media_port', 'advertised_media_ip',
		'sip_from_user', 'sip_from_host', 'sip_to_user', 'sip_to_host', 'sip_req_user', 'sip_req_host',
		//times
		'start_stamp', 'answer_stamp', 'end_stamp', 'start_epoch', 'answer_epoch', 'end_epoch', 'duration',
		'mduration', 'billsec', 'billmsec', 'waitsec', 'answersec', 'progresssec', 'progress_mediasec',
		'hold_accum_seconds',
		//audio quality
		'rtp_audio_in_mos', 'rtp_audio_in_quality_percentage', 'rtp_audio_in_packet_count',
		'rtp_audio_in_skip_packet_count', 'rtp_audio_in_flaw_total', 'rtp_audio_in_jitter_min_variance',
		'rtp_audio_in_jitter_max_variance', 'rtp_audio_in_jitter_loss_rate', 'rtp_audio_out_packet_count',
	];

	const uuid_pattern = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

	const directions = ['inbound', 'outbound', 'local'];
	const statuses = ['answered', 'missed', 'no_answer', 'voicemail', 'cancelled', 'busy', 'failed'];

	/**
	 * GET /v1/call_records
	 */
	public function index(): void {
		$this->require_permission('xml_cdr_view');
		$query = $this->request->query;

		//reject unknown parameters so a mistyped filter does not return unfiltered calls
		foreach ($query as $name => $value) {
			if (!array_key_exists($name, self::filters)) {
				throw new api_exception(400, 'invalid_parameter', "Unknown parameter '$name'.");
			}
			if (!is_string($value)) {
				throw new api_exception(400, 'invalid_parameter', "The '$name' parameter must be a single value.");
			}
			$column = self::filters[$name];
			if ($value !== '' && $column !== null) {
				$permission = self::columns[$column][1];
				if ($permission !== null && !permission_exists($permission)) {
					throw new api_exception(403, 'forbidden', "Filtering on '$name' requires the '$permission' permission.");
				}
			}
		}

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, 1000000);
		$order = $this->filter('order');
		if ($order === null) {
			$order = 'desc';
		}
		if ($order !== 'asc' && $order !== 'desc') {
			throw new api_exception(400, 'invalid_parameter', "The 'order' parameter must be 'asc' or 'desc'.");
		}

		//time window on start_stamp; the last 24 hours unless a start is given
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

		//the domain, the user's calls and the legs the user may see
		$parameters = [];
		$where = $this->scope($parameters);
		if ($where === null) {
			$this->respond([], 0, $limit, $offset, false, false, $start, $end);
		}

		$where .= "and c.start_stamp >= :start_stamp_begin::timestamptz ";
		$parameters['start_stamp_begin'] = $start->format('Y-m-d H:i:s.uP');
		if ($end !== null) {
			$where .= "and c.start_stamp <= :start_stamp_end::timestamptz ";
			$parameters['start_stamp_end'] = $end->format('Y-m-d H:i:s.uP');
		}

		//filters
		$direction = $this->filter('direction');
		if ($direction !== null) {
			if (!in_array($direction, self::directions, true)) {
				throw new api_exception(400, 'invalid_parameter', "The 'direction' parameter must be one of: " . implode(', ', self::directions) . '.');
			}
			$where .= "and c.direction = :direction ";
			$parameters['direction'] = $direction;
		}
		$status = $this->filter('status');
		if ($status !== null) {
			if (!in_array($status, self::statuses, true)) {
				throw new api_exception(400, 'invalid_parameter', "The 'status' parameter must be one of: " . implode(', ', self::statuses) . '.');
			}
			$where .= "and c.status = :status ";
			$parameters['status'] = $status;
		}
		$hangup_cause = $this->filter('hangup_cause');
		if ($hangup_cause !== null) {
			$hangup_cause = strtoupper($hangup_cause);
			if (!preg_match('/^[A-Z0-9_]{1,64}$/', $hangup_cause)) {
				throw new api_exception(400, 'invalid_parameter', "The 'hangup_cause' parameter must be a hangup cause such as NORMAL_CLEARING.");
			}
			$where .= "and c.hangup_cause = :hangup_cause ";
			$parameters['hangup_cause'] = $hangup_cause;
		}
		$missed = $this->filter('missed');
		if ($missed !== null) {
			if ($missed !== 'true' && $missed !== 'false') {
				throw new api_exception(400, 'invalid_parameter', "The 'missed' parameter must be 'true' or 'false'.");
			}
			$where .= $missed === 'true' ? "and c.missed_call = true " : "and c.missed_call is not true ";
		}
		foreach (['duration_min' => '>=', 'duration_max' => '<='] as $name => $operator) {
			$value = $this->filter($name);
			if ($value !== null) {
				if (!preg_match('/^\d{1,9}$/', $value)) {
					throw new api_exception(400, 'invalid_parameter', "The '$name' parameter must be a whole number of seconds.");
				}
				//the GUI's duration is the billed seconds
				$where .= "and c.billsec " . $operator . " :" . $name . " ";
				$parameters[$name] = (int)$value;
			}
		}
		foreach (['caller_id_number', 'destination_number'] as $name) {
			$value = $this->filter($name);
			if ($value !== null) {
				if (!preg_match('/^[A-Za-z0-9+*#._@\-]{1,64}$/', $value)) {
					throw new api_exception(400, 'invalid_parameter', "The '$name' parameter may only contain letters, digits and + * # . _ @ - (64 at most).");
				}
				//as in the GUI a * matches any characters
				if (strpos($value, '*') !== false) {
					$where .= "and c." . $name . " like :" . $name . " ";
					$parameters[$name] = str_replace('*', '%', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value));
				}
				else {
					$where .= "and c." . $name . " = :" . $name . " ";
					$parameters[$name] = $value;
				}
			}
		}
		$extension_uuid = $this->filter('extension_uuid');
		if ($extension_uuid !== null && !preg_match(self::uuid_pattern, $extension_uuid)) {
			throw new api_exception(400, 'invalid_parameter', "The 'extension_uuid' parameter must be a UUID.");
		}
		$extension = $this->filter('extension');
		if ($extension !== null) {
			if ($extension_uuid !== null) {
				throw new api_exception(400, 'invalid_parameter', "Send 'extension' or 'extension_uuid', not both.");
			}
			if (!preg_match('/^[A-Za-z0-9+*#._\-]{1,64}$/', $extension)) {
				throw new api_exception(400, 'invalid_parameter', "The 'extension' parameter must be an extension number.");
			}
			$sql = "select extension_uuid from v_extensions ";
			$sql .= "where domain_uuid = :domain_uuid and (extension = :extension or number_alias = :extension) ";
			$sql .= "order by extension asc limit 1 ";
			$extension_uuid = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'extension' => $extension], 'column');
			if (empty($extension_uuid)) {
				throw new api_exception(400, 'invalid_parameter', "The 'extension' parameter is not an extension in this domain.");
			}
		}
		if ($extension_uuid !== null) {
			$where .= "and c.extension_uuid = :extension_uuid ";
			$parameters['extension_uuid'] = $extension_uuid;
		}

		//count without reading the whole table: stop at the "cdr > limit" setting
		//(the GUI does not count at all and pages up to that many rows)
		$cap = (int)$this->settings->get('cdr', 'limit', 0);
		if ($cap > 0) {
			$sql = "select count(*) from (select 1 from v_xml_cdr as c " . $where . "limit " . $cap . ") as t ";
		}
		else {
			$sql = "select count(*) from v_xml_cdr as c " . $where;
		}
		$total = (int)$this->database->select($sql, $parameters, 'column');

		//one row more than asked for shows whether there is a next page
		$sql = "select " . $this->select_list() . " from v_xml_cdr as c ";
		$sql .= "left join v_extensions as e on e.extension_uuid = c.extension_uuid and e.domain_uuid = c.domain_uuid ";
		$sql .= $where;
		$sql .= "order by c.start_stamp " . $order . ", c.xml_cdr_uuid " . $order . " ";
		$sql .= "limit " . ($limit + 1) . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		$has_more = count($rows) > $limit;
		if ($has_more) {
			array_pop($rows);
		}
		$total_capped = $cap > 0 && $total >= $cap;

		//a page past the cap still proves that many rows exist
		if (!empty($rows)) {
			$total = max($total, $offset + count($rows) + ($has_more ? 1 : 0));
		}

		$this->respond($rows, $total, $limit, $offset, $total_capped, $has_more, $start, $end);
	}

	/**
	 * GET /v1/call_records/<uuid>
	 * GET /v1/call_records/<uuid>?details=true
	 * The same columns as the list, and with details=true what the GUI's
	 * details page shows. A call the user may not see gives 404.
	 */
	public function show(string $id): void {
		$this->require_permission('xml_cdr_view');
		$details = $this->filter('details');
		if ($details !== null && $details !== 'true' && $details !== 'false') {
			throw new api_exception(400, 'invalid_parameter', "The 'details' parameter must be 'true' or 'false'.");
		}
		if ($details === 'true') {
			$this->require_permission('xml_cdr_details');
		}
		if (!preg_match(self::uuid_pattern, $id)) {
			throw new api_exception(404, 'not_found', 'Call record not found.');
		}

		$parameters = [];
		$where = $this->scope($parameters);
		$row = null;
		if ($where !== null) {
			$sql = "select " . $this->select_list() . " from v_xml_cdr as c ";
			$sql .= "left join v_extensions as e on e.extension_uuid = c.extension_uuid and e.domain_uuid = c.domain_uuid ";
			$sql .= $where . "and c.xml_cdr_uuid = :xml_cdr_uuid ";
			$parameters['xml_cdr_uuid'] = $id;
			$row = $this->database->select($sql, $parameters, 'row');
		}
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Call record not found.');
		}
		if ($details === 'true') {
			$row['details'] = $this->details($id, $where, $parameters);
		}
		api_response::data($row);
	}

	/**
	 * GET /v1/call_records/<uuid>/recording
	 * The recording of the call as a file. The GUI shows its play and download
	 * buttons with xml_cdr_recording and one of xml_cdr_recording_play and
	 * xml_cdr_recording_download.
	 */
	public function member_get(string $id, string $name): void {
		if ($name !== 'recording') {
			throw new api_exception(404, 'not_found', 'Resource not found.');
		}
		$this->require_permission('xml_cdr_view');
		$this->require_permission('xml_cdr_recording');
		if (!permission_exists('xml_cdr_recording_play') && !permission_exists('xml_cdr_recording_download')) {
			throw new api_exception(403, 'forbidden', "This user does not have the 'xml_cdr_recording_download' permission.");
		}
		if (!preg_match(self::uuid_pattern, $id)) {
			throw new api_exception(404, 'not_found', 'Call record not found.');
		}

		//only a call the list would show to the user
		$parameters = [];
		$where = $this->scope($parameters);
		$row = null;
		if ($where !== null) {
			$sql = "select c.record_path, c.record_name from v_xml_cdr as c ";
			$sql .= $where . "and c.xml_cdr_uuid = :xml_cdr_uuid ";
			$parameters['xml_cdr_uuid'] = $id;
			$row = $this->database->select($sql, $parameters, 'row');
		}
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Call record not found.');
		}
		$file = $this->recording_file($row['record_path'], $row['record_name']);
		api_response::file($file, api_response::audio_type(pathinfo($file, PATHINFO_EXTENSION)), (string)$row['record_name']);
	}

	/**
	 * The real path of a recording, or 404. The path and the name come from
	 * the call record, which FreeSWITCH writes from channel variables, so the
	 * file must be an audio file inside the recordings directory of the
	 * current domain: <switch recordings>/<domain name>.
	 */
	protected function recording_file($record_path, $record_name): string {
		$record_path = trim((string)$record_path);
		$record_name = trim((string)$record_name);
		$directory = (string)$this->settings->get('switch', 'recordings', '');
		if ($record_path === '' || $directory === ''
			|| !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', (string)$this->domain_name)
			|| !preg_match('/^[^\/\\\\\x00-\x1f]+\.(wav|mp3|ogg)$/i', $record_name)
			|| $record_name[0] === '.') {
			throw new api_exception(404, 'not_found', 'Recording not found.');
		}
		try {
			$file = $this->file_within($record_path . '/' . $record_name, $directory . '/' . $this->domain_name);
		}
		catch (api_exception $e) {
			throw new api_exception(404, 'not_found', 'Recording not found.');
		}
		//the real file, after symbolic links, must be audio as well
		if (api_response::audio_type(pathinfo($file, PATHINFO_EXTENSION)) === null) {
			throw new api_exception(404, 'not_found', 'Recording not found.');
		}
		return $file;
	}

	/**
	 * What xml_cdr_details.php shows beyond the list columns.
	 *
	 * @param string $id         The call record, already found with $where
	 * @param string $where      The scope the record was found with
	 * @param array  $parameters The parameters of $where and xml_cdr_uuid
	 */
	private function details(string $id, string $where, array $parameters): array {
		//the values the page reads from the call record
		$sql = "select c.direction, c.status, c.call_disposition, c.json, c.call_flow from v_xml_cdr as c ";
		$sql .= $where . "and c.xml_cdr_uuid = :xml_cdr_uuid ";
		$record = $this->database->select($sql, $parameters, 'row');
		$record = is_array($record) ? $record : [];

		//the json record and the call flow are in their own tables unless they were saved with the call record
		$related = ['domain_uuid' => $this->domain_uuid, 'xml_cdr_uuid' => $id];
		$json = trim((string)($record['json'] ?? ''));
		if ($json === '') {
			$sql = "select json from v_xml_cdr_json where xml_cdr_uuid = :xml_cdr_uuid and domain_uuid = :domain_uuid limit 1 ";
			$json = trim((string)$this->database->select($sql, $related, 'column'));
		}
		$call_flow = trim((string)($record['call_flow'] ?? ''));
		if ($call_flow === '') {
			$sql = "select call_flow from v_xml_cdr_flow where xml_cdr_uuid = :xml_cdr_uuid and domain_uuid = :domain_uuid limit 1 ";
			$call_flow = trim((string)$this->database->select($sql, $related, 'column'));
		}
		$call_details = null;
		if ($json !== '') {
			$call_details = json_decode($json, true);
			if (!is_array($call_details)) {
				$call_details = json_decode(stripslashes($json), true);
			}
		}
		$call_details = is_array($call_details) ? $call_details : null;
		$variables = is_array($call_details['variables'] ?? null) ? $call_details['variables'] : [];

		//the page's summary
		$details = [];
		if (permission_exists('xml_cdr_call_disposition')) {
			$details['call_disposition'] = $record['call_disposition'] ?? null;
		}
		if (($record['direction'] ?? '') === 'outbound') {
			$details['outbound_caller_id_name'] = $this->variable($variables, 'outbound_caller_id_name');
			$details['outbound_caller_id_number'] = $this->variable($variables, 'outbound_caller_id_number');
		}
		$details['call_flow'] = $this->call_flow($record, $call_details, $call_flow);
		$details['transcription'] = $this->transcription($id);

		//the audio statistics
		if (permission_exists('xml_cdr_call_stats')) {
			$details['call_stats'] = null;
			$audio = $call_details['call-stats']['audio'] ?? null;
			if (is_array($audio)) {
				foreach ($audio as $side => $values) {
					if (!is_string($side) || !is_array($values)) {
						continue;
					}
					foreach ($values as $key => $value) {
						if (is_scalar($value)) {
							$details['call_stats'][$side][$key] = urldecode((string)$value);
						}
					}
				}
			}
		}

		//the listed channel variables; the page shows the variables with this permission
		if (permission_exists('xml_cdr_variables')) {
			$details['variables'] = null;
			foreach (self::detail_variables as $key) {
				$value = $this->variable($variables, $key);
				if ($value !== null) {
					$details['variables'][$key] = $value;
				}
			}
		}
		return $details;
	}

	/**
	 * A channel variable as the page shows it, null when it is not set.
	 */
	private function variable(array $variables, string $key): ?string {
		$value = $variables[$key] ?? null;
		if (is_array($value)) {
			$value = implode(array_filter($value, 'is_scalar'));
		}
		if (!is_scalar($value)) {
			return null;
		}
		$value = urldecode((string)$value);
		return $value === '' ? null : $value;
	}

	/**
	 * The call flow summary of the details page: each application the call
	 * went through. Built by xml_cdr::call_flow_summary() like the page.
	 */
	private function call_flow(array $record, ?array $call_details, string $call_flow): array {
		$summary = [];
		//the class reads this for its debug output and sets the default time zone
		unset($_REQUEST['debug']);
		$default_time_zone = date_default_timezone_get();
		ob_start();
		try {
			$setting_array = ['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid];
			$setting_array['destinations'] = new destinations($setting_array);
			$xml_cdr = new xml_cdr($setting_array);
			$xml_cdr->call_direction = (string)($record['direction'] ?? '');
			$xml_cdr->status = (string)($record['status'] ?? '');
			if ($call_flow === '') {
				//get the call flow from the json record
				$xml_cdr->call_details = $call_details;
				$call_flow_array = $call_details === null ? null : $xml_cdr->call_flow();
			}
			else {
				$call_flow_array = json_decode($call_flow, true);
			}
			$summary = $xml_cdr->call_flow_summary(is_array($call_flow_array) ? $call_flow_array : []);
		}
		catch (Throwable $e) {
			error_log('api: call flow summary failed: ' . $e->getMessage());
			$summary = [];
		}
		ob_end_clean();
		date_default_timezone_set($default_time_zone);

		//the page's columns, without the links to the GUI
		$time_zone = $this->time_zone();
		$rows = [];
		foreach (is_array($summary) ? $summary : [] as $row) {
			$item = [];
			$item['application'] = $this->text($row['application_name'] ?? null);
			$item['application_label'] = $this->text($row['application_label'] ?? null);
			$item['source_number'] = $this->text($row['source_number'] ?? null);
			$item['source_uuid'] = $this->text($row['source_uuid'] ?? null);
			$item['destination_number'] = $this->text($row['destination_number'] ?? null);
			$item['destination_uuid'] = $this->text($row['destination_uuid'] ?? null);
			$item['destination_label'] = $this->text($row['destination_label'] ?? null);
			$item['status'] = $this->text($row['destination_status'] ?? null);
			foreach (['start' => 'start_epoch', 'end' => 'end_epoch'] as $name => $key) {
				$epoch = is_numeric($row[$key] ?? null) ? (int)$row[$key] : 0;
				$item[$name . '_epoch'] = $epoch > 0 ? $epoch : null;
				$item[$name . '_stamp'] = $epoch > 0 ? (new DateTimeImmutable('@' . $epoch))->setTimezone($time_zone)->format(DATE_ATOM) : null;
			}
			$item['duration_seconds'] = is_numeric($row['duration_seconds'] ?? null) ? (int)$row['duration_seconds'] : null;
			$rows[] = $item;
		}
		return $rows;
	}

	/**
	 * A value of the call flow summary as text, null when empty.
	 */
	private function text($value): ?string {
		$value = is_scalar($value) ? trim(urldecode((string)$value)) : '';
		return $value === '' ? null : $value;
	}

	/**
	 * True when the GUI shows transcripts: transcribe > enabled with an engine.
	 */
	protected function transcribe_enabled(): bool {
		return filter_var($this->settings->get('transcribe', 'enabled', false), FILTER_VALIDATE_BOOLEAN)
			&& !empty($this->settings->get('transcribe', 'engine', ''));
	}

	/**
	 * The transcript of a call's recording as the details page shows it: the
	 * spoken segments and the summary. Null when transcription is not in use
	 * or the call has no transcript.
	 */
	protected function transcription(string $xml_cdr_uuid): ?array {
		if (!$this->transcribe_enabled()) {
			return null;
		}
		$sql = "select transcript_json, transcript_summary from v_xml_cdr_transcripts ";
		$sql .= "where xml_cdr_uuid = :xml_cdr_uuid and domain_uuid = :domain_uuid limit 1 ";
		$row = $this->database->select($sql, ['xml_cdr_uuid' => $xml_cdr_uuid, 'domain_uuid' => $this->domain_uuid], 'row');
		if (empty($row) || !is_array($row)) {
			return null;
		}
		$transcript = json_decode((string)($row['transcript_json'] ?? ''), true);
		$segments = [];
		foreach (is_array($transcript['segments'] ?? null) ? $transcript['segments'] : [] as $segment) {
			if (!is_array($segment) || !is_scalar($segment['text'] ?? null)) {
				continue;
			}
			$segments[] = [
				'speaker' => is_scalar($segment['speaker'] ?? null) ? (string)$segment['speaker'] : null,
				'start' => is_numeric($segment['start'] ?? null) ? (float)$segment['start'] : null,
				'end' => is_numeric($segment['end'] ?? null) ? (float)$segment['end'] : null,
				'text' => trim((string)$segment['text']),
			];
		}
		$summary = trim((string)($row['transcript_summary'] ?? ''));
		if (empty($segments) && $summary === '') {
			return null;
		}
		return ['segments' => $segments, 'summary' => $summary === '' ? null : $summary];
	}

	/**
	 * The where clause every query starts with: the domain, the calls the
	 * user may see and the legs the GUI hides.
	 *
	 * @param array $parameters Receives the bound parameters
	 *
	 * @return string|null Null when the user may not see any call
	 */
	protected function scope(array &$parameters): ?string {
		$where = "where c.domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;

		//without xml_cdr_domain only show the user the calls of their extensions
		if (!permission_exists('xml_cdr_domain')) {
			$assigned = $this->assigned_extension_uuids();
			if (empty($assigned)) {
				return null;
			}
			$names = [];
			foreach ($assigned as $i => $uuid) {
				$names[] = ':assigned_extension_uuid_' . $i;
				$parameters['assigned_extension_uuid_' . $i] = $uuid;
			}
			$where .= "and c.extension_uuid in (" . implode(', ', $names) . ") ";
		}

		//only the a leg without xml_cdr_b_leg
		if (!permission_exists('xml_cdr_b_leg')) {
			$where .= "and c.leg = 'a' ";
		}
		//exclude ring group legs that were not answered
		if (!permission_exists('xml_cdr_lose_race')) {
			$where .= "and c.hangup_cause != 'LOSE_RACE' ";
		}
		//show agent originated legs only to those with the permission
		if (!permission_exists('xml_cdr_cc_agent_leg')) {
			$where .= "and (c.cc_side is null or c.cc_side != 'agent') ";
		}
		return $where;
	}

	/**
	 * The enabled extensions assigned to the API key's user in this domain;
	 * what the GUI keeps in $_SESSION['user']['extension'] after login.
	 */
	private function assigned_extension_uuids(): array {
		if (!is_uuid($this->user_uuid)) {
			return [];
		}
		$sql = "select e.extension_uuid from v_extension_users as u, v_extensions as e ";
		$sql .= "where e.domain_uuid = :domain_uuid ";
		$sql .= "and e.extension_uuid = u.extension_uuid ";
		$sql .= "and u.user_uuid = :user_uuid ";
		$sql .= "and e.enabled = 'true' ";
		$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'user_uuid' => $this->user_uuid], 'all');
		$uuids = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			if (is_uuid($row['extension_uuid'])) {
				$uuids[] = $row['extension_uuid'];
			}
		}
		return $uuids;
	}

	/**
	 * The columns the user may see.
	 */
	private function select_list(): string {
		$list = [];
		foreach (self::columns as $name => [$sql, $permission]) {
			if ($permission === null || permission_exists($permission)) {
				$list[] = $sql . ' as ' . $name;
			}
		}
		return implode(', ', $list);
	}

	/**
	 * A query parameter as a trimmed string, null when it was not sent or is empty.
	 */
	protected function filter(string $name): ?string {
		$value = $this->request->query[$name] ?? '';
		$value = is_string($value) ? trim($value) : '';
		return $value === '' ? null : $value;
	}

	/**
	 * The domain's time zone, used for a date-time sent without an offset.
	 */
	protected function time_zone(): DateTimeZone {
		try {
			return new DateTimeZone((string)$this->settings->get('domain', 'time_zone', date_default_timezone_get()));
		}
		catch (Throwable $e) {
			return new DateTimeZone(date_default_timezone_get());
		}
	}

	/**
	 * Parse an ISO 8601 date or date-time.
	 */
	protected function date_time(string $name, string $value, DateTimeZone $time_zone): DateTimeImmutable {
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

	/**
	 * Send the list with the window that was used.
	 */
	protected function respond(array $rows, int $total, int $limit, int $offset, bool $total_capped, bool $has_more, DateTimeImmutable $start, ?DateTimeImmutable $end): void {
		api_response::send(200, [
			'data' => $rows,
			'meta' => [
				'total' => $total,
				'limit' => $limit,
				'offset' => $offset,
				'total_capped' => $total_capped,
				'has_more' => $has_more,
				'start' => $start->format(DATE_ATOM),
				'end' => $end === null ? null : $end->format(DATE_ATOM),
			],
		]);
	}

}

?>
