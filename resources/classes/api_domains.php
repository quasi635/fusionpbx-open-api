<?php

/**
 * /v1/domains
 *
 * Follows core/domains/domain_edit.php. Creating a domain also imports the
 * default dialplans and creates the recordings and voicemail directories.
 *
 * Not supported: renaming a domain (the GUI rewrites dialplans, call records
 * and files on disk to do it) and deleting a domain. Use the GUI for those.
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
	 * Changes domain_description and domain_enabled.
	 */
	public function update(string $id): void {
		$this->require_permission('domain_edit');
		$before = $this->find($id);
		$input = $this->input();

		if (isset($input['domain_name']) && $input['domain_name'] !== $before['domain_name']) {
			throw new api_exception(422, 'validation_failed', 'Renaming a domain is not supported by the API.');
		}
		unset($input['domain_name']);
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$record = $input;
		$record['domain_uuid'] = $id;
		$this->save(['domains' => [$record]], self::app_name, self::app_uuid);

		$cache = new cache;
		$cache->flush();

		api_response::data($this->find($id));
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
