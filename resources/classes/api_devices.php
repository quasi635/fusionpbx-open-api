<?php

/**
 * /v1/devices
 *
 * A device is a phone identified by its MAC address. Its "lines" connect it
 * to extensions; a line takes its SIP user and password from the extension.
 *
 *   POST /v1/devices
 *   {"device_address": "80:5E:C0:12:34:56", "device_template": "yealink/t27g",
 *    "lines": [{"line_number": 1, "extension": "101"}]}
 *
 * Follows app/devices/device_edit.php and the device part of
 * app/extensions/extension_edit.php. Device keys, settings and profiles are
 * not handled.
 */
class api_devices extends api_resource {

	const app_name = 'devices';
	const app_uuid = '4efa1a1a-32e7-bf83-534b-6c8299958a8e';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'device_address' => ['string', 'device_address'],
		'device_label' => ['string', 'device_label'],
		'device_vendor' => ['string', 'device_vendor'],
		'device_template' => ['string', 'device_template'],
		'device_model' => ['string', 'device_model'],
		'device_location' => ['string', 'device_location'],
		'device_enabled' => ['boolean', 'device_enable'],
		'device_description' => ['string', 'device_description'],
	];

	const read_only = [
		'device_uuid', 'domain_uuid',
		'device_provisioned_date', 'device_provisioned_method', 'device_provisioned_ip', 'device_provisioned_agent',
		'insert_date', 'update_date',
	];

	/**
	 * Writable line fields, in addition to "extension".
	 */
	const line_fields = [
		'line_number' => ['integer', null],
		'label' => ['string', 'device_line_label'],
		'display_name' => ['string', 'device_line_display_name'],
		'sip_port' => ['integer', 'device_line_port'],
		'sip_transport' => ['string', 'device_line_transport'],
		'register_expires' => ['integer', 'device_line_register_expires'],
		'enabled' => ['boolean', null],
	];

	const line_columns = 'device_line_uuid, line_number, server_address, label, display_name, user_id, auth_id, sip_port, sip_transport, register_expires, enabled';

	/**
	 * GET /v1/devices?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_access('device_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (device_address like :search or lower(device_label) like :search or lower(device_template) like :search or lower(device_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_devices " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_devices " . $where;
		$sql .= "order by device_label asc, device_address asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row['lines'] = $this->lines($row['device_uuid']);
		}

		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/devices/<uuid>
	 */
	public function show(string $id): void {
		$this->require_access('device_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/devices
	 */
	public function create(): void {
		$this->require_access('device_add');
		[$input, $lines] = $this->input();

		if (empty($input['device_address'])) {
			throw new api_exception(422, 'validation_failed', "The 'device_address' field is required.");
		}

		//enforce the domain's device limit
		$limit = $this->settings->get('limit', 'devices', null);
		if ($limit !== null && $limit !== '') {
			$sql = "select count(*) from v_devices where domain_uuid = :domain_uuid ";
			if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid], 'column') >= (int)$limit) {
				throw new api_exception(409, 'limit_reached', 'The domain has reached its limit of ' . (int)$limit . ' devices.');
			}
		}
		$this->check_unique($input['device_address'], null);

		//build the record
		$device_uuid = uuid();
		$record = $input + ['device_enabled' => 'true'];
		$record['device_uuid'] = $device_uuid;
		$record['domain_uuid'] = $this->domain_uuid;
		if (empty($record['device_vendor'])) {
			$record['device_vendor'] = $this->vendor($record);
		}
		if (empty($record['device_label']) && !empty($lines)) {
			$record['device_label'] = $lines[0]['user_id'];
		}
		if (!empty($lines)) {
			$this->require_permission('device_line_add');
			$record['device_lines'] = $this->line_records($device_uuid, $lines);
		}

		$this->save(['devices' => [$record]], self::app_name, self::app_uuid);
		$this->write_provision([$device_uuid]);
		api_response::data($this->find($device_uuid), 201);
	}

	/**
	 * PUT or PATCH /v1/devices/<uuid>
	 * Only the fields that are sent are changed. If "lines" is sent it
	 * replaces all of the device's lines.
	 */
	public function update(string $id): void {
		$this->require_access('device_edit');
		$before = $this->find($id);
		[$input, $lines] = $this->input();
		if (empty($input) && $lines === null) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}
		if (array_key_exists('device_address', $input)) {
			if ($input['device_address'] === '') {
				throw new api_exception(422, 'validation_failed', "The 'device_address' field cannot be empty.");
			}
			$this->check_unique($input['device_address'], $id);
		}

		$record = $input;
		$record['device_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;
		if (isset($input['device_template']) && !isset($input['device_vendor']) && empty($before['device_vendor'])) {
			$record['device_vendor'] = $this->vendor($record);
		}

		//replace the lines
		if ($lines !== null) {
			$this->require_permission('device_line_add');
			$this->require_permission('device_line_delete');
			$this->delete_rows(['device_lines' => [['device_uuid' => $id, 'domain_uuid' => $this->domain_uuid]]], [], self::app_name, self::app_uuid);
			if (!empty($lines)) {
				$record['device_lines'] = $this->line_records($id, $lines);
			}
		}

		$this->save(['devices' => [$record]], self::app_name, self::app_uuid);
		$this->write_provision([$id]);
		api_response::data($this->find($id));
	}

	/**
	 * DELETE /v1/devices/<uuid>
	 * Removes the device with its lines, keys and settings.
	 */
	public function delete(string $id): void {
		$this->require_access('device_delete');
		$this->find($id);

		//stop other devices in the domain from using this one as their alternate
		$sql = "update v_devices set device_uuid_alternate = null ";
		$sql .= "where domain_uuid = :domain_uuid and device_uuid_alternate = :device_uuid ";
		$this->database->execute($sql, ['domain_uuid' => $this->domain_uuid, 'device_uuid' => $id]);

		$array = [];
		foreach (['devices', 'device_settings', 'device_lines', 'device_keys'] as $table) {
			$array[$table][0]['device_uuid'] = $id;
			$array[$table][0]['domain_uuid'] = $this->domain_uuid;
		}
		$this->delete_rows($array, ['device_setting_delete', 'device_line_delete', 'device_key_delete'], self::app_name, self::app_uuid);

		$sql = "select count(*) from v_devices where device_uuid = :device_uuid ";
		if ((int)$this->database->select($sql, ['device_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The device could not be deleted.');
		}
		api_response::send(204);
	}

	/**
	 * The API works on every device in the domain, so it needs a domain-wide
	 * device permission as well as the action's own permission.
	 */
	private function require_access(string $permission): void {
		$this->require_permission($permission);
		if (!permission_exists('device_domain_all') && !permission_exists('device_all')) {
			throw new api_exception(403, 'forbidden', "This user does not have the 'device_domain_all' permission.");
		}
	}

	private function columns(): string {
		return implode(', ', array_merge(self::read_only, array_keys(self::fields)));
	}

	private function find(string $id): array {
		$sql = "select " . $this->columns() . " from v_devices ";
		$sql .= "where domain_uuid = :domain_uuid and device_uuid = :device_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'device_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Device not found.');
		}
		$row['lines'] = $this->lines($id);
		return $row;
	}

	/**
	 * The device's lines, without their SIP passwords.
	 */
	private function lines(string $device_uuid): array {
		$sql = "select " . self::line_columns . " from v_device_lines ";
		$sql .= "where domain_uuid = :domain_uuid and device_uuid = :device_uuid ";
		$sql .= "order by cast(line_number as numeric) asc ";
		$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'device_uuid' => $device_uuid], 'all');
		return is_array($rows) ? $rows : [];
	}

	/**
	 * The vendor is the first part of the template, for example "yealink/t27g".
	 */
	private function vendor(array $record): string {
		if (!empty($record['device_template'])) {
			return explode('/', $record['device_template'])[0];
		}
		return (string)device::get_vendor($record['device_address'] ?? '');
	}

	/**
	 * A MAC address may only be used once across all domains.
	 */
	private function check_unique(string $device_address, ?string $exclude_uuid): void {
		if ($device_address === '000000000000') {
			return;
		}
		$sql = "select count(*) from v_devices where device_address = :device_address ";
		$parameters = ['device_address' => $device_address];
		if ($exclude_uuid !== null) {
			$sql .= "and device_uuid <> :device_uuid ";
			$parameters['device_uuid'] = $exclude_uuid;
		}
		if ((int)$this->database->select($sql, $parameters, 'column') !== 0) {
			throw new api_exception(409, 'conflict', "The device address '$device_address' is already in use.");
		}
	}

	/**
	 * Validate the request body.
	 *
	 * @return array [device fields to save, validated lines or null when "lines" was not sent]
	 */
	private function input(): array {
		$body = $this->request->body;
		$lines_body = $body['lines'] ?? null;
		$has_lines = array_key_exists('lines', $body);
		unset($body['lines']);

		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);

		//store the MAC address as 12 lower case hex digits
		if (isset($input['device_address']) && $input['device_address'] !== '') {
			$address = strtolower(preg_replace('/[:.\- ]/', '', $input['device_address']));
			if (!preg_match('/^[0-9a-f]{12}$/', $address)) {
				$errors['device_address'] = 'Must be a MAC address of 12 hex digits.';
			}
			$input['device_address'] = $address;
		}

		//the template must exist
		if (isset($input['device_template']) && $input['device_template'] !== '') {
			$template_dir = (new device(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]))->get_template_dir();
			if (!preg_match('#^[a-z0-9_-]+/[A-Za-z0-9_.-]+$#', $input['device_template']) || !is_dir($template_dir . '/' . $input['device_template'])) {
				$errors['device_template'] = "Unknown template. Use '<vendor>/<model>', for example 'yealink/t27g'.";
			}
		}

		//lines
		$lines = null;
		if ($has_lines) {
			if (!is_array($lines_body) || !array_is_list($lines_body)) {
				$errors['lines'] = 'Must be a list.';
			}
			else {
				$lines = [];
				$numbers = [];
				foreach ($lines_body as $i => $line_body) {
					$line = $this->line_input($line_body, $i, $errors);
					if ($line !== null) {
						if (in_array($line['line_number'], $numbers, true)) {
							$errors["lines[$i].line_number"] = 'Line numbers must be different.';
						}
						$numbers[] = $line['line_number'];
						$lines[] = $line;
					}
				}
			}
		}

		$this->stop_on_errors($errors);
		return [$input, $lines];
	}

	/**
	 * Validate one line and fill in what comes from its extension.
	 */
	private function line_input($body, int $i, array &$errors): ?array {
		if (!is_array($body) || array_is_list($body)) {
			$errors["lines[$i]"] = 'Must be an object.';
			return null;
		}
		$number = $body['extension'] ?? null;
		unset($body['extension']);
		$line_errors = [];
		$line = $this->convert($body, self::line_fields, ['device_line_uuid', 'server_address', 'user_id', 'auth_id'], $line_errors);
		foreach ($line_errors as $name => $message) {
			$errors["lines[$i].$name"] = $message;
		}
		if (isset($line['sip_transport']) && !in_array($line['sip_transport'], ['udp', 'tcp', 'tls', 'dns srv'], true)) {
			$errors["lines[$i].sip_transport"] = "Must be 'udp', 'tcp', 'tls' or 'dns srv'.";
		}

		//find the extension
		if (!is_string($number) && !is_int($number)) {
			$errors["lines[$i].extension"] = 'The extension number is required.';
			return null;
		}
		$sql = "select extension, password, effective_caller_id_name from v_extensions ";
		$sql .= "where domain_uuid = :domain_uuid and extension = :extension ";
		$extension = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'extension' => (string)$number], 'row');
		if (empty($extension) || !is_array($extension)) {
			$errors["lines[$i].extension"] = "Extension '$number' does not exist in this domain.";
			return null;
		}

		//defaults, as set by the GUI when a line is added from the extension page
		$line += [
			'line_number' => (string)($i + 1),
			'label' => $extension['extension'],
			'display_name' => !empty($extension['effective_caller_id_name']) ? $extension['effective_caller_id_name'] : $extension['extension'],
			'sip_port' => (string)$this->settings->get('provision', 'line_sip_port', '5060'),
			'sip_transport' => (string)$this->settings->get('provision', 'line_sip_transport', 'tcp'),
			'register_expires' => (string)$this->settings->get('provision', 'line_register_expires', '120'),
			'enabled' => 'true',
		];
		$line['user_id'] = $extension['extension'];
		$line['auth_id'] = $extension['extension'];
		$line['password'] = $extension['password'];
		return $line;
	}

	/**
	 * Build the device_lines records for database::save().
	 */
	private function line_records(string $device_uuid, array $lines): array {
		$records = [];
		foreach ($lines as $line) {
			$record = $line;
			$record['device_line_uuid'] = uuid();
			$record['device_uuid'] = $device_uuid;
			$record['domain_uuid'] = $this->domain_uuid;
			$record['server_address'] = $this->domain_name;
			foreach (['outbound_proxy_primary', 'outbound_proxy_secondary', 'server_address_primary', 'server_address_secondary'] as $name) {
				//the setting can hold a list; the GUI uses the first entry
				$value = $this->settings->get('provision', $name, null);
				$value = is_array($value) ? ($value[0] ?? null) : $value;
				if (!empty($value)) {
					$record[$name] = $value;
				}
			}
			$records[] = $record;
		}
		return $records;
	}

}

?>
