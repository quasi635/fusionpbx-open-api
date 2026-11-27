<?php

/**
 * /v1/domains
 *
 * Follows core/domains/domain_edit.php and the domains class. Creating a
 * domain also imports the default dialplans and creates the recordings and
 * voicemail directories.
 *
 * Renaming and deleting change or remove everything a tenant has, so both
 * are guarded: see update() and delete().
 */
class api_domains extends api_resource {

	const app_name = 'domains';
	const app_uuid = '8b91605b-f6d2-42e6-a56d-5d1ded01bb44';

	const columns = 'domain_uuid, domain_name, domain_enabled, domain_description, insert_date, update_date';

	/**
	 * GET /v1/domains?limit=50&offset=0&search=
	 * Users without the domain_all permission only see their own domain.
	 */
	public function index(): void {
		$this->require_permission('domain_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where true ";
		$parameters = [];
		if (!permission_exists('domain_all')) {
			$where .= "and domain_uuid = :domain_uuid ";
			$parameters['domain_uuid'] = $this->domain_uuid;
		}
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(domain_name) like :search or lower(domain_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_domains " . $where, $parameters, 'column');
		$sql = "select " . self::columns . " from v_domains " . $where;
		$sql .= "order by domain_name asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');

		api_response::collection(is_array($rows) ? $rows : [], $total, $limit, $offset);
	}

	/**
	 * GET /v1/domains/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('domain_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/domains
	 * {"domain_name": "store.pbx.example.com", "domain_description": "Store", "domain_enabled": true}
	 */
	public function create(): void {
		$this->require_permission('domain_add');
		$input = $this->input();

		//the name is required and must be unique
		if (empty($input['domain_name'])) {
			throw new api_exception(422, 'validation_failed', "The 'domain_name' field is required.");
		}
		$sql = "select count(*) from v_domains where lower(domain_name) = :domain_name ";
		if ((int)$this->database->select($sql, ['domain_name' => $input['domain_name']], 'column') !== 0) {
			throw new api_exception(409, 'conflict', "The domain '" . $input['domain_name'] . "' already exists.");
		}

		//save the domain
		$domain_uuid = uuid();
		$record = $input + ['domain_enabled' => 'true', 'domain_description' => ''];
		$record['domain_uuid'] = $domain_uuid;
		$this->save(['domains' => [$record]], self::app_name, self::app_uuid);
		$domain_name = $record['domain_name'];

		//add the default dialplans and build their xml
		if (file_exists(dirname(__DIR__, 4) . '/app/dialplans/app_config.php')) {
			$dialplan = new dialplan;
			$dialplan->import([['domain_uuid' => $domain_uuid, 'domain_name' => $domain_name]]);

			$dialplans = new dialplan;
			$dialplans->source = 'details';
			$dialplans->destination = 'database';
			$dialplans->context = $domain_name;
			$dialplans->is_empty = 'dialplan_xml';
			$dialplans->xml();
		}

		//create the recordings and voicemail directories
		$directories = [];
		if (!empty($this->settings->get('switch', 'recordings'))) {
			$directories[] = $this->settings->get('switch', 'recordings') . '/' . $domain_name;
		}
		if (!empty($this->settings->get('switch', 'voicemail'))) {
			$directories[] = $this->settings->get('switch', 'voicemail') . '/default/' . $domain_name;
		}
		foreach ($directories as $directory) {
			if (!file_exists($directory) && !@mkdir($directory, 0770, true)) {
				error_log('api: unable to create ' . $directory);
			}
		}

		//clear the cache
		$cache = new cache;
		$cache->flush();

		api_response::data($this->find($domain_uuid, true), 201);
	}

	/**
	 * PUT or PATCH /v1/domains/<uuid>
	 * Changes domain_description and domain_enabled, and renames the domain
	 * when domain_name is different.
	 */
	public function update(string $id): void {
		$this->require_permission('domain_edit');
		$before = $this->find($id);
		$input = $this->input();
		if (array_key_exists('domain_name', $input) && $input['domain_name'] === $before['domain_name']) {
			unset($input['domain_name']);
		}
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}
		if (isset($input['domain_name'])) {
			$this->check_rename($id, $before['domain_name'], $input['domain_name']);
		}

		$record = $input;
		$record['domain_uuid'] = $id;
		$this->save(['domains' => [$record]], self::app_name, self::app_uuid);
		if (isset($input['domain_name'])) {
			$this->rename($id, $before['domain_name'], $input['domain_name']);
		}

		$cache = new cache;
		$cache->flush();

		api_response::data($this->find($id));
	}

	/**
	 * DELETE /v1/domains/<uuid>?confirm=<domain name>
	 *
	 * Deletes the domain and everything in it: extensions, devices,
	 * voicemail, call records, dialplans, gateways, recordings and so on.
	 * This cannot be undone. The domain's name must be sent in the "confirm"
	 * parameter, and the caller's own domain cannot be deleted.
	 */
	public function delete(string $id): void {
		$this->require_permission('domain_delete');
		$row = $this->find($id);
		$domain_name = $row['domain_name'];

		if (($this->request->query['confirm'] ?? '') !== $domain_name) {
			throw new api_exception(422, 'validation_failed', "Deleting a domain removes everything in it. To confirm, add '?confirm=" . $domain_name . "' to the request.");
		}
		if ($id === ($this->context['user_domain_uuid'] ?? null) || $id === $this->domain_uuid) {
			throw new api_exception(409, 'conflict', 'The domain this request is working in, or the one the API user belongs to, cannot be deleted.');
		}
		if ((int)$this->database->select("select count(*) from v_domains", null, 'column') < 2) {
			throw new api_exception(409, 'conflict', 'The only domain cannot be deleted.');
		}

		//stop the domain's gateways before their records go
		$profiles = [];
		if ($this->database->table_exists('v_gateways')) {
			$gateways = $this->database->select("select gateway_uuid, profile from v_gateways where domain_uuid = :domain_uuid ", ['domain_uuid' => $id], 'all');
			$event_socket = event_socket::create();
			foreach (is_array($gateways) ? $gateways : [] as $gateway) {
				$profile = preg_match('/^[A-Za-z0-9_-]+$/', (string)$gateway['profile']) ? $gateway['profile'] : 'external';
				$profiles[$profile] = true;
				if ($event_socket->is_connected() && is_uuid($gateway['gateway_uuid'])) {
					event_socket::api('sofia profile ' . $profile . ' killgw ' . $gateway['gateway_uuid']);
				}
			}
		}

		//delete the domain's rows from every table that has a domain_uuid, as domains::delete() does
		foreach ($this->domain_tables() as $table) {
			$this->database->app_name = 'domain_settings';
			$this->database->app_uuid = 'b31e723a-bf70-670c-a49b-470d2a232f71';
			$this->database->execute("delete from " . $table . " where domain_uuid = :domain_uuid ", ['domain_uuid' => $id]);
		}

		//delete the domain
		$this->delete_rows(['domains' => [['domain_uuid' => $id]]], [], self::app_name, self::app_uuid);
		if ((int)$this->database->select("select count(*) from v_domains where domain_uuid = :domain_uuid ", ['domain_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', "The domain's data was removed but the domain itself could not be deleted.");
		}

		//delete the domain's files
		foreach ($this->domain_paths($domain_name) as $path) {
			$this->remove_path($path);
		}

		//clear the cache and make the SIP profiles forget the gateways
		$cache = new cache;
		$cache->flush();
		$event_socket = event_socket::create();
		if ($event_socket->is_connected()) {
			foreach (array_keys($profiles) as $profile) {
				event_socket::api('sofia profile ' . $profile . ' rescan');
			}
		}

		api_response::send(204);
	}

	/**
	 * Stop unless the rename is safe to do.
	 */
	private function check_rename(string $id, string $old, string $new): void {
		$sql = "select count(*) from v_domains where lower(domain_name) = :domain_name and domain_uuid <> :domain_uuid ";
		if ((int)$this->database->select($sql, ['domain_name' => $new, 'domain_uuid' => $id], 'column') !== 0) {
			throw new api_exception(409, 'conflict', "The domain '$new' already exists.");
		}

		//the rename replaces the old name wherever it appears in the domain's
		//records, which would also change another domain's name that contains it
		$sql = "select domain_name from v_domains where domain_uuid <> :domain_uuid and position(:old in domain_name) > 0 ";
		$other = $this->database->select($sql, ['domain_uuid' => $id, 'old' => $old], 'column');
		if (!empty($other)) {
			throw new api_exception(409, 'conflict', "'$old' cannot be renamed through the API because its name is part of another domain's name ('$other'), and references to that domain would be changed too.");
		}
	}

	/**
	 * Replace the old domain name with the new one in the domain's records
	 * and rename its directories, as core/domains/domain_edit.php does.
	 */
	private function rename(string $id, string $old, string $new): void {
		//table => columns that hold the domain name
		$tables = [
			'v_dialplans' => ['dialplan_context', 'dialplan_xml'],
			'v_dialplan_details' => ['dialplan_detail_data'],
			'v_extensions' => ['user_context', 'accountcode', 'dial_domain'],
			'v_ivr_menus' => ['ivr_menu_context', 'ivr_menu_greet_long', 'ivr_menu_greet_short'],
			'v_ivr_menu_options' => ['ivr_menu_option_param'],
			'v_ring_groups' => ['ring_group_context', 'ring_group_forward_destination', 'ring_group_timeout_data'],
			'v_conference_sessions' => ['recording'],
			'v_conference_centers' => ['conference_center_greeting'],
			'v_call_center_queues' => ['queue_record_template'],
			'v_call_center_agents' => ['agent_contact'],
			'v_call_flows' => ['call_flow_data', 'call_flow_alternate_data', 'call_flow_context'],
			'v_device_lines' => ['server_address', 'server_address_primary', 'server_address_secondary', 'outbound_proxy_primary', 'outbound_proxy_secondary'],
		];
		$parameters = ['old' => $old, 'new' => $new, 'domain_uuid' => $id];
		foreach ($tables as $table => $columns) {
			if (!$this->database->table_exists($table)) {
				continue;
			}
			$sets = [];
			foreach ($columns as $column) {
				$sets[] = $column . " = replace(" . $column . ", :old, :new)";
			}
			$this->database->execute("update " . $table . " set " . implode(', ', $sets) . " where domain_uuid = :domain_uuid ", $parameters);
		}

		//destinations keep their actions and conditions as json
		if ($this->database->table_exists('v_destinations')) {
			$sql = "update v_destinations set ";
			$sql .= "destination_data = replace(destination_data, :old, :new), ";
			$sql .= "destination_alternate_data = replace(destination_alternate_data, :old, :new), ";
			$sql .= "destination_conditions = replace(destination_conditions::text, :old, :new)::json, ";
			$sql .= "destination_actions = replace(destination_actions::text, :old, :new)::json ";
			$sql .= "where domain_uuid = :domain_uuid ";
			$this->database->execute($sql, $parameters);
		}

		//call records
		if ($this->database->table_exists('v_xml_cdr')) {
			$this->database->execute("update v_xml_cdr set domain_name = :new where domain_uuid = :domain_uuid and domain_name = :old ", $parameters);
			$this->database->execute("update v_xml_cdr set context = :new where domain_uuid = :domain_uuid and context = :old ", $parameters);
		}

		//directories and files named after the domain
		$new_paths = $this->domain_paths($new);
		foreach ($this->domain_paths($old) as $key => $path) {
			if (file_exists($path) && !file_exists($new_paths[$key]) && !@rename($path, $new_paths[$key])) {
				error_log('api: unable to rename ' . $path);
			}
		}
	}

	/**
	 * The directories and files FusionPBX keeps for a domain.
	 */
	private function domain_paths(string $domain_name): array {
		//the name comes from the database; make sure it cannot leave the base directories
		if (!preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', $domain_name) || strpos($domain_name, '..') !== false) {
			return [];
		}
		$paths = [];
		$voicemail = $this->settings->get('switch', 'voicemail');
		if (!empty($voicemail)) {
			$paths['voicemail'] = $voicemail . '/default/' . $domain_name;
		}
		$storage = $this->settings->get('switch', 'storage');
		if (!empty($storage)) {
			$paths['fax'] = $storage . '/fax/' . $domain_name;
		}
		$recordings = $this->settings->get('switch', 'recordings');
		if (!empty($recordings)) {
			$paths['recordings'] = $recordings . '/' . $domain_name;
		}
		$dialplan = $this->settings->get('switch', 'dialplan');
		if (!empty($dialplan)) {
			$paths['dialplan'] = $dialplan . '/' . $domain_name;
			$paths['dialplan_xml'] = $dialplan . '/' . $domain_name . '.xml';
			$paths['public'] = $dialplan . '/public/' . $domain_name;
			$paths['public_xml'] = $dialplan . '/public/' . $domain_name . '.xml';
		}
		$extensions = $this->settings->get('switch', 'extensions');
		if (!empty($extensions)) {
			$paths['extensions'] = $extensions . '/' . $domain_name;
			$paths['extensions_xml'] = $extensions . '/' . $domain_name . '.xml';
		}
		return $paths;
	}

	/**
	 * Delete a file, or a directory with everything in it.
	 */
	private function remove_path(string $path): void {
		if (is_link($path) || is_file($path)) {
			@unlink($path);
			return;
		}
		if (!is_dir($path)) {
			return;
		}
		foreach (scandir($path) ?: [] as $entry) {
			if ($entry !== '.' && $entry !== '..') {
				$this->remove_path($path . '/' . $entry);
			}
		}
		if (!@rmdir($path)) {
			error_log('api: unable to remove ' . $path);
		}
	}

	/**
	 * Every table that has a domain_uuid column, from the installed apps'
	 * app_config.php files, except v_domains.
	 */
	private function domain_tables(): array {
		$apps = [];
		$x = 0;
		foreach (glob(dirname(__DIR__, 4) . '/*/*/app_config.php') ?: [] as $config_path) {
			include $config_path;
			$x++;
		}
		$tables = [];
		foreach ($apps as $app) {
			foreach ($app['db'] ?? [] as $row) {
				$table = is_array($row['table']['name'] ?? null) ? ($row['table']['name']['text'] ?? '') : ($row['table']['name'] ?? '');
				if (!preg_match('/^v_[a-z0-9_]+$/', (string)$table) || $table === 'v_domains') {
					continue;
				}
				foreach ($row['fields'] ?? [] as $field) {
					$name = is_array($field['name'] ?? null) ? ($field['name']['text'] ?? '') : ($field['name'] ?? '');
					if ($name === 'domain_uuid' && $this->database->table_exists($table)) {
						$tables[$table] = true;
					}
				}
			}
		}
		return array_keys($tables);
	}

	/**
	 * Get one domain or stop with 404. A user without domain_all can only get their own.
	 *
	 * @param bool $any Skip the own-domain rule; used for a domain the user just created
	 */
	private function find(string $id, bool $any = false): array {
		if (!$any && $id !== $this->domain_uuid && !permission_exists('domain_all')) {
			throw new api_exception(404, 'not_found', 'Domain not found.');
		}
		$sql = "select " . self::columns . " from v_domains where domain_uuid = :domain_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Domain not found.');
		}
		return $row;
	}

	/**
	 * Validate the request body and return the fields to save.
	 */
	private function input(): array {
		$input = [];
		$errors = [];
		foreach ($this->request->body as $name => $value) {
			switch ($name) {
				case 'domain_name':
					$value = is_string($value) ? strtolower(trim($value)) : '';
					//a host name: labels of letters, digits and hyphens, separated by dots
					if (strlen($value) > 253 || !preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))*$/', $value)) {
						$errors[$name] = 'Must be a valid host name.';
						break;
					}
					$input[$name] = $value;
					break;
				case 'domain_description':
					if ($value !== null && !is_string($value)) {
						$errors[$name] = 'Must be a string.';
						break;
					}
					$value = trim((string)$value);
					if (strlen($value) > 255 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
						$errors[$name] = 'Must be at most 255 characters with no control characters.';
						break;
					}
					$input[$name] = $value;
					break;
				case 'domain_enabled':
					if (!is_bool($value)) {
						$errors[$name] = 'Must be true or false.';
						break;
					}
					$input[$name] = $value ? 'true' : 'false';
					break;
				case 'domain_uuid':
				case 'insert_date':
				case 'update_date':
					//read-only; accepted and ignored so a fetched record can be sent back
					break;
				default:
					$errors[$name] = 'Unknown field.';
			}
		}
		if (!empty($errors)) {
			throw new api_exception(422, 'validation_failed', 'One or more fields are invalid.', $errors);
		}
		return $input;
	}

}

?>
