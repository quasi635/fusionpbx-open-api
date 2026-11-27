<?php

/**
 * /v1/device_profiles
 *
 * A device profile is a set of keys and provisioning settings shared by the
 * devices that use it (a device's device_profile_uuid). A profile belongs to
 * the domain or is global (domain_uuid null, usable by every domain).
 *
 *   POST /v1/device_profiles
 *   {"device_profile_name": "Sales",
 *    "keys": [{"profile_key_vendor": "yealink", "profile_key_category": "memory",
 *              "profile_key_type": "16", "profile_key_value": "102", "profile_key_label": "Workshop"}],
 *    "settings": [{"profile_setting_name": "yealink_time_zone", "profile_setting_value": "-5"}]}
 *
 * Follows app/devices/device_profile_edit.php, device_profiles.php and the
 * profile methods of the device class. Stricter than the GUI in two ways: a
 * global profile can only be created, changed or deleted with the
 * device_profile_domain permission (the GUI needs it only to choose a
 * profile's domain), and a profile that devices still use cannot be deleted
 * (the GUI deletes it and leaves the devices pointing at it). Not handled:
 * copying a profile, moving a profile to another domain, and listing the
 * profiles of every domain (device_profile_all).
 */
class api_device_profiles extends api_resource {

	const app_name = 'devices';
	const app_uuid = '4efa1a1a-32e7-bf83-534b-6c8299958a8e';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'device_profile_name' => ['string', null],
		'device_profile_enabled' => ['boolean', null],
		'device_profile_description' => ['string', null],
		'global' => ['boolean', 'device_profile_domain'],
	];

	const read_only = ['device_profile_uuid', 'domain_uuid', 'insert_date', 'update_date'];

	const columns = 'device_profile_uuid, domain_uuid, insert_date, update_date, device_profile_name, device_profile_enabled, device_profile_description';

	/**
	 * Writable key fields. The edit page shows the last three only with the
	 * matching device key permission.
	 */
	const key_fields = [
		'profile_key_category' => ['string', null],
		'profile_key_vendor' => ['string', null],
		'profile_key_id' => ['integer', null],
		'profile_key_type' => ['string', null],
		'profile_key_subtype' => ['string', null],
		'profile_key_line' => ['integer', null],
		'profile_key_value' => ['string', null],
		'profile_key_extension' => ['string', 'device_key_extension'],
		'profile_key_protected' => ['boolean', 'device_key_protected'],
		'profile_key_label' => ['string', null],
		'profile_key_icon' => ['string', 'device_key_icon'],
	];

	const setting_fields = [
		'profile_setting_name' => ['string', null],
		'profile_setting_value' => ['string', null],
		'profile_setting_enabled' => ['boolean', null],
		'profile_setting_description' => ['string', null],
	];

	/**
	 * GET /v1/device_profiles?limit=50&offset=0&search=
	 * The domain's profiles and the global ones.
	 */
	public function index(): void {
		$this->require_permission('device_profile_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where (domain_uuid = :domain_uuid or domain_uuid is null) ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(device_profile_name) like :search or lower(device_profile_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_device_profiles " . $where, $parameters, 'column');
		$sql = "select " . self::columns . " from v_device_profiles " . $where;
		$sql .= "order by device_profile_name asc, device_profile_uuid asc ";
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
	 * GET /v1/device_profiles/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('device_profile_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/device_profiles
	 */
	public function create(): void {
		$this->require_permission('device_profile_add');
		[$input, $keys, $settings] = $this->input(null);

		if (empty($input['device_profile_name'])) {
			throw new api_exception(422, 'validation_failed', "The 'device_profile_name' field is required.");
		}
		if (!empty($keys)) {
			$this->require_permission('device_profile_key_add');
		}
		if (!empty($settings)) {
			$this->require_permission('device_profile_setting_edit');
			$this->require_permission('device_profile_setting_add');
		}

		//build the record
		$device_profile_uuid = uuid();
		$domain_uuid = ($input['global'] ?? 'false') === 'true' ? null : $this->domain_uuid;
		unset($input['global']);
		$record = $input + ['device_profile_enabled' => 'true'];
		$record['device_profile_uuid'] = $device_profile_uuid;
		$record['domain_uuid'] = $domain_uuid;
		if (!empty($keys)) {
			$record['device_profile_keys'] = $this->child_records($device_profile_uuid, $domain_uuid, $keys, 'device_profile_key_uuid');
		}
		if (!empty($settings)) {
			$record['device_profile_settings'] = $this->child_records($device_profile_uuid, $domain_uuid, $settings, 'device_profile_setting_uuid');
		}

		$this->save(['device_profiles' => [$record]], self::app_name, self::app_uuid);
		api_response::data($this->find($device_profile_uuid), 201);
	}

	/**
	 * PUT or PATCH /v1/device_profiles/<uuid>
	 * Only the fields that are sent are changed. If "keys" or "settings" is
	 * sent it replaces all of the profile's keys or settings.
	 */
	public function update(string $id): void {
		$this->require_permission('device_profile_edit');
		$before = $this->find($id);
		if ($before['global']) {
			$this->require_global();
		}
		[$input, $keys, $settings] = $this->input($before);
		if (empty($input) && $keys === null && $settings === null) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}
		if (array_key_exists('device_profile_name', $input) && $input['device_profile_name'] === '') {
			throw new api_exception(422, 'validation_failed', "The 'device_profile_name' field cannot be empty.");
		}

		//check the permissions for both lists before either is changed
		if ($keys !== null) {
			$this->require_permission('device_profile_key_add');
			$this->require_permission('device_profile_key_delete');
		}
		if ($settings !== null) {
			$this->require_permission('device_profile_setting_edit');
			$this->require_permission('device_profile_setting_add');
			$this->require_permission('device_profile_setting_delete');
		}

		//the profile's domain: unchanged unless "global" is sent
		$domain_uuid = $before['domain_uuid'];
		if (isset($input['global']) && $input['global'] !== '') {
			$domain_uuid = $input['global'] === 'true' ? null : $this->domain_uuid;
		}
		unset($input['global']);

		$record = $input;
		$record['device_profile_uuid'] = $id;
		$record['domain_uuid'] = $domain_uuid;

		//replace the keys, or keep them in the same domain as the profile
		if ($keys !== null) {
			$this->delete_rows(['device_profile_keys' => [['device_profile_uuid' => $id]]], [], self::app_name, self::app_uuid);
			if (!empty($keys)) {
				$record['device_profile_keys'] = $this->child_records($id, $domain_uuid, $keys, 'device_profile_key_uuid');
			}
		}
		elseif ($domain_uuid !== $before['domain_uuid']) {
			$this->require_permission('device_profile_key_edit');
			foreach ($this->child_uuids('v_device_profile_keys', 'device_profile_key_uuid', $id) as $uuid) {
				$record['device_profile_keys'][] = ['device_profile_key_uuid' => $uuid, 'device_profile_uuid' => $id, 'domain_uuid' => $domain_uuid];
			}
		}

		//replace the settings, or keep them in the same domain as the profile
		if ($settings !== null) {
			$this->delete_rows(['device_profile_settings' => [['device_profile_uuid' => $id]]], [], self::app_name, self::app_uuid);
			if (!empty($settings)) {
				$record['device_profile_settings'] = $this->child_records($id, $domain_uuid, $settings, 'device_profile_setting_uuid');
			}
		}
		elseif ($domain_uuid !== $before['domain_uuid']) {
			$this->require_permission('device_profile_setting_edit');
			foreach ($this->child_uuids('v_device_profile_settings', 'device_profile_setting_uuid', $id) as $uuid) {
				$record['device_profile_settings'][] = ['device_profile_setting_uuid' => $uuid, 'device_profile_uuid' => $id, 'domain_uuid' => $domain_uuid];
			}
		}

		$this->save(['device_profiles' => [$record]], self::app_name, self::app_uuid);
		api_response::data($this->find($id));
	}

	/**
	 * DELETE /v1/device_profiles/<uuid>
	 * Removes the profile with its keys and settings, unless a device uses it.
	 */
	public function delete(string $id): void {
		$this->require_permission('device_profile_delete');
		$before = $this->find($id);
		if ($before['global']) {
			$this->require_global();
		}

		//a global profile can be in use in any domain
		$sql = "select count(*) from v_devices where device_profile_uuid = :device_profile_uuid ";
		$count = (int)$this->database->select($sql, ['device_profile_uuid' => $id], 'column');
		if ($count !== 0) {
			throw new api_exception(409, 'conflict', 'The device profile is used by ' . $count . ($count === 1 ? ' device.' : ' devices.') . ' Remove it from the devices first.');
		}

		//the same delete array as device::delete_profiles()
		$array = [];
		foreach (['device_profiles', 'device_profile_keys', 'device_profile_settings'] as $table) {
			$array[$table][0]['device_profile_uuid'] = $id;
		}
		$this->delete_rows($array, ['device_profile_key_delete', 'device_profile_setting_delete'], self::app_name, self::app_uuid);

		$sql = "select count(*) from v_device_profiles where device_profile_uuid = :device_profile_uuid ";
		if ((int)$this->database->select($sql, ['device_profile_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The device profile could not be deleted.');
		}
		api_response::send(204);
	}

	/**
	 * A global profile is shared by every domain, so changing it needs the
	 * permission the GUI asks for to make a profile global.
	 */
	private function require_global(): void {
		if (!permission_exists('device_profile_domain')) {
			throw new api_exception(403, 'forbidden', "Changing a global device profile requires the 'device_profile_domain' permission.");
		}
	}

	/**
	 * A profile of this domain or a global one.
	 */
	private function find(string $id): array {
		$sql = "select " . self::columns . " from v_device_profiles ";
		$sql .= "where (domain_uuid = :domain_uuid or domain_uuid is null) and device_profile_uuid = :device_profile_uuid ";
		$row = is_uuid($id) ? $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'device_profile_uuid' => $id], 'row') : null;
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Device profile not found.');
		}
		return $this->with_children($row);
	}

	/**
	 * Add "global", the keys and the settings to a profile row. Keys and
	 * settings are shown to the users who can open the edit page that shows
	 * them; settings can hold passwords.
	 */
	private function with_children(array $row): array {
		$row['global'] = $row['domain_uuid'] === null;
		if (permission_exists('device_profile_add') || permission_exists('device_profile_edit')) {
			$sql = "select device_profile_key_uuid, " . implode(', ', array_keys(self::key_fields)) . " from v_device_profile_keys ";
			$sql .= "where device_profile_uuid = :device_profile_uuid ";
			$sql .= "order by profile_key_vendor asc, " . api_devices::key_order('profile_key_category') . ", profile_key_id asc ";
			$rows = $this->database->select($sql, ['device_profile_uuid' => $row['device_profile_uuid']], 'all');
			$row['keys'] = is_array($rows) ? $rows : [];

			if (permission_exists('device_profile_setting_edit')) {
				$sql = "select device_profile_setting_uuid, " . implode(', ', array_keys(self::setting_fields)) . " from v_device_profile_settings ";
				$sql .= "where device_profile_uuid = :device_profile_uuid ";
				$sql .= "order by profile_setting_name asc ";
				$rows = $this->database->select($sql, ['device_profile_uuid' => $row['device_profile_uuid']], 'all');
				$row['settings'] = is_array($rows) ? $rows : [];
			}
		}
		return $row;
	}

	/**
	 * The uuids of a profile's keys or settings.
	 */
	private function child_uuids(string $table, string $uuid_name, string $device_profile_uuid): array {
		$sql = "select " . $uuid_name . " from " . $table . " where device_profile_uuid = :device_profile_uuid ";
		$rows = $this->database->select($sql, ['device_profile_uuid' => $device_profile_uuid], 'all');
		return is_array($rows) ? array_column($rows, $uuid_name) : [];
	}

	/**
	 * Validate the request body.
	 *
	 * @param array|null $before The profile as it is now, or null when it is being created
	 *
	 * @return array [profile fields to save, keys, settings]; each list is null when it was not sent
	 */
	private function input(?array $before): array {
		$body = $this->request->body;
		$keys_body = $body['keys'] ?? null;
		$has_keys = array_key_exists('keys', $body);
		$settings_body = $body['settings'] ?? null;
		$has_settings = array_key_exists('settings', $body);
		unset($body['keys'], $body['settings']);

		//"global" is also returned, so a fetched record can be sent back without the permission to change it
		if ($before !== null && array_key_exists('global', $body) && $body['global'] === $before['global']) {
			unset($body['global']);
		}

		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);
		if (isset($input['global']) && $input['global'] === '') {
			$errors['global'] = 'Must be true or false.';
		}

		//the validation is shared with the device keys and settings
		$devices = $this->resource('api_devices');
		$keys = null;
		if ($has_keys) {
			//the edit page only saves keys that have a vendor
			$keys = $devices->keys_input($keys_body, 'profile_key_', self::key_fields, ['device_profile_key_uuid'], null, true, $errors);
			foreach ($keys as $i => $key) {
				if (($key['profile_key_protected'] ?? '') === '') {
					$keys[$i]['profile_key_protected'] = 'false';
				}
			}
		}
		$settings = null;
		if ($has_settings) {
			$settings = $devices->settings_input($settings_body, 'profile_setting_', 'profile_setting_name', self::setting_fields, ['device_profile_setting_uuid'], $errors);
		}

		$this->stop_on_errors($errors);
		return [$input, $keys, $settings];
	}

	/**
	 * Build the device_profile_keys or device_profile_settings records for
	 * database::save(). They take the profile's domain, as on the edit page.
	 */
	private function child_records(string $device_profile_uuid, ?string $domain_uuid, array $rows, string $uuid_name): array {
		$records = [];
		foreach ($rows as $row) {
			$record = $row;
			$record[$uuid_name] = uuid();
			$record['device_profile_uuid'] = $device_profile_uuid;
			$record['domain_uuid'] = $domain_uuid;
			$records[] = $record;
		}
		return $records;
	}

}

?>
