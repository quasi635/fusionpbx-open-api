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
 * Its "keys" are the programmable keys (line, BLF, speed dial...) and its
 * "settings" override provisioning settings for this one phone. Both are
 * nested lists that are replaced as a whole when sent, the same as "lines".
 *
 *   PATCH /v1/devices/<uuid>
 *   {"keys": [{"device_key_category": "memory", "device_key_type": "16",
 *              "device_key_value": "102", "device_key_label": "Workshop"}],
 *    "settings": [{"device_setting_subcategory": "yealink_time_zone", "device_setting_value": "-5"}]}
 *
 * Follows app/devices/device_edit.php and the device part of
 * app/extensions/extension_edit.php. Not handled: device_username and
 * device_password, device_serial_number, device_firmware_version, the
 * alternate device, device_key_protected, device_setting_category and
 * device_setting_name (the edit page does not set those three either).
 * Device profiles themselves are in api_device_profiles.
 *
 *   POST /v1/devices/<uuid>/notify   {"action": "check_sync"}
 *
 * tells the phone to fetch its configuration again; "reboot" restarts it.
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
		'device_profile_uuid' => ['string', 'device_profile_view'],
		'device_user_uuid' => ['string', 'device_user'],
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
	 * Writable key fields.
	 */
	const key_fields = [
		'device_key_category' => ['string', null],
		'device_key_vendor' => ['string', null],
		'device_key_id' => ['integer', 'device_key_id'],
		'device_key_type' => ['string', null],
		'device_key_subtype' => ['string', null],
		'device_key_line' => ['integer', 'device_key_line'],
		'device_key_value' => ['string', null],
		'device_key_extension' => ['string', 'device_key_extension'],
		'device_key_label' => ['string', null],
		'device_key_icon' => ['string', 'device_key_icon'],
	];

	/**
	 * Writable setting fields. The edit page uses the subcategory as the
	 * setting's name, and so does provisioning.
	 */
	const setting_fields = [
		'device_setting_subcategory' => ['string', null],
		'device_setting_value' => ['string', null],
		'device_setting_enabled' => ['boolean', null],
		'device_setting_description' => ['string', null],
	];

	/**
	 * The key categories of the edit page. Polycom has no memory or expansion keys.
	 */
	const key_categories = ['line', 'memory', 'programmable', 'expansion', 'expansion-1', 'expansion-2', 'expansion-3', 'expansion-4', 'expansion-5', 'expansion-6'];
	const key_categories_polycom = ['line', 'programmable'];

	/**
	 * The actions of POST /v1/devices/<uuid>/notify, the vendors that
	 * app/switch/resources/scripts/app/event_notify has an event for, and
	 * the seconds between two reboots of one device.
	 */
	const notify_actions = ['check_sync', 'reboot'];
	const notify_vendors = ['aastra', 'algo', 'cisco', 'cisco-spa', 'digium', 'fanvil', 'grandstream', 'htek', 'sangoma', 'linksys', 'panasonic', 'polycom', 'poly', 'snom', 'yealink', 'avaya', 'bittel'];
	const reboot_interval = 60;

	private $key_vendors = null;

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
			$row = $this->with_children($row);
		}
		unset($row);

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
		[$input, $lines, $keys, $settings] = $this->input(null);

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
		if (!empty($keys)) {
			$this->require_permission('device_key_edit');
			$this->require_permission('device_key_add');
			$record['device_keys'] = $this->child_records($device_uuid, $keys, 'device_key_uuid');
		}
		if (!empty($settings)) {
			$this->require_permission('device_setting_edit');
			$this->require_permission('device_setting_add');
			$record['device_settings'] = $this->child_records($device_uuid, $settings, 'device_setting_uuid');
		}

		$this->save(['devices' => [$record]], self::app_name, self::app_uuid);
		$this->write_provision([$device_uuid]);
		api_response::data($this->find($device_uuid), 201);
	}

	/**
	 * PUT or PATCH /v1/devices/<uuid>
	 * Only the fields that are sent are changed. If "lines", "keys" or
	 * "settings" is sent it replaces all of the device's lines, keys or settings.
	 */
	public function update(string $id): void {
		$this->require_access('device_edit');
		$before = $this->find($id);
		[$input, $lines, $keys, $settings] = $this->input($before);
		if (empty($input) && $lines === null && $keys === null && $settings === null) {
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

		//check the permissions for every list before any of them is changed
		if ($lines !== null) {
			$this->require_permission('device_line_add');
			$this->require_permission('device_line_delete');
		}
		if ($keys !== null) {
			$this->require_permission('device_key_edit');
			$this->require_permission('device_key_add');
			$this->require_permission('device_key_delete');
		}
		if ($settings !== null) {
			$this->require_permission('device_setting_edit');
			$this->require_permission('device_setting_add');
			$this->require_permission('device_setting_delete');
		}

		//replace the lines
		if ($lines !== null) {
			$this->delete_rows(['device_lines' => [['device_uuid' => $id, 'domain_uuid' => $this->domain_uuid]]], [], self::app_name, self::app_uuid);
			if (!empty($lines)) {
				$record['device_lines'] = $this->line_records($id, $lines);
			}
		}

		//replace the keys
		if ($keys !== null) {
			$this->delete_rows(['device_keys' => [['device_uuid' => $id, 'domain_uuid' => $this->domain_uuid]]], [], self::app_name, self::app_uuid);
			if (!empty($keys)) {
				$record['device_keys'] = $this->child_records($id, $keys, 'device_key_uuid');
			}
		}

		//replace the settings
		if ($settings !== null) {
			$this->delete_rows(['device_settings' => [['device_uuid' => $id, 'domain_uuid' => $this->domain_uuid]]], [], self::app_name, self::app_uuid);
			if (!empty($settings)) {
				$record['device_settings'] = $this->child_records($id, $settings, 'device_setting_uuid');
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
	 * POST /v1/devices/<uuid>/notify   {"action": "check_sync"} or {"action": "reboot"}
	 *
	 * Tell the phone to fetch its configuration again, or to restart. Does for
	 * one device what the Provision and Reboot buttons of the Registrations
	 * page do: a SIP NOTIFY to each registration of the device's lines.
	 * Nothing is saved; device_provisioned_date changes when the phone has
	 * fetched its configuration.
	 */
	public function member_post(string $id, string $name): void {
		if ($name !== 'notify') {
			parent::member_post($id, $name);
		}
		$this->require_access('device_edit');
		$device = $this->find($id);

		//the action
		$errors = [];
		$action = $this->request->body['action'] ?? null;
		if (!in_array($action, self::notify_actions, true)) {
			$errors['action'] = "Must be one of: " . implode(', ', self::notify_actions) . '.';
		}
		foreach (array_keys($this->request->body) as $field) {
			if ($field !== 'action') {
				$errors[$field] = 'Unknown field.';
			}
		}
		$this->stop_on_errors($errors);

		//the SIP user of each enabled line
		$lines = [];
		foreach ($device['lines'] as $line) {
			if ($line['enabled'] === false || $line['enabled'] === 'false') {
				continue;
			}
			$user = strtolower((string)$line['user_id']);
			$host = strtolower((string)($line['server_address'] ?: $this->domain_name));
			$lines[] = ['line_number' => (int)$line['line_number'], 'user' => $user, 'host' => $host];
		}
		if (empty($lines)) {
			throw new api_exception(409, 'no_lines', 'The device has no enabled line.');
		}

		//a reboot may be sent once a minute; the lock is held until the reboot is sent
		$limit = $action === 'reboot' ? $this->reboot_limit($id) : null;

		//find the registrations of each line
		$event_socket = event_socket::create();
		if (!$event_socket->is_connected()) {
			throw new api_exception(502, 'switch_unavailable', 'The event socket is not connected.');
		}
		$registrations = $this->registrations();
		$address = (string)$device['device_address'];
		$notified = [];
		$not_registered = [];
		$targets = [];
		foreach ($lines as $line) {
			$found = [];
			foreach ($registrations as $registration) {
				if ($registration['user'] === $line['user'] && in_array($registration['host'], [$line['host'], strtolower($this->domain_name)], true)) {
					$found[] = $registration;
				}
			}

			//when other phones share the extension, keep the registrations that name this phone's MAC address
			$own = array_filter($found, function ($registration) use ($address) {
				return strlen($address) === 12 && strpos(strtolower(preg_replace('/[^0-9A-Fa-f]/', '', $registration['contact'] . ' ' . $registration['agent'])), $address) !== false;
			});
			if (!empty($own)) {
				$found = $own;
			}

			if (empty($found)) {
				$not_registered[] = $line['line_number'];
				continue;
			}
			foreach ($found as $registration) {
				$sip_user = $registration['user'] . '@' . $registration['host'];
				$notified[] = [
					'line_number' => $line['line_number'],
					'user' => $sip_user,
					'profile' => $registration['profile'],
					'user_agent' => $registration['agent'],
					'contact_ip' => $registration['network_ip'],
				];
				//each registered user is sent once
				$targets[$registration['profile'] . ' ' . $sip_user] = $registration;
			}
		}
		if (empty($targets)) {
			throw new api_exception(409, 'not_registered', "The phone isn't registered to the PBX. Check that it is plugged in and online.");
		}

		//send the NOTIFY with the event of the phone's vendor
		foreach ($targets as $target => $registration) {
			$vendor = strtolower((string)$device['device_vendor']);
			if (!in_array($vendor, self::notify_vendors, true)) {
				$vendor = (string)device::get_vendor_by_agent($registration['agent']);
			}
			if (!in_array($vendor, self::notify_vendors, true)) {
				throw new api_exception(409, 'unsupported', "The PBX has no '$action' event for this device's vendor.");
			}
			[$profile, $sip_user] = explode(' ', $target);
			$command = 'luarun app.lua event_notify ' . $profile . ' ' . $action . ' ' . $sip_user . ' ' . $vendor;
			$reply = event_socket::api($command);
			$reply = is_string($reply) ? trim($reply) : '';
			if (strpos($reply, '+OK') !== 0) {
				error_log('api: device ' . $id . ' ' . $action . ' failed: ' . $command . ': ' . $reply);
				throw new api_exception(502, 'switch_unavailable', 'The switch did not send the event' . ($reply === '' ? '.' : ': ' . substr($reply, 0, 200)));
			}
			event_socket::api('log notice [api] ' . $command);
			if ($limit !== null) {
				ftruncate($limit, 0);
				rewind($limit);
				fwrite($limit, (string)time());
				fflush($limit);
			}
		}

		api_response::data([
			'device_uuid' => $id,
			'action' => $action,
			'notified' => $notified,
			'not_registered' => $not_registered,
		], 202);
	}

	/**
	 * Stop with 429 when the device was sent a reboot less than a minute ago,
	 * so a double click does not restart a phone twice. The time of the last
	 * reboot is kept in a file because nothing about a notify is saved in the
	 * database.
	 *
	 * @return resource The locked file; member_post() writes the time to it when the reboot is sent
	 */
	private function reboot_limit(string $device_uuid) {
		$file = fopen(sys_get_temp_dir() . '/fusionpbx_api_reboot_' . $device_uuid, 'c+');
		if ($file === false || !flock($file, LOCK_EX)) {
			throw new api_exception(500, 'internal_error', 'The reboot limit could not be checked.');
		}
		$wait = self::reboot_interval - (time() - (int)stream_get_contents($file));
		if ($wait > 0 && $wait <= self::reboot_interval) {
			header('Retry-After: ' . $wait);
			throw new api_exception(429, 'rate_limited', 'This device was sent a reboot less than ' . self::reboot_interval . ' seconds ago. Try again in ' . $wait . ' seconds.');
		}
		return $file;
	}

	/**
	 * The registrations on every enabled SIP profile.
	 *
	 * @return array Each with profile, user and host (lower case), contact, agent and network_ip
	 */
	private function registrations(): array {
		$rows = $this->database->select("select sip_profile_name from v_sip_profiles where sip_profile_enabled = true ", null, 'all');
		$profiles = array_column(is_array($rows) ? $rows : [], 'sip_profile_name');
		$registrations = [];
		$answered = false;
		foreach ($profiles as $profile) {
			if (!preg_match('/^[A-Za-z0-9_.-]+$/', (string)$profile)) {
				continue;
			}
			$xml_string = event_socket::api('sofia xmlstatus profile ' . $profile . ' reg');
			if (!is_string($xml_string) || trim($xml_string) === '') {
				continue;
			}
			$answered = true;
			if (strpos($xml_string, '<profile>') === false) {
				//the profile is not running
				continue;
			}
			//remove what the switch does not escape, as the Registrations page does
			$xml_string = preg_replace('/&(?!(?:lt|gt|amp|quot|apos|#\d+|#x[\da-f]+);)/i', '&amp;', trim($xml_string));
			$xml_string = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $xml_string);
			$xml = @simplexml_load_string($xml_string);
			if ($xml === false || !isset($xml->registrations->registration)) {
				continue;
			}
			foreach ($xml->registrations->registration as $row) {
				$user = explode('@', strtolower((string)$row->user), 2);
				//the user and host go into the command to the switch
				if (count($user) !== 2 || !preg_match('/^[a-z0-9_.+*#-]+$/', $user[0]) || !preg_match('/^[a-z0-9_.:-]+$/', $user[1])) {
					continue;
				}
				$registrations[] = [
					'profile' => $profile,
					'user' => $user[0],
					'host' => $user[1],
					'contact' => (string)$row->contact,
					'agent' => (string)$row->agent,
					'network_ip' => (string)$row->{'network-ip'},
				];
			}
		}
		if (!$answered) {
			throw new api_exception(502, 'switch_unavailable', 'The switch did not return the registrations.');
		}
		return $registrations;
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
		return $this->with_children($row);
	}

	/**
	 * Add the lines, keys and settings to a device row. Keys and settings are
	 * only shown to users who can edit them, as on the edit page; settings
	 * can hold passwords.
	 */
	private function with_children(array $row): array {
		$row['lines'] = $this->lines($row['device_uuid']);
		if (permission_exists('device_key_edit')) {
			$row['keys'] = $this->keys($row['device_uuid']);
		}
		if (permission_exists('device_setting_edit')) {
			$row['settings'] = $this->settings_rows($row['device_uuid']);
		}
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
	 * The device's keys, in the order of the edit page.
	 */
	private function keys(string $device_uuid): array {
		$sql = "select device_key_uuid, " . implode(', ', array_keys(self::key_fields)) . " from v_device_keys ";
		$sql .= "where domain_uuid = :domain_uuid and device_uuid = :device_uuid ";
		$sql .= "order by device_key_vendor asc, " . self::key_order('device_key_category') . ", cast(device_key_id as numeric) asc ";
		$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'device_uuid' => $device_uuid], 'all');
		return is_array($rows) ? $rows : [];
	}

	/**
	 * The device's settings.
	 */
	private function settings_rows(string $device_uuid): array {
		$sql = "select device_setting_uuid, " . implode(', ', array_keys(self::setting_fields)) . " from v_device_settings ";
		$sql .= "where domain_uuid = :domain_uuid and device_uuid = :device_uuid ";
		$sql .= "order by device_setting_subcategory asc ";
		$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'device_uuid' => $device_uuid], 'all');
		return is_array($rows) ? $rows : [];
	}

	/**
	 * SQL to sort keys by category the way the edit pages do.
	 */
	public static function key_order(string $column): string {
		$sql = "case " . $column . " ";
		foreach (self::key_categories as $i => $category) {
			$sql .= "when '" . $category . "' then " . ($i + 1) . " ";
		}
		return $sql . "else 100 end";
	}

	/**
	 * The enabled vendors with the key types (vendor functions) each allows.
	 *
	 * @return array lower case vendor name => ['name' => vendor name, 'types' => [key type value => its name, ...]]
	 */
	public function key_vendors(): array {
		if ($this->key_vendors === null) {
			$this->key_vendors = [];
			$rows = $this->database->select("select name from v_device_vendors where enabled = true order by name asc ", null, 'all');
			foreach (is_array($rows) ? $rows : [] as $row) {
				if (!empty($row['name'])) {
					$this->key_vendors[strtolower($row['name'])] = ['name' => $row['name'], 'types' => []];
				}
			}
			$sql = "select v.name as vendor_name, f.type, f.value ";
			$sql .= "from v_device_vendors as v, v_device_vendor_functions as f ";
			$sql .= "where v.device_vendor_uuid = f.device_vendor_uuid ";
			$sql .= "and v.enabled = true and f.enabled = true ";
			$sql .= "order by v.name asc, f.type asc ";
			$rows = $this->database->select($sql, null, 'all');
			foreach (is_array($rows) ? $rows : [] as $row) {
				$vendor = strtolower((string)$row['vendor_name']);
				if (isset($this->key_vendors[$vendor]) && (string)$row['value'] !== '' && !isset($this->key_vendors[$vendor]['types'][(string)$row['value']])) {
					$this->key_vendors[$vendor]['types'][(string)$row['value']] = (string)$row['type'];
				}
			}
		}
		return $this->key_vendors;
	}

	/**
	 * Validate a list of keys. Used for device keys and, with the "profile_key_"
	 * prefix, for device profile keys.
	 *
	 * @param mixed       $body           The "keys" value from the request
	 * @param string      $prefix         Field name prefix: "device_key_" or "profile_key_"
	 * @param array       $fields         Writable key fields, as for convert()
	 * @param array       $ignore         Read-only key fields
	 * @param string|null $default_vendor  Vendor for keys sent without one
	 * @param bool        $vendor_required Whether every key must have a vendor
	 * @param array       $errors          Receives the field errors
	 *
	 * @return array The validated keys
	 */
	public function keys_input($body, string $prefix, array $fields, array $ignore, ?string $default_vendor, bool $vendor_required, array &$errors): array {
		if (!is_array($body) || !array_is_list($body)) {
			$errors['keys'] = 'Must be a list.';
			return [];
		}
		$vendors = $this->key_vendors();
		$default_vendor = strtolower((string)$default_vendor);
		if (!isset($vendors[$default_vendor])) {
			$default_vendor = '';
		}

		$keys = [];
		$used = [];
		foreach ($body as $i => $key_body) {
			if (!is_array($key_body) || array_is_list($key_body)) {
				$errors["keys[$i]"] = 'Must be an object.';
				continue;
			}

			//the list is replaced as a whole, so an empty field the user may not set is the same as leaving it out
			foreach ($key_body as $name => $value) {
				if (($value === null || $value === '') && isset($fields[$name][1]) && !permission_exists($fields[$name][1])) {
					unset($key_body[$name]);
				}
			}
			$key_errors = [];
			$key = $this->convert($key_body, $fields, $ignore, $key_errors);
			foreach ($key_errors as $name => $message) {
				$errors["keys[$i].$name"] = $message;
			}

			//vendor: the one that was sent, else the device's vendor, else none (the key is used for every vendor)
			$vendor = array_key_exists($prefix . 'vendor', $key) ? strtolower($key[$prefix . 'vendor']) : $default_vendor;
			if ($vendor !== '' && !isset($vendors[$vendor])) {
				$errors["keys[$i].{$prefix}vendor"] = 'Unknown vendor. Use one of: ' . implode(', ', array_keys($vendors)) . '.';
				continue;
			}
			if ($vendor === '' && $vendor_required) {
				$errors["keys[$i].{$prefix}vendor"] = 'The key vendor is required.';
				continue;
			}
			$key[$prefix . 'vendor'] = $vendor !== '' ? $vendors[$vendor]['name'] : '';

			//category
			$category = $key[$prefix . 'category'] ?? '';
			$categories = $vendor === 'polycom' ? self::key_categories_polycom : self::key_categories;
			if (isset($key_errors[$prefix . 'category'])) {
				//already reported
			}
			elseif ($category === '') {
				$errors["keys[$i].{$prefix}category"] = 'The key category is required.';
			}
			elseif (!in_array($category, $categories, true)) {
				$errors["keys[$i].{$prefix}category"] = 'Must be one of: ' . implode(', ', $categories) . '.';
			}

			//type: one of the vendor's functions
			$type = $key[$prefix . 'type'] ?? '';
			if ($vendor !== '') {
				$types = $vendors[$vendor]['types'];
			}
			else {
				$types = [];
				foreach ($vendors as $row) {
					$types += $row['types'];
				}
			}
			if (isset($key_errors[$prefix . 'type'])) {
				//already reported
			}
			elseif ($type === '') {
				$errors["keys[$i].{$prefix}type"] = 'The key type is required.';
			}
			elseif (!isset($types[$type])) {
				if ($vendor !== '') {
					$allowed = [];
					foreach ($types as $value => $name) {
						$allowed[] = (string)$value === $name ? $name : "$value ($name)";
					}
					$errors["keys[$i].{$prefix}type"] = "Not a key type of vendor '$vendor'. Use one of: " . implode(', ', $allowed) . '.';
				}
				else {
					$errors["keys[$i].{$prefix}type"] = 'Not a key type of any vendor.';
				}
			}

			//the edit pages offer key ids 1 to 255 and lines 0 to 99
			$key_id = $key[$prefix . 'id'] ?? '';
			if ($key_id !== '' && ((int)$key_id < 1 || (int)$key_id > 255)) {
				$errors["keys[$i].{$prefix}id"] = 'Must be from 1 to 255.';
			}
			$key_line = $key[$prefix . 'line'] ?? '';
			if ($key_line !== '' && (int)$key_line > 99) {
				$errors["keys[$i].{$prefix}line"] = 'Must be from 0 to 99.';
			}

			//a key id may be used once for each vendor and category
			if ($key_id !== '') {
				$key[$prefix . 'id'] = (string)(int)$key_id;
				$slot = $vendor . '|' . $category . '|' . (int)$key_id;
				if (isset($used[$slot])) {
					$errors["keys[$i].{$prefix}id"] = "Key ids must be different within a vendor and category.";
				}
				$used[$slot] = true;
			}
			$keys[$i] = $key;
		}

		//default key id: the next free one in the vendor and category
		foreach ($keys as $i => $key) {
			if (($key[$prefix . 'id'] ?? '') === '') {
				$group = strtolower($key[$prefix . 'vendor']) . '|' . ($key[$prefix . 'category'] ?? '') . '|';
				$key_id = 1;
				while (isset($used[$group . $key_id])) {
					$key_id++;
				}
				if ($key_id > 255) {
					$errors["keys[$i].{$prefix}id"] = 'There is no free key id in this category.';
					continue;
				}
				$used[$group . $key_id] = true;
				$keys[$i][$prefix . 'id'] = (string)$key_id;
			}
		}
		return array_values($keys);
	}

	/**
	 * Validate a list of settings. Used for device settings and for device
	 * profile settings.
	 *
	 * @param mixed  $body       The "settings" value from the request
	 * @param string $prefix     Field name prefix: "device_setting_" or "profile_setting_"
	 * @param string $name_field The field that holds the setting's name
	 * @param array  $fields     Writable setting fields, as for convert()
	 * @param array  $ignore     Read-only setting fields
	 * @param array  $errors     Receives the field errors
	 *
	 * @return array The validated settings
	 */
	public function settings_input($body, string $prefix, string $name_field, array $fields, array $ignore, array &$errors): array {
		if (!is_array($body) || !array_is_list($body)) {
			$errors['settings'] = 'Must be a list.';
			return [];
		}
		$settings = [];
		$names = [];
		foreach ($body as $i => $setting_body) {
			if (!is_array($setting_body) || array_is_list($setting_body)) {
				$errors["settings[$i]"] = 'Must be an object.';
				continue;
			}
			$setting_errors = [];
			$setting = $this->convert($setting_body, $fields, $ignore, $setting_errors);
			foreach ($setting_errors as $name => $message) {
				$errors["settings[$i].$name"] = $message;
			}

			//the name becomes a variable in the provisioning templates
			$name = $setting[$name_field] ?? '';
			if (isset($setting_errors[$name_field])) {
				//already reported
			}
			elseif ($name === '') {
				$errors["settings[$i].$name_field"] = 'The setting name is required.';
			}
			elseif (!preg_match('/^[A-Za-z0-9_.\-]+$/', $name)) {
				$errors["settings[$i].$name_field"] = 'May only contain letters, digits, underscores, dots and dashes.';
			}
			elseif (in_array($name, $names, true)) {
				$errors["settings[$i].$name_field"] = 'Setting names must be different.';
			}
			$names[] = $name;
			$settings[] = $setting + [$prefix . 'enabled' => 'true'];
		}
		return $settings;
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
	 * @param array|null $before The device as it is now, or null when it is being created
	 *
	 * @return array [device fields to save, lines, keys, settings]; each list is null when it was not sent
	 */
	private function input(?array $before): array {
		$body = $this->request->body;
		$lines_body = $body['lines'] ?? null;
		$has_lines = array_key_exists('lines', $body);
		$keys_body = $body['keys'] ?? null;
		$has_keys = array_key_exists('keys', $body);
		$settings_body = $body['settings'] ?? null;
		$has_settings = array_key_exists('settings', $body);
		unset($body['lines'], $body['keys'], $body['settings']);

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

		//the profile must be one the domain can use: its own or a global one
		if (isset($input['device_profile_uuid']) && $input['device_profile_uuid'] !== '' && $input['device_profile_uuid'] !== ($before['device_profile_uuid'] ?? null)) {
			$this->require_permission('device_profile_select');
			$found = 0;
			if (is_uuid($input['device_profile_uuid'])) {
				$sql = "select count(*) from v_device_profiles ";
				$sql .= "where (domain_uuid = :domain_uuid or domain_uuid is null) and device_profile_uuid = :device_profile_uuid ";
				$found = (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'device_profile_uuid' => $input['device_profile_uuid']], 'column');
			}
			if ($found === 0) {
				$errors['device_profile_uuid'] = 'Device profile not found.';
			}
		}
		elseif (isset($input['device_profile_uuid']) && $input['device_profile_uuid'] === '' && !empty($before['device_profile_uuid'])) {
			$this->require_permission('device_profile_select');
		}

		//the user must be an enabled user of the domain
		if (isset($input['device_user_uuid']) && $input['device_user_uuid'] !== '' && $input['device_user_uuid'] !== ($before['device_user_uuid'] ?? null)) {
			$found = 0;
			if (is_uuid($input['device_user_uuid'])) {
				$sql = "select count(*) from v_users ";
				$sql .= "where domain_uuid = :domain_uuid and user_uuid = :user_uuid and user_enabled = true ";
				$found = (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'user_uuid' => $input['device_user_uuid']], 'column');
			}
			if ($found === 0) {
				$errors['device_user_uuid'] = 'User not found in this domain.';
			}
		}

		//keys: a key without a vendor gets the device's vendor
		$keys = null;
		if ($has_keys) {
			$vendor = !empty($input['device_vendor']) ? $input['device_vendor'] : ($before['device_vendor'] ?? '');
			if ($vendor === '' || $vendor === null) {
				$vendor = $this->vendor($input + ($before ?? []));
			}
			$keys = $this->keys_input($keys_body, 'device_key_', self::key_fields, ['device_key_uuid'], $vendor, false, $errors);
		}

		//settings
		$settings = null;
		if ($has_settings) {
			$settings = $this->settings_input($settings_body, 'device_setting_', 'device_setting_subcategory', self::setting_fields, ['device_setting_uuid'], $errors);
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
		return [$input, $lines, $keys, $settings];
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
	 * Build the device_keys or device_settings records for database::save().
	 */
	private function child_records(string $device_uuid, array $rows, string $uuid_name): array {
		$records = [];
		foreach ($rows as $row) {
			$record = $row;
			$record[$uuid_name] = uuid();
			$record['device_uuid'] = $device_uuid;
			$record['domain_uuid'] = $this->domain_uuid;
			$records[] = $record;
		}
		return $records;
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
