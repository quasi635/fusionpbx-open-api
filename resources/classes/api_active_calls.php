<?php

/**
 * /v1/active_calls
 *
 * The live channels of the current domain, and hanging one up.
 *
 *   GET    /v1/active_calls
 *   DELETE /v1/active_calls/<channel uuid>
 *
 * Follows app/calls_active (calls_active_inc.php and calls_exec.php): the
 * channels come from "show channels as json" over the event socket and are
 * matched to the domain by their context, or by their presence id while they
 * are in the public context. Each leg of a call is a channel of its own.
 *
 * Unlike the GUI, a channel is only hung up after it is found among the
 * current domain's live channels, and the result of uuid_kill is waited for.
 *
 * Left out: the channels of all domains (call_active_all), eavesdrop,
 * transfer, park and record.
 */
class api_active_calls extends api_resource {

	const uuid_pattern = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

	/**
	 * Returned fields: name => [key in "show channels", permission needed to
	 * see it (null = none)]. The permissions are the ones the GUI uses to show
	 * each column.
	 */
	const fields = [
		'uuid' => ['uuid', null],
		'call_uuid' => ['call_uuid', null],
		'direction' => ['direction', null],
		'created' => ['created', null],
		'created_epoch' => ['created_epoch', null],
		'state' => ['state', null],
		'call_state' => ['callstate', null],
		'caller_id_name' => ['cid_name', null],
		'caller_id_number' => ['cid_num', null],
		'destination' => ['dest', null],
		'callee_name' => ['callee_name', null],
		'callee_number' => ['callee_num', null],
		'presence_id' => ['presence_id', null],
		'context' => ['context', null],
		'name' => ['name', 'call_active_profile'],
		'application' => ['application', 'call_active_application'],
		'application_data' => ['application_data', 'call_active_application'],
		'read_codec' => ['read_codec', 'call_active_codec'],
		'read_rate' => ['read_rate', 'call_active_codec'],
		'write_codec' => ['write_codec', 'call_active_codec'],
		'write_rate' => ['write_rate', 'call_active_codec'],
		'secure' => ['secure', 'call_active_secure'],
	];

	/**
	 * GET /v1/active_calls?limit=50&offset=0
	 */
	public function index(): void {
		$this->require_permission('call_active_view');
		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$rows = array_map([$this, 'output'], $this->channels());
		api_response::collection(array_slice($rows, $offset, $limit), count($rows), $limit, $offset);
	}

	/**
	 * GET /v1/active_calls/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('call_active_view');
		api_response::data($this->output($this->find($id)));
	}

	/**
	 * DELETE /v1/active_calls/<uuid>
	 * Hang up the channel. The other leg of the call ends with it unless the
	 * dialplan says otherwise.
	 */
	public function delete(string $id): void {
		$this->require_permission('call_active_view');
		$this->require_permission('call_active_hangup');

		//only a live channel of this domain; this also checks the uuid's format
		$channel = $this->find($id);
		$uuid = strtolower($channel['uuid']);
		if (!preg_match(self::uuid_pattern, $uuid)) {
			throw new api_exception(404, 'not_found', 'Active call not found.');
		}

		$result = event_socket::api('uuid_kill ' . $uuid);
		if ($result === false) {
			throw new api_exception(503, 'switch_unavailable', 'The switch did not answer on the event socket.');
		}
		if (strpos(trim((string)$result), '+OK') !== 0) {
			//the call ended in the meantime
			throw new api_exception(404, 'not_found', 'Active call not found.');
		}
		api_response::send(204);
	}

	/**
	 * Find one live channel of the current domain.
	 */
	private function find(string $id): array {
		//nothing but a uuid may get near an event socket command
		if (!preg_match(self::uuid_pattern, $id)) {
			throw new api_exception(404, 'not_found', 'Active call not found.');
		}
		foreach ($this->channels() as $row) {
			if (isset($row['uuid']) && is_string($row['uuid']) && strcasecmp($row['uuid'], $id) === 0) {
				return $row;
			}
		}
		throw new api_exception(404, 'not_found', 'Active call not found.');
	}

	/**
	 * The live channels of the current domain, as "show channels" gives them.
	 */
	private function channels(): array {
		$event_socket = event_socket::create();
		if (!$event_socket->is_connected()) {
			throw new api_exception(503, 'switch_unavailable', 'The event socket is not connected.');
		}
		$json = event_socket::api('show channels as json');
		$results = is_string($json) ? json_decode(trim($json), true) : null;
		if (!is_array($results)) {
			throw new api_exception(503, 'switch_unavailable', 'The switch did not return the list of channels.');
		}

		$rows = [];
		foreach ($results['rows'] ?? [] as $row) {
			if (is_array($row) && $this->channel_domain($row) === $this->domain_name) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/**
	 * The domain a channel belongs to, as calls_active_inc.php works it out.
	 */
	private function channel_domain(array $row): ?string {
		$context = (string)($row['context'] ?? '');
		$presence_id = (string)($row['presence_id'] ?? '');
		if ($context !== '' && $context !== 'public' && $context !== 'default') {
			return strpos($context, '@') !== false ? explode('@', $context)[1] : $context;
		}
		if (strpos($presence_id, '@') !== false) {
			return explode('@', $presence_id)[1];
		}
		return null;
	}

	/**
	 * The fields of a channel the user may see.
	 */
	private function output(array $row): array {
		$output = [];
		foreach (self::fields as $name => [$key, $permission]) {
			if ($permission === null || permission_exists($permission)) {
				$value = $row[$key] ?? null;
				$output[$name] = ($value === '' || !is_scalar($value)) ? null : (string)$value;
			}
		}
		return $output;
	}

}

?>
