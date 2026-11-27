<?php

/**
 * /v1/call_broadcasts
 *
 * A call broadcast is a saved campaign: a list of phone numbers that the PBX
 * calls and, when a call is answered, connects to a number in the domain's
 * dialplan (an extension, an IVR menu, a recording...).
 *
 *   POST /v1/call_broadcasts
 *   {"broadcast_name": "Reminder", "broadcast_caller_id_number": "15105550100",
 *    "broadcast_destination_data": "101", "phone_numbers": ["15105550101", "15105550102|Doe,John"]}
 *
 *   POST /v1/call_broadcasts/<uuid>/start     places the calls
 *   POST /v1/call_broadcasts/<uuid>/stop      cancels the calls that have not started yet
 *
 * Follows app/call_broadcast/call_broadcast_edit.php for the saved record and
 * call_broadcast_send.php / call_broadcast_stop.php for start and stop: the
 * same sched_api group, timing, channel variables and dial string.
 *
 * Differences from the GUI:
 * - broadcast_start_time is the number of seconds to wait after start, which
 *   is what the GUI stores (it converts the date picked in the form to
 *   seconds from the time of saving).
 * - The phone numbers are a list of strings and are checked; the GUI takes
 *   any text or an uploaded file.
 * - The destination must be an extension of the domain or a destination the
 *   destinations class accepts; the GUI takes any text.
 * - Start refuses a broadcast with more than max_phone_numbers numbers, with
 *   no caller ID number, no destination, or with a stored value that cannot be
 *   put safely in the command, and it calls a number that is listed twice
 *   only once. Stop needs the broadcast to be in the current domain.
 * - toll_allow is sent empty on start, as call_broadcast_send.php does (it
 *   never reads broadcast_toll_allow).
 *
 * Left out: uploading the number list as a file, copy, the billing app's
 * account code check, and the command line overrides of
 * call_broadcast_send.php. The table has no "enabled" column and the app has
 * no settings, so there is nothing to check for those.
 */
class api_call_broadcasts extends api_resource {

	const app_name = 'call_broadcast';
	const app_uuid = 'efc11f6b-ed73-9955-4d4d-3a1bed75a056';

	/**
	 * The most phone numbers a broadcast may have, when saved through the API
	 * and when started. The GUI has no limit and no setting for one, so this
	 * is a fixed, deliberately low number: every number is one outbound call.
	 */
	const max_phone_numbers = 500;

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'broadcast_name' => ['string', null],
		'broadcast_description' => ['string', null],
		'broadcast_start_time' => ['integer', 'call_broadcast_start_time'],
		'broadcast_timeout' => ['integer', 'call_broadcast_timeout'],
		'broadcast_concurrent_limit' => ['integer', 'call_broadcast_concurrent_limit'],
		'broadcast_caller_id_name' => ['string', 'call_broadcast_caller_id'],
		'broadcast_caller_id_number' => ['string', 'call_broadcast_caller_id'],
		'broadcast_destination_data' => ['string', 'call_broadcast_destination_number'],
		'broadcast_avmd' => ['boolean', 'call_broadcast_voicemail_detection'],
		'broadcast_accountcode' => ['string', 'call_broadcast_accountcode'],
		'broadcast_toll_allow' => ['string', 'call_broadcast_toll_allow'],
	];

	const read_only = ['call_broadcast_uuid', 'domain_uuid', 'insert_date', 'update_date', 'phone_number_count'];

	/**
	 * Every value that is put in a command on start must match one of these,
	 * whether it comes from the request or from the database. None of them
	 * allows a comma, quote, brace, bracket, pipe, backslash, dollar sign or
	 * control character, and only the caller ID name allows a space (it is
	 * sent inside quotes), so a value cannot add a channel variable, another
	 * dial string or another command.
	 */
	const uuid_pattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
	const phone_number_pattern = '/^[0-9]{2,20}$/D';
	const caller_id_name_pattern = '/^[A-Za-z0-9._+*#\-]+( [A-Za-z0-9._+*#\-]+)*$/D';
	const caller_id_number_pattern = '/^[0-9]{1,20}$/D';
	const destination_pattern = '/^[0-9*#]{1,32}$/D';
	const accountcode_pattern = '/^[A-Za-z0-9._@\-]{1,128}$/D';
	const domain_pattern = '/^[A-Za-z0-9._\-]{1,128}$/D';

	/**
	 * A name or note after a phone number ("15105550101|Doe,John"). It is
	 * saved with the number and never sent to the switch.
	 */
	const label_pattern = '/^[\p{L}\p{N} ,._\'\-]{1,64}$/Du';

	/**
	 * GET /v1/call_broadcasts?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('call_broadcast_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(broadcast_name) like :search or lower(broadcast_description) like :search ";
			$where .= "or lower(broadcast_caller_id_name) like :search or broadcast_caller_id_number like :search";
			if (permission_exists('call_broadcast_phone_numbers')) {
				$where .= " or lower(broadcast_phone_numbers) like :search";
			}
			$where .= ") ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_call_broadcasts " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_call_broadcasts " . $where;
		$sql .= "order by broadcast_name asc, call_broadcast_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];

		api_response::collection(array_map([$this, 'format'], $rows), $total, $limit, $offset);
	}

	/**
	 * GET /v1/call_broadcasts/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('call_broadcast_view');
		api_response::data($this->format($this->find($id)));
	}

	/**
	 * POST /v1/call_broadcasts
	 * Saves the broadcast. No call is placed until it is started.
	 */
	public function create(): void {
		$this->require_permission('call_broadcast_add');
		$input = $this->input();

		//the name and, as in the GUI, the phone numbers are required
		$errors = [];
		if (!isset($input['broadcast_name']) || $input['broadcast_name'] === '') {
			$errors['broadcast_name'] = 'Required.';
		}
		if (!isset($input['broadcast_phone_numbers']) || $input['broadcast_phone_numbers'] === '') {
			$errors['phone_numbers'] = 'Required. A list with at least one phone number.';
		}
		$this->stop_on_errors($errors);

		//the defaults of the form, for the fields the user is allowed to set
		$record = $input;
		if (permission_exists('call_broadcast_voicemail_detection') && !isset($record['broadcast_avmd'])) {
			$record['broadcast_avmd'] = 'true';
		}
		if (permission_exists('call_broadcast_accountcode') && ($record['broadcast_accountcode'] ?? '') === '') {
			$record['broadcast_accountcode'] = $this->domain_name;
		}
		$record['call_broadcast_uuid'] = uuid();
		$record['domain_uuid'] = $this->domain_uuid;

		$this->save(['call_broadcasts' => [$record]], self::app_name, self::app_uuid);
		api_response::data($this->format($this->find($record['call_broadcast_uuid'])), 201);
	}

	/**
	 * PUT or PATCH /v1/call_broadcasts/<uuid>
	 * Only the fields that are sent are changed. If "phone_numbers" is sent it
	 * replaces the whole list. Calls that are already scheduled are not
	 * changed; stop and start the broadcast again for that.
	 */
	public function update(string $id): void {
		$this->require_permission('call_broadcast_edit');
		$this->find($id);
		$input = $this->input();
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		if (array_key_exists('broadcast_name', $input) && $input['broadcast_name'] === '') {
			$errors['broadcast_name'] = 'Cannot be empty.';
		}
		if (array_key_exists('broadcast_phone_numbers', $input) && $input['broadcast_phone_numbers'] === '') {
			$errors['phone_numbers'] = 'Cannot be empty.';
		}
		$this->stop_on_errors($errors);

		$record = $input;
		$record['call_broadcast_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;

		$this->save(['call_broadcasts' => [$record]], self::app_name, self::app_uuid);
		api_response::data($this->format($this->find($id)));
	}

	/**
	 * DELETE /v1/call_broadcasts/<uuid>
	 * Removes the saved broadcast. Like the GUI it does not cancel calls that
	 * are already scheduled; stop the broadcast first.
	 */
	public function delete(string $id): void {
		$this->require_permission('call_broadcast_delete');
		$this->find($id);

		$array['call_broadcasts'][0]['call_broadcast_uuid'] = $id;
		$array['call_broadcasts'][0]['domain_uuid'] = $this->domain_uuid;
		$this->delete_rows($array, [], self::app_name, self::app_uuid);

		$sql = "select count(*) from v_call_broadcasts where call_broadcast_uuid = :call_broadcast_uuid ";
		if ((int)$this->database->select($sql, ['call_broadcast_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The call broadcast could not be deleted.');
		}
		api_response::send(204);
	}

	/**
	 * POST /v1/call_broadcasts/<uuid>/start
	 * POST /v1/call_broadcasts/<uuid>/stop
	 */
	public function member_post(string $id, string $name): void {
		if ($name === 'start') {
			$this->start($id);
		}
		if ($name === 'stop') {
			$this->stop($id);
		}
		throw new api_exception(404, 'not_found', 'Resource not found.');
	}

	/**
	 * Schedule one call for each phone number, as call_broadcast_send.php
	 * does. THIS PLACES REAL OUTBOUND CALLS.
	 */
	private function start(string $id): void {
		$this->require_permission('call_broadcast_send');
		if (!empty($this->request->body)) {
			throw new api_exception(422, 'validation_failed', 'Start takes no fields; change the broadcast first.');
		}
		$row = $this->find($id);

		//every command is built and checked before the first one is sent
		[$commands, $summary] = $this->start_commands($row);

		$event_socket = event_socket::create();
		if (!$event_socket->is_connected()) {
			throw new api_exception(503, 'switch_unavailable', 'The event socket is not connected.');
		}

		$scheduled = 0;
		foreach ($commands as $command) {
			$status = $this->reply(event_socket::command($command));
			if (strpos($status, '+OK') !== 0) {
				error_log('api: call broadcast ' . $id . ' stopped after ' . $scheduled . ' of ' . count($commands) . ' calls: ' . $status);
				$message = $scheduled . ' of ' . count($commands) . ' calls were scheduled before the switch ';
				$message .= $status === '' ? 'stopped answering.' : 'refused one: ' . substr($status, 0, 200);
				$message .= ' Use stop to cancel the ones that were scheduled.';
				throw new api_exception($status === '' ? 503 : 502, $status === '' ? 'switch_unavailable' : 'switch_error', $message, ['scheduled' => (string)$scheduled]);
			}
			$scheduled++;
		}

		api_response::data(['call_broadcast_uuid' => $id, 'scheduled' => $scheduled] + $summary, 202);
	}

	/**
	 * Cancel the calls of the broadcast that have not started yet, as
	 * call_broadcast_stop.php does. Calls in progress are not hung up.
	 */
	private function stop(string $id): void {
		$this->require_permission('call_broadcast_send');
		if (!empty($this->request->body)) {
			throw new api_exception(422, 'validation_failed', 'Stop takes no fields.');
		}
		$this->find($id);

		//the scheduler group is the uuid of the broadcast
		$group = strtolower($id);
		if (!preg_match(self::uuid_pattern, $group)) {
			throw new api_exception(404, 'not_found', 'Call broadcast not found.');
		}
		$command = "sched_del " . $group;

		$event_socket = event_socket::create();
		if (!$event_socket->is_connected()) {
			throw new api_exception(503, 'switch_unavailable', 'The event socket is not connected.');
		}
		$status = $this->reply(event_socket::api($command));
		if ($status === '') {
			throw new api_exception(503, 'switch_unavailable', 'The switch did not answer on the event socket.');
		}

		api_response::data(['call_broadcast_uuid' => $id, 'status' => substr($status, 0, 200)]);
	}

	/**
	 * Build the commands that start the broadcast. Nothing is sent here.
	 *
	 * @param array $row The broadcast as it is in the database
	 *
	 * @return array [list of commands, summary for the response]
	 */
	private function start_commands(array $row): array {
		//values from the database were not necessarily saved through the API, so all are checked here
		$problems = [];
		$call_broadcast_uuid = strtolower((string)$row['call_broadcast_uuid']);
		$domain_uuid = strtolower((string)$this->domain_uuid);
		$domain_name = (string)$this->domain_name;
		if (!preg_match(self::uuid_pattern, $call_broadcast_uuid) || !preg_match(self::uuid_pattern, $domain_uuid) || !preg_match(self::domain_pattern, $domain_name)) {
			throw new api_exception(409, 'unsupported', 'The domain name has characters that cannot be used to place a call.');
		}

		//the caller id name and account code have the defaults of the GUI; the caller id number has none here
		$caller_id_name = trim((string)$row['broadcast_caller_id_name']);
		if ($caller_id_name === '') {
			$caller_id_name = 'anonymous';
		}
		if (strlen($caller_id_name) > 64 || !preg_match(self::caller_id_name_pattern, $caller_id_name)) {
			$problems['broadcast_caller_id_name'] = 'Has characters that cannot be used to place a call.';
		}
		$caller_id_number = trim((string)$row['broadcast_caller_id_number']);
		if ($caller_id_number === '') {
			$problems['broadcast_caller_id_number'] = 'Not set. A broadcast is not started without a caller ID number.';
		}
		elseif (!preg_match(self::caller_id_number_pattern, $caller_id_number)) {
			$problems['broadcast_caller_id_number'] = 'May only contain digits.';
		}
		$accountcode = trim((string)$row['broadcast_accountcode']);
		if ($accountcode === '') {
			$accountcode = $domain_name;
		}
		if (!preg_match(self::accountcode_pattern, $accountcode)) {
			$problems['broadcast_accountcode'] = 'Has characters that cannot be used to place a call.';
		}

		//where the answered calls are sent
		$destination = trim((string)$row['broadcast_destination_data']);
		if ($destination === '') {
			$problems['broadcast_destination_data'] = 'Not set.';
		}
		elseif (!preg_match(self::destination_pattern, $destination) || !$this->valid_destination($destination)) {
			$problems['broadcast_destination_data'] = 'Not an extension or another destination of this domain.';
		}

		//timing: seconds until the first call, and the spread of the calls after it
		$sched_seconds = 3;
		if (is_numeric($row['broadcast_start_time'])) {
			$sched_seconds = (int)$row['broadcast_start_time'];
			if ($sched_seconds < 0 || $sched_seconds > 2678400) {
				$problems['broadcast_start_time'] = 'Must be between 0 and 2678400 seconds.';
			}
		}
		$concurrent_limit = 0;
		if (strlen((string)$row['broadcast_concurrent_limit']) > 0) {
			$concurrent_limit = is_numeric($row['broadcast_concurrent_limit']) ? (int)$row['broadcast_concurrent_limit'] : 0;
			if ($concurrent_limit < 1) {
				$problems['broadcast_concurrent_limit'] = 'Must be 1 or more, or not set.';
			}
		}
		$timeout = 0;
		if (!empty($row['broadcast_timeout'])) {
			$timeout = is_numeric($row['broadcast_timeout']) ? (int)$row['broadcast_timeout'] : 0;
			if ($timeout < 1 || $timeout > 86400) {
				$problems['broadcast_timeout'] = 'Must be between 1 and 86400 seconds, or not set.';
			}
		}

		//the numbers, read the way call_broadcast_send.php reads them
		$phone_numbers = [];
		$duplicates = 0;
		foreach (explode("\n", (string)$row['broadcast_phone_numbers']) as $line) {
			$parts = explode('|', str_replace(';', '|', $line));
			$phone_number = preg_replace('{\D}', '', $parts[0]);
			if ($phone_number === '' || $phone_number === null) {
				continue;
			}
			if (!preg_match(self::phone_number_pattern, $phone_number)) {
				$problems['phone_numbers'] = 'A line of the list does not have a phone number of 2 to 20 digits.';
				break;
			}
			if (isset($phone_numbers[$phone_number])) {
				$duplicates++;
				continue;
			}
			$phone_numbers[$phone_number] = true;
		}
		$phone_numbers = array_map('strval', array_keys($phone_numbers));
		if (empty($phone_numbers) && !isset($problems['phone_numbers'])) {
			$problems['phone_numbers'] = 'The broadcast has no phone numbers.';
		}
		if (count($phone_numbers) > self::max_phone_numbers) {
			$problems['phone_numbers'] = 'The broadcast has ' . count($phone_numbers) . ' phone numbers; at most ' . self::max_phone_numbers . ' can be started through the API.';
		}
		if (!empty($problems)) {
			throw new api_exception(409, 'not_startable', 'The call broadcast cannot be started as it is saved.', $problems);
		}

		//one command for each number, spread out as the GUI does it
		$avmd = $row['broadcast_avmd'] === true || $row['broadcast_avmd'] === 'true';
		$commands = [];
		$first_seconds = $sched_seconds;
		$last_seconds = $sched_seconds;
		$count = 1;
		foreach ($phone_numbers as $phone_number) {
			$commands[] = $this->originate_command($sched_seconds, $call_broadcast_uuid, $phone_number, $caller_id_name, $caller_id_number, $domain_uuid, $domain_name, $accountcode, $avmd, $destination);
			$last_seconds = $sched_seconds;
			if ($concurrent_limit > 0 && $timeout > 0) {
				if ($concurrent_limit === $count) {
					$sched_seconds = $sched_seconds + $timeout;
					$count = 0;
				}
			}
			$count++;
		}

		$summary = [
			'duplicates_skipped' => $duplicates,
			'first_call_in_seconds' => $first_seconds,
			'last_call_in_seconds' => $last_seconds,
			'caller_id_name' => $caller_id_name,
			'caller_id_number' => $caller_id_number,
			'destination' => $destination,
			'accountcode' => $accountcode,
			'avmd' => $avmd,
		];
		return [$commands, $summary];
	}

	/**
	 * Build the command that schedules one call. Every argument must already
	 * be validated against the patterns above.
	 */
	private function originate_command(int $sched_seconds, string $call_broadcast_uuid, string $phone_number, string $caller_id_name, string $caller_id_number, string $domain_uuid, string $domain_name, string $accountcode, bool $avmd, string $destination): string {
		//the channel variables, as call_broadcast_send.php sets them
		$channel_variables = "ignore_early_media=true";
		$channel_variables .= ",origination_number=" . $phone_number;
		$channel_variables .= ",origination_caller_id_name='" . $caller_id_name . "'";
		$channel_variables .= ",origination_caller_id_number=" . $caller_id_number;
		$channel_variables .= ",domain_uuid=" . $domain_uuid;
		$channel_variables .= ",domain=" . $domain_name;
		$channel_variables .= ",domain_name=" . $domain_name;
		$channel_variables .= ",accountcode='" . $accountcode . "'";
		$channel_variables .= ",toll_allow=''";
		if ($avmd) {
			$channel_variables .= ",execute_on_answer='avmd start'";
		}

		//call the number through the domain's dialplan, and send the answered call to the destination
		$origination_url = "{" . $channel_variables . "}loopback/" . $phone_number . "/" . $domain_name;
		$command = "bgapi sched_api +" . $sched_seconds . " " . $call_broadcast_uuid . " bgapi originate " . $origination_url . " " . $destination . " XML " . $domain_name;

		//the last line of defence: the whole command must have exactly this shape
		$uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
		$domain = '[A-Za-z0-9._\-]{1,128}';
		$pattern = '/^bgapi sched_api \+[0-9]{1,9} ' . $uuid . ' bgapi originate ';
		$pattern .= '\{ignore_early_media=true,origination_number=[0-9]{2,20}';
		$pattern .= ',origination_caller_id_name=\'[A-Za-z0-9._+*# \-]{1,64}\'';
		$pattern .= ',origination_caller_id_number=[0-9]{1,20}';
		$pattern .= ',domain_uuid=' . $uuid . ',domain=' . $domain . ',domain_name=' . $domain;
		$pattern .= ',accountcode=\'[A-Za-z0-9._@\-]{1,128}\',toll_allow=\'\'';
		$pattern .= '(,execute_on_answer=\'avmd start\')?';
		$pattern .= '\}loopback\/[0-9]{2,20}\/' . $domain . ' [0-9*#]{1,32} XML ' . $domain . '$/D';
		if (!preg_match($pattern, $command) || substr_count($command, '{') !== 1 || substr_count($command, '}') !== 1) {
			throw new api_exception(500, 'internal_error', 'An internal error occurred.');
		}
		return $command;
	}

	/**
	 * The text of an event socket reply, on one line.
	 */
	private function reply($result): string {
		if (is_array($result)) {
			$result = $result['Reply-Text'] ?? '';
		}
		return is_string($result) ? trim(preg_replace('/[\r\n]+/', ' ', $result)) : '';
	}

	/**
	 * The number answered calls are sent to must be an extension of the
	 * domain or a destination the destinations class offers in the GUI.
	 */
	private function valid_destination(string $number): bool {
		$sql = "select count(*) from v_extensions where domain_uuid = :domain_uuid and (extension = :number or number_alias = :number) ";
		if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'number' => $number], 'column') !== 0) {
			return true;
		}
		$validator = new destinations(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
		return (bool)$validator->valid('transfer:' . $number . ' XML ' . $this->domain_name);
	}

	private function columns(): string {
		return 'call_broadcast_uuid, domain_uuid, insert_date, update_date, ' . implode(', ', array_keys(self::fields)) . ', broadcast_phone_numbers';
	}

	private function find(string $id): array {
		$sql = "select " . $this->columns() . " from v_call_broadcasts ";
		$sql .= "where domain_uuid = :domain_uuid and call_broadcast_uuid = :call_broadcast_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'call_broadcast_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Call broadcast not found.');
		}
		return $row;
	}

	/**
	 * A database row as it is returned: whole numbers as numbers and the
	 * phone numbers as a list, which is only given to users who may edit it.
	 */
	private function format(array $row): array {
		foreach (['broadcast_start_time', 'broadcast_timeout', 'broadcast_concurrent_limit'] as $name) {
			$row[$name] = is_numeric($row[$name]) ? (int)$row[$name] : null;
		}
		if ($row['broadcast_avmd'] !== null) {
			$row['broadcast_avmd'] = $row['broadcast_avmd'] === true || $row['broadcast_avmd'] === 'true';
		}

		//one entry for each line that is not empty; the edit page also accepts a literal \n between numbers
		$lines = preg_split('/\r\n|\r|\n/', str_replace('\n', "\n", (string)$row['broadcast_phone_numbers']));
		$lines = array_values(array_filter(array_map('trim', $lines), 'strlen'));
		unset($row['broadcast_phone_numbers']);
		$row['phone_number_count'] = count($lines);
		if (permission_exists('call_broadcast_phone_numbers')) {
			$row['phone_numbers'] = $lines;
		}
		return $row;
	}

	/**
	 * Validate the request body.
	 *
	 * @return array Fields to save
	 */
	private function input(): array {
		$body = $this->request->body;
		$numbers_body = $body['phone_numbers'] ?? null;
		$has_numbers = array_key_exists('phone_numbers', $body);
		unset($body['phone_numbers']);

		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);

		//whole numbers; null or "" clears them
		$ranges = ['broadcast_start_time' => [0, 2678400], 'broadcast_timeout' => [1, 86400], 'broadcast_concurrent_limit' => [1, 1000]];
		foreach ($ranges as $name => [$min, $max]) {
			if (isset($input[$name]) && $input[$name] !== '' && ((int)$input[$name] < $min || (int)$input[$name] > $max)) {
				$errors[$name] = "Must be between $min and $max.";
			}
		}

		//values that are put in the commands on start
		if (isset($input['broadcast_caller_id_name']) && $input['broadcast_caller_id_name'] !== '' && (strlen($input['broadcast_caller_id_name']) > 64 || !preg_match(self::caller_id_name_pattern, $input['broadcast_caller_id_name']))) {
			$errors['broadcast_caller_id_name'] = 'May only contain letters, digits, single spaces and . _ + * # -; 64 characters at most.';
		}
		if (isset($input['broadcast_caller_id_number']) && $input['broadcast_caller_id_number'] !== '' && !preg_match(self::caller_id_number_pattern, $input['broadcast_caller_id_number'])) {
			$errors['broadcast_caller_id_number'] = 'May only contain digits; 20 at most.';
		}
		if (isset($input['broadcast_accountcode']) && $input['broadcast_accountcode'] !== '' && !preg_match(self::accountcode_pattern, $input['broadcast_accountcode'])) {
			$errors['broadcast_accountcode'] = 'May only contain letters, digits and . _ @ -';
		}
		if (isset($input['broadcast_toll_allow']) && $input['broadcast_toll_allow'] !== '' && !preg_match('/^[A-Za-z0-9_,:\-]+$/D', $input['broadcast_toll_allow'])) {
			$errors['broadcast_toll_allow'] = 'May only contain letters, digits and _ , : -';
		}
		if (isset($input['broadcast_destination_data']) && $input['broadcast_destination_data'] !== '') {
			if (!preg_match(self::destination_pattern, $input['broadcast_destination_data'])) {
				$errors['broadcast_destination_data'] = 'May only contain digits, * and #; 32 characters at most.';
			}
			elseif (!$this->valid_destination($input['broadcast_destination_data'])) {
				$errors['broadcast_destination_data'] = 'Not an extension or another destination this user may route calls to in this domain.';
			}
		}

		//the phone numbers: "number" or "number|name", saved one on a line as the GUI saves them
		if ($has_numbers) {
			$this->require_permission('call_broadcast_phone_numbers');
			if (!is_array($numbers_body) || !array_is_list($numbers_body)) {
				$errors['phone_numbers'] = 'Must be a list of strings.';
			}
			elseif (count($numbers_body) > self::max_phone_numbers) {
				$errors['phone_numbers'] = 'At most ' . self::max_phone_numbers . ' phone numbers.';
			}
			else {
				$lines = [];
				$seen = [];
				foreach ($numbers_body as $i => $entry) {
					if (!is_string($entry)) {
						$errors["phone_numbers[$i]"] = 'Must be a string.';
						continue;
					}
					$parts = explode('|', trim($entry), 2);
					$number = trim($parts[0]);
					$label = isset($parts[1]) ? trim($parts[1]) : '';
					if (!preg_match(self::phone_number_pattern, $number)) {
						$errors["phone_numbers[$i]"] = "Must be a phone number of 2 to 20 digits, optionally followed by '|' and a name.";
						continue;
					}
					if ($label !== '' && !preg_match(self::label_pattern, $label)) {
						$errors["phone_numbers[$i]"] = "The name after '|' may only contain letters, digits, spaces and , . _ ' -; 64 characters at most.";
						continue;
					}
					if (isset($seen[$number])) {
						$errors["phone_numbers[$i]"] = 'This number is in the list more than once.';
						continue;
					}
					$seen[$number] = true;
					$lines[] = $label !== '' ? $number . '|' . $label : $number;
				}
				$input['broadcast_phone_numbers'] = implode("\n", $lines);
			}
		}

		$this->stop_on_errors($errors);
		return $input;
	}

}

?>
