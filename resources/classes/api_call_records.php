<?php

/**
 * /v1/call_records
 *
 * Call detail records (CDR), read-only.
 *
 *   GET /v1/call_records?start=2026-11-27T00:00:00Z&direction=inbound&missed=true
 *
 * Follows app/xml_cdr/xml_cdr.php and xml_cdr_inc.php: the same permissions
 * (xml_cdr_view, the per-column permissions, xml_cdr_b_leg, xml_cdr_lose_race
 * and xml_cdr_cc_agent_leg), and the same rule that a user without
 * xml_cdr_domain only sees the calls of the extensions assigned to them.
 *
 * Differences from the GUI:
 * - The list always has a time window on start_stamp; the last 24 hours when
 *   no start is given. The GUI lists the newest rows with no window.
 * - Like the GUI, the rows are not counted in full: the total stops at the
 *   "cdr > limit" setting. meta.total_capped and meta.has_more tell the
 *   client when there is more.
 *
 * Left out: the raw xml/json record, the call flow, call logs, transcripts,
 * recording download, custom "cdr > field" columns, statistics, the archive
 * database ("cdr > archive_database"), listing all domains (xml_cdr_all) and
 * deleting records.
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
		if ($extension_uuid !== null && !preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $extension_uuid)) {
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
	 * The same columns as the list. A call the user may not see gives 404.
	 */
	public function show(string $id): void {
		$this->require_permission('xml_cdr_view');
		if (!preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $id)) {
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
		api_response::data($row);
	}

	/**
	 * The where clause every query starts with: the domain, the calls the
	 * user may see and the legs the GUI hides.
	 *
	 * @param array $parameters Receives the bound parameters
	 *
	 * @return string|null Null when the user may not see any call
	 */
	private function scope(array &$parameters): ?string {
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
	private function filter(string $name): ?string {
		$value = $this->request->query[$name] ?? '';
		$value = is_string($value) ? trim($value) : '';
		return $value === '' ? null : $value;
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
	 * Parse an ISO 8601 date or date-time.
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

	/**
	 * Send the list with the window that was used.
	 */
	private function respond(array $rows, int $total, int $limit, int $offset, bool $total_capped, bool $has_more, DateTimeImmutable $start, ?DateTimeImmutable $end): void {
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
