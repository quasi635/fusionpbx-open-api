<?php

/**
 * /v1/calls
 *
 * Click to call: ring an extension and, when it answers, send it to a number
 * through the domain's dialplan, as if the extension had dialed it.
 *
 *   POST /v1/calls
 *   {"source": "101", "destination": "+15105550100"}
 *
 * Follows app/click_to_call/click_to_call.php for a local extension as the
 * source: the same originate string and channel variables, plus
 * origination_uuid (so the call's uuid can be returned) and
 * originate_timeout.
 *
 * Differences from the GUI:
 * - The source must be an enabled extension of the current domain. The GUI
 *   also takes an outside number as the source.
 * - The dialplan context is the extension's user_context.
 * - The command is sent with bgapi, so the request does not wait until the
 *   extension answers. Follow the call with /v1/active_calls/<uuid>.
 * - Both click_to_call_view and click_to_call_call are needed; the GUI asks
 *   for click_to_call_call only when the destination is not an extension.
 *
 * Left out: recording (rec), SIP URI destinations and listing or changing
 * calls (see /v1/active_calls and /v1/call_records).
 */
class api_calls extends api_resource {

	/**
	 * Accepted fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'source' => ['string', null],
		'destination' => ['string', null],
		'auto_answer' => ['boolean', null],
		'caller_id_name' => ['string', null],
		'caller_id_number' => ['string', null],
		'timeout' => ['integer', null],
		'ringback' => ['string', null],
	];

	/**
	 * Every value that is put in the originate command must match one of
	 * these. None of them allows a space, comma, quote, brace, bracket, pipe,
	 * backslash, dollar sign or control character, so a value cannot add a
	 * channel variable, another dial string or another command.
	 */
	const uuid_pattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
	const extension_pattern = '/^[A-Za-z0-9._\-]{1,32}$/D';
	const number_pattern = '/^\+?[0-9*#]{1,32}$/D';
	const name_pattern = '/^[A-Za-z0-9+*#._\-]{1,32}$/D';
	const domain_pattern = '/^[A-Za-z0-9._\-]{1,128}$/D';

	/**
	 * Ringback tones, as click_to_call.php defines them.
	 */
	const ringbacks = [
		'us-ring' => "\\'%(2000,4000,440.0,480.0)\\'",
		'uk-ring' => "\\'%(400,200,400,450);%(400,2200,400,450)\\'",
		'fr-ring' => "\\'%(1500,3500,440.0,0.0)\\'",
		'pt-ring' => "\\'%(1000,5000,400.0,0.0)\\'",
		'rs-ring' => "\\'%(1000,4000,425.0,0.0)\\'",
		'it-ring' => "\\'%(1000,4000,425.0,0.0)\\'",
		'de-ring' => "\\'%(1000,4000,425.0,0.0)\\'",
		'music' => "\\'local_stream://moh\\'",
	];

	/**
	 * POST /v1/calls
	 */
	public function create(): void {
		$this->require_permission('click_to_call_view');
		$this->require_permission('click_to_call_call');

		//validate the request
		$errors = [];
		$input = $this->convert($this->request->body, self::fields, [], $errors);
		$source = $input['source'] ?? '';
		$destination = $input['destination'] ?? '';
		$auto_answer = ($input['auto_answer'] ?? 'false') === 'true';
		$timeout = ($input['timeout'] ?? '') === '' ? 60 : (int)$input['timeout'];
		$ringback = ($input['ringback'] ?? '') === '' ? 'us-ring' : $input['ringback'];

		if (!isset($errors['source']) && !preg_match(self::extension_pattern, $source)) {
			$errors['source'] = 'Required. An extension number of this domain.';
		}
		if (!isset($errors['destination']) && !preg_match(self::number_pattern, $destination)) {
			$errors['destination'] = 'Required. May only contain digits, * and #, with an optional leading +; 32 characters at most.';
		}
		//what the source phone shows while it rings; the number being called unless set
		$caller_id_name = ($input['caller_id_name'] ?? '') === '' ? $destination : $input['caller_id_name'];
		$caller_id_number = ($input['caller_id_number'] ?? '') === '' ? $destination : $input['caller_id_number'];
		if (!isset($errors['caller_id_name']) && !isset($errors['destination']) && !preg_match(self::name_pattern, $caller_id_name)) {
			$errors['caller_id_name'] = 'May only contain letters, digits and + * # . _ - (no spaces); 32 characters at most.';
		}
		if (!isset($errors['caller_id_number']) && !isset($errors['destination']) && !preg_match(self::number_pattern, $caller_id_number)) {
			$errors['caller_id_number'] = 'May only contain digits, * and #, with an optional leading +; 32 characters at most.';
		}
		if (!isset($errors['timeout']) && ($timeout < 5 || $timeout > 120)) {
			$errors['timeout'] = 'Must be between 5 and 120 seconds.';
		}
		if (!isset($errors['ringback']) && !isset(self::ringbacks[$ringback])) {
			$errors['ringback'] = 'Must be one of: ' . implode(', ', array_keys(self::ringbacks)) . '.';
		}
		$this->stop_on_errors($errors);

		//the source must be an enabled extension of this domain
		$sql = "select extension, number_alias, user_context, cast(enabled as text) as enabled from v_extensions ";
		$sql .= "where domain_uuid = :domain_uuid and (extension = :source or number_alias = :source) ";
		$sql .= "order by extension asc limit 1 ";
		$extension = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'source' => $source], 'row');
		if (empty($extension) || !is_array($extension)) {
			$this->stop_on_errors(['source' => 'Not an extension in this domain.']);
		}
		if ($extension['enabled'] !== 'true') {
			$this->stop_on_errors(['source' => 'The extension is disabled.']);
		}

		//values taken from the database go in the command too, so check them the same way
		$user = (string)$extension['extension'];
		$context = (string)$extension['user_context'];
		$domain_name = (string)$this->domain_name;
		$domain_uuid = strtolower((string)$this->domain_uuid);
		if (!preg_match(self::extension_pattern, $user) || !preg_match(self::domain_pattern, $context)
			|| !preg_match(self::domain_pattern, $domain_name) || !preg_match(self::uuid_pattern, $domain_uuid)) {
			throw new api_exception(409, 'unsupported', "The extension's number, its context or the domain name has characters that cannot be used to place a call.");
		}

		//the call is local when the destination is an extension, as the GUI decides it
		$sql = "select count(*) from v_extensions ";
		$sql .= "where domain_uuid = :domain_uuid and (extension = :destination or number_alias = :destination) and enabled = 'true' ";
		$local = (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'destination' => $destination], 'column') !== 0;
		$direction = $local ? 'local' : 'outbound';

		//set the call uuid here so it can be returned
		$origination_uuid = strtolower((string)uuid());
		if (!preg_match(self::uuid_pattern, $origination_uuid)) {
			throw new api_exception(500, 'internal_error', 'An internal error occurred.');
		}

		//connect before building anything else, so nothing is half done
		$event_socket = event_socket::create();
		if (!$event_socket->is_connected()) {
			throw new api_exception(503, 'switch_unavailable', 'The event socket is not connected.');
		}

		$command = $this->originate_command($origination_uuid, $user, $domain_name, $domain_uuid, $context, $destination, $direction, $caller_id_name, $caller_id_number, $ringback, $auto_answer, $timeout);

		//send it in the background; the reply is the job, not the call's outcome
		$result = event_socket::async($command);
		if (is_array($result)) {
			$status = (string)($result['Reply-Text'] ?? '');
			$job_uuid = isset($result['Job-UUID']) ? (string)$result['Job-UUID'] : null;
		}
		else {
			$status = is_string($result) ? trim($result) : '';
			$job_uuid = preg_match('/Job-UUID: ([0-9a-f\-]{36})/i', $status, $matches) ? $matches[1] : null;
		}
		if ($result === false || $status === '') {
			throw new api_exception(503, 'switch_unavailable', 'The switch did not answer on the event socket.');
		}
		if (strpos($status, '+OK') !== 0) {
			error_log('api: originate refused: ' . preg_replace('/[\r\n]+/', ' ', $status));
			throw new api_exception(502, 'switch_error', 'The switch refused the call: ' . substr(preg_replace('/[\r\n]+/', ' ', $status), 0, 200));
		}

		api_response::data([
			'uuid' => $origination_uuid,
			'source' => $user,
			'destination' => $destination,
			'direction' => $direction,
			'context' => $context,
			'auto_answer' => $auto_answer,
			'caller_id_name' => $caller_id_name,
			'caller_id_number' => $caller_id_number,
			'timeout' => $timeout,
			'ringback' => $ringback,
			'status' => $status,
			'job_uuid' => $job_uuid,
		], 201);
	}

	/**
	 * Build the originate command. Every argument must already be validated
	 * against the patterns above.
	 */
	private function originate_command(string $origination_uuid, string $user, string $domain_name, string $domain_uuid, string $context, string $destination, string $direction, string $caller_id_name, string $caller_id_number, string $ringback, bool $auto_answer, int $timeout): string {
		//a leg: ring the extension, showing it the caller id
		$command = "originate {";
		$command .= "origination_uuid=" . $origination_uuid;
		$command .= ",click_to_call=true";
		$command .= ",origination_caller_id_name='" . $caller_id_name . "'";
		$command .= ",origination_caller_id_number=" . $caller_id_number;
		$command .= ",instant_ringback=true";
		$command .= ",ringback=" . self::ringbacks[$ringback];
		$command .= ",presence_id=" . $user . "@" . $domain_name;
		$command .= ",call_direction=" . $direction;
		if ($auto_answer) {
			$command .= ",sip_auto_answer=true";
		}
		$command .= ",originate_timeout=" . $timeout;
		$command .= ",domain_uuid=" . $domain_uuid;
		$command .= ",domain_name=" . $domain_name;
		$command .= "}user/" . $user . "@" . $domain_name;

		//b leg: when answered, dial the destination through the dialplan
		$command .= " &transfer('" . $destination . " XML " . $context . "')";

		//the last line of defence: one line, and only the characters the parts above can produce
		if (!preg_match('/^[A-Za-z0-9+*#._\-@=,\/:;%&(){}\'\\\\ ]+$/D', $command)
			|| substr_count($command, '{') !== 1 || substr_count($command, '}') !== 1 || substr_count($command, ' ') !== 4) {
			throw new api_exception(500, 'internal_error', 'An internal error occurred.');
		}
		return $command;
	}

}

?>
