<?php

/**
 * /v1/fax
 *
 * A fax server is a virtual fax machine: an extension number that receives
 * faxes, stores them and sends them on by email.
 *
 *   POST /v1/fax
 *   {"fax_name": "Front Office", "fax_extension": "300", "fax_email": "office@example.com"}
 *
 * Follows app/fax/fax_edit.php and the dialplan() method of the fax class,
 * including the dialplan for the fax number and the inbox, sent and temp
 * directories under the switch storage path.
 *
 * Not handled: sending faxes, the fax queue, fax files and logs (they are
 * only removed together with their fax server), the users assigned to a fax
 * server, copying a fax server, and the email-to-fax connection columns
 * (fax_email_connection_*, fax_email_inbound_subject_tag,
 * fax_email_outbound_*), which fax_edit.php no longer saves; they are neither
 * accepted nor returned. The GUI has no limit setting for fax servers, so
 * none is enforced.
 */
class api_fax extends api_resource {

	const app_name = 'fax';
	const app_uuid = '24108154-4ac3-1db6-1551-4731703a4440';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'fax_name' => ['string', null],
		'fax_extension' => ['string', 'fax_extension'],
		'accountcode' => ['string', 'fax_accountcode'],
		'fax_destination_number' => ['string', 'fax_destination_number'],
		'fax_prefix' => ['string', 'fax_prefix'],
		'fax_email' => ['string', 'fax_email'],
		'fax_file' => ['string', 'fax_email'],
		'fax_email_confirmation' => ['string', 'fax_email_confirmation'],
		'fax_caller_id_name' => ['string', 'fax_caller_id_name'],
		'fax_caller_id_number' => ['string', 'fax_caller_id_number'],
		'fax_forward_number' => ['string', 'fax_forward_number'],
		'fax_toll_allow' => ['string', 'fax_toll_allow'],
		'fax_send_channels' => ['integer', 'fax_send_channels'],
		'fax_description' => ['string', null],
	];

	const read_only = ['fax_uuid', 'domain_uuid', 'dialplan_uuid', 'insert_date', 'update_date'];

	/**
	 * Longest value the GUI keeps for a field
	 */
	const max_lengths = [
		'fax_name' => 30,
		'fax_extension' => 15,
		'accountcode' => 80,
		'fax_prefix' => 12,
		'fax_caller_id_name' => 40,
		'fax_caller_id_number' => 20,
		'fax_forward_number' => 20,
		'fax_toll_allow' => 20,
	];

	/**
	 * GET /v1/fax?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('fax_extension_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$parameters = [];
		$where = $this->scope($parameters);
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(f.fax_name) like :search or lower(f.fax_email) like :search or f.fax_extension like :search ";
			$where .= "or f.fax_destination_number like :search or lower(f.fax_caller_id_name) like :search ";
			$where .= "or f.fax_caller_id_number like :search or f.fax_forward_number like :search or lower(f.fax_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_fax as f " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_fax as f " . $where;
		$sql .= "order by f.fax_name asc, f.fax_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');

		api_response::collection(is_array($rows) ? $rows : [], $total, $limit, $offset);
	}

	/**
	 * GET /v1/fax/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('fax_extension_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/fax
	 */
	public function create(): void {
		$this->require_permission('fax_extension_add');
		$input = $this->input();

		$errors = [];
		foreach (['fax_name', 'fax_extension'] as $name) {
			if (!isset($input[$name]) || $input[$name] === '') {
				$errors[$name] = 'Required.';
			}
		}
		$this->stop_on_errors($errors);

		//the numbers must be free
		$this->check_unique($this->numbers($input), null);

		//the values the GUI form sends for a new fax server
		if (permission_exists('fax_destination_number') && empty($input['fax_destination_number'])) {
			$input['fax_destination_number'] = $input['fax_extension'];
		}
		if (permission_exists('fax_email') && empty($input['fax_file'])) {
			$input['fax_file'] = 'attach';
		}
		if (permission_exists('fax_send_channels') && (!isset($input['fax_send_channels']) || $input['fax_send_channels'] === '')) {
			$input['fax_send_channels'] = '10';
		}

		$row = $input;
		$row['fax_uuid'] = uuid();
		$row['domain_uuid'] = $this->domain_uuid;
		$row['dialplan_uuid'] = uuid();

		$this->store($row, $row, 'fax_add');
		api_response::data($this->find($row['fax_uuid']), 201);
	}

	/**
	 * PUT or PATCH /v1/fax/<uuid>
	 * Only the fields that are sent are changed.
	 */
	public function update(string $id): void {
		$this->require_permission('fax_extension_edit');
		$before = $this->find($id);
		$input = $this->input();
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		foreach (['fax_name', 'fax_extension'] as $name) {
			if (array_key_exists($name, $input) && $input[$name] === '') {
				$errors[$name] = 'Cannot be empty.';
			}
		}
		$this->stop_on_errors($errors);

		//an empty destination number means the fax extension, as in the GUI
		if (array_key_exists('fax_destination_number', $input) && $input['fax_destination_number'] === '') {
			$input['fax_destination_number'] = $input['fax_extension'] ?? (string)$before['fax_extension'];
		}

		//the whole record, which the dialplan is rebuilt from
		$record = $input;
		foreach (['fax_name', 'fax_extension', 'fax_destination_number', 'fax_forward_number', 'fax_description'] as $name) {
			if (!array_key_exists($name, $record)) {
				$record[$name] = (string)$before[$name];
			}
		}
		$record['fax_uuid'] = $id;

		//numbers that changed must be free
		$changed = array_diff($this->numbers($record), [(string)$before['fax_extension'], (string)$before['fax_destination_number']]);
		$this->check_unique($changed, $id);

		$row = $input;
		$row['fax_uuid'] = $id;
		$row['domain_uuid'] = $this->domain_uuid;
		if (is_uuid($before['dialplan_uuid'])) {
			$record['dialplan_uuid'] = $before['dialplan_uuid'];

			//remove dialplan details left from older versions, as the fax class does
			$array = ['dialplan_details' => [['dialplan_uuid' => $before['dialplan_uuid'], 'domain_uuid' => $this->domain_uuid]]];
			$this->delete_rows($array, ['dialplan_detail_delete'], self::app_name, self::app_uuid);
		}
		else {
			$record['dialplan_uuid'] = uuid();
			$row['dialplan_uuid'] = $record['dialplan_uuid'];
		}

		$this->store($row, $record, 'fax_edit');
		api_response::data($this->find($id));
	}

	/**
	 * DELETE /v1/fax/<uuid>
	 * Removes the fax server with its user assignments, fax files, logs and
	 * dialplan. The directories of the fax server are left in place.
	 */
	public function delete(string $id): void {
		$this->require_permission('fax_extension_delete');
		$row = $this->find($id);

		//delete the stored faxes from the disk, as the fax class does
		$sql = "select fax_file_path, fax_file_type from v_fax_files ";
		$sql .= "where domain_uuid = :domain_uuid and fax_uuid = :fax_uuid ";
		$files = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'fax_uuid' => $id], 'all');
		foreach (is_array($files) ? $files : [] as $file) {
			$path = (string)$file['fax_file_path'];
			if (substr_count($path, '/temp/') > 0) {
				$path = str_replace('/temp/', '/' . $file['fax_file_type'] . '/', $path);
			}
			$this->unlink_fax_file($path);
			if ($file['fax_file_type'] == 'tif') {
				$this->unlink_fax_file(str_replace('.tif', '.pdf', $path));
			}
			elseif ($file['fax_file_type'] == 'pdf') {
				$this->unlink_fax_file(str_replace('.pdf', '.tif', $path));
			}
		}

		$array = [];
		foreach (['fax', 'fax_users', 'fax_files', 'fax_logs'] as $table) {
			$array[$table][0]['fax_uuid'] = $id;
			$array[$table][0]['domain_uuid'] = $this->domain_uuid;
		}
		$temporary = ['fax_delete', 'fax_user_delete', 'fax_file_delete', 'fax_log_delete'];
		if (is_uuid($row['dialplan_uuid'])) {
			$array['dialplans'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplans'][0]['domain_uuid'] = $this->domain_uuid;
			$array['dialplan_details'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplan_details'][0]['domain_uuid'] = $this->domain_uuid;
			$temporary[] = 'dialplan_delete';
			$temporary[] = 'dialplan_detail_delete';
		}
		$this->delete_rows($array, $temporary, self::app_name, self::app_uuid);

		$sql = "select count(*) from v_fax where fax_uuid = :fax_uuid ";
		if ((int)$this->database->select($sql, ['fax_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The fax server could not be deleted.');
		}

		$this->clear_cache();
		api_response::send(204);
	}

	/**
	 * Save the fax server with its dialplan, make its directories and make
	 * FreeSWITCH reload the dialplan.
	 *
	 * @param array  $row        Columns to save in v_fax
	 * @param array  $record     Whole record the dialplan is built from: fax_uuid, dialplan_uuid, fax_name,
	 *                           fax_extension, fax_destination_number, fax_forward_number, fax_description
	 * @param string $permission Temporary permission for the fax table: fax_add or fax_edit
	 */
	private function store(array $row, array $record, string $permission): void {
		//the number that is dialed to reach the fax server
		$destination_number = !empty($record['fax_destination_number']) ? $record['fax_destination_number'] : $record['fax_extension'];

		//faxes are saved with the forward number in front of the file name when it has $1 in it
		$forward_number = (string)($record['fax_forward_number'] ?? '');
		$forward_prefix = strripos($forward_number, '$1') === false ? '' : $forward_number . '#';

		//the file name of a received fax
		$last_fax = (string)$this->settings->get('fax', 'last_fax', '');
		if ($last_fax !== '') {
			$last_fax = "last_fax=" . $this->xml_attribute($last_fax);
		}
		else {
			$last_fax = "last_fax=\${caller_id_number}-\${strftime(%Y-%m-%d-%H-%M-%S)}";
		}
		$rxfax_data = $this->fax_directory((string)$record['fax_extension']) . '/inbox/' . $this->xml_attribute($forward_prefix) . '${last_fax}.tif';

		//dialplan
		$xml = "<extension name=\"" . $this->xml_attribute($record['fax_name']) . "\" continue=\"false\" uuid=\"" . $this->xml_attribute($record['dialplan_uuid']) . "\">\n";
		$xml .= "	<condition field=\"destination_number\" expression=\"^" . $this->xml_attribute($destination_number) . "$\">\n";
		$xml .= "		<action application=\"answer\" data=\"\"/>\n";
		$xml .= "		<action application=\"set\" data=\"fax_uuid=" . $this->xml_attribute($record['fax_uuid']) . "\"/>\n";
		$xml .= "		<action application=\"set\" data=\"api_hangup_hook=lua app/fax/resources/scripts/hangup_rx.lua\"/>\n";
		$variables = $this->settings->get('fax', 'variable', []);
		foreach (is_array($variables) ? $variables : [] as $data) {
			if (substr($data, 0, 8) == "inbound:") {
				$xml .= "		<action application=\"set\" data=\"" . $this->xml_attribute(substr($data, 8)) . "\"/>\n";
			}
			elseif (substr($data, 0, 9) != "outbound:") {
				$xml .= "		<action application=\"set\" data=\"" . $this->xml_attribute($data) . "\"/>\n";
			}
		}
		$xml .= "		<action application=\"set\" data=\"" . $last_fax . "\"/>\n";
		$xml .= "		<action application=\"rxfax\" data=\"" . $rxfax_data . "\"/>\n";
		$xml .= "		<action application=\"hangup\" data=\"\"/>\n";
		$xml .= "	</condition>\n";
		$xml .= "</extension>\n";

		$dialplan = [
			'app_uuid' => self::app_uuid,
			'domain_uuid' => $this->domain_uuid,
			'dialplan_uuid' => $record['dialplan_uuid'],
			'dialplan_name' => $record['fax_name'],
			'dialplan_number' => $record['fax_extension'],
			'dialplan_context' => $this->domain_name,
			'dialplan_continue' => 'false',
			'dialplan_xml' => $xml,
			'dialplan_order' => '40',
			'dialplan_enabled' => 'true',
			'dialplan_description' => (string)($record['fax_description'] ?? ''),
		];

		//save, with the temporary permissions the GUI grants
		$temporary = [$permission, 'dialplan_add', 'dialplan_edit'];
		$permissions = permissions::new();
		foreach ($temporary as $name) {
			$permissions->add($name, 'temp');
		}
		try {
			$this->save(['fax' => [$row], 'dialplans' => [$dialplan]], self::app_name, self::app_uuid);
		}
		finally {
			foreach ($temporary as $name) {
				$permissions->delete($name, 'temp');
			}
		}

		//make the directories of the fax server
		$directory = $this->fax_directory((string)$record['fax_extension']);
		foreach ([$directory . '/inbox', $directory . '/sent', $directory . '/temp'] as $path) {
			if (!is_dir($path) && !@mkdir($path, 0770, true) && !is_dir($path)) {
				error_log('api: could not create the fax directory ' . $path);
			}
		}

		$this->clear_cache();
	}

	/**
	 * The directory of a fax server, for example /var/lib/freeswitch/storage/fax/<domain>/300
	 */
	private function fax_directory(string $fax_extension): string {
		return $this->settings->get('switch', 'storage') . '/fax/' . $this->domain_name . '/' . $this->xml_attribute($fax_extension);
	}

	/**
	 * Delete a stored fax, but only when it is inside the fax directory of this domain.
	 */
	private function unlink_fax_file(string $path): void {
		$directory = realpath($this->settings->get('switch', 'storage') . '/fax/' . $this->domain_name);
		$file = realpath($path);
		if ($directory === false || $file === false || !is_file($file)) {
			return;
		}
		if (strpos($file, $directory . '/') === 0) {
			@unlink($file);
		}
	}

	private function clear_cache(): void {
		$cache = new cache($this->settings);
		$cache->delete('dialplan:' . $this->domain_name);
	}

	private function columns(): string {
		$columns = array_merge(self::read_only, array_keys(self::fields));
		return 'f.' . implode(', f.', $columns);
	}

	/**
	 * The where clause for the fax servers this user may see: all of the
	 * domain, or only the assigned ones, as in app/fax/fax.php.
	 */
	private function scope(array &$parameters): string {
		$where = "where f.domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		if (!permission_exists('fax_extension_view_domain') && !permission_exists('fax_extension_view_all')) {
			$where .= "and exists (select 1 from v_fax_users as u where u.fax_uuid = f.fax_uuid and u.domain_uuid = f.domain_uuid and u.user_uuid = :user_uuid) ";
			$parameters['user_uuid'] = $this->user_uuid;
		}
		return $where;
	}

	private function find(string $id): array {
		$parameters = [];
		$sql = "select " . $this->columns() . " from v_fax as f " . $this->scope($parameters);
		$sql .= "and f.fax_uuid = :fax_uuid ";
		$parameters['fax_uuid'] = $id;
		$row = $this->database->select($sql, $parameters, 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Fax server not found.');
		}
		return $row;
	}

	/**
	 * The numbers a record answers on.
	 */
	private function numbers(array $record): array {
		$numbers = [];
		foreach (['fax_extension', 'fax_destination_number'] as $name) {
			if (isset($record[$name]) && $record[$name] !== '') {
				$numbers[] = (string)$record[$name];
			}
		}
		return array_unique($numbers);
	}

	/**
	 * The numbers must not be used by an extension, a ring group or another fax server in the domain.
	 */
	private function check_unique(array $numbers, ?string $exclude_uuid): void {
		foreach ($numbers as $number) {
			$parameters = ['domain_uuid' => $this->domain_uuid, 'number' => $number];
			$sql = "select count(*) from v_extensions where domain_uuid = :domain_uuid and (extension = :number or number_alias = :number) ";
			$in_use = (int)$this->database->select($sql, $parameters, 'column') !== 0;
			if (!$in_use) {
				$sql = "select count(*) from v_ring_groups where domain_uuid = :domain_uuid and ring_group_extension = :number ";
				$in_use = (int)$this->database->select($sql, $parameters, 'column') !== 0;
			}
			if (!$in_use) {
				$sql = "select count(*) from v_fax where domain_uuid = :domain_uuid and (fax_extension = :number or fax_destination_number = :number) ";
				if ($exclude_uuid !== null) {
					$sql .= "and fax_uuid <> :fax_uuid ";
					$parameters['fax_uuid'] = $exclude_uuid;
				}
				$in_use = (int)$this->database->select($sql, $parameters, 'column') !== 0;
			}
			if ($in_use) {
				throw new api_exception(409, 'conflict', "The number '$number' is already in use.");
			}
		}
	}

	/**
	 * Validate the request body.
	 *
	 * @return array Fields to save
	 */
	private function input(): array {
		$body = $this->request->body;
		$errors = [];

		//email addresses may be sent as a list
		foreach (['fax_email', 'fax_email_confirmation'] as $name) {
			if (isset($body[$name]) && is_array($body[$name])) {
				if (!array_is_list($body[$name]) || $body[$name] !== array_filter($body[$name], 'is_string')) {
					$errors[$name] = 'Must be a string or a list of strings.';
					unset($body[$name]);
					continue;
				}
				$body[$name] = implode(',', $body[$name]);
			}
		}

		$input = $this->convert($body, self::fields, self::read_only, $errors);

		//the GUI changes these before it saves them
		if (isset($input['fax_name'])) {
			$input['fax_name'] = str_replace(' ', '-', $input['fax_name']);
		}
		foreach (['fax_email', 'fax_email_confirmation'] as $name) {
			if (isset($input[$name])) {
				$input[$name] = implode(',', array_filter(explode(',', str_replace(' ', '', $input[$name])), 'strlen'));
			}
		}
		if (isset($input['fax_forward_number']) && strlen($input['fax_forward_number']) > 3) {
			$input['fax_forward_number'] = str_replace([' ', '-'], '', $input['fax_forward_number']);
		}

		//length
		foreach (self::max_lengths as $name => $length) {
			if (isset($input[$name]) && strlen($input[$name]) > $length) {
				$errors[$name] = 'Must be at most ' . $length . ' characters.';
			}
		}

		//format
		$formats = [
			'fax_name' => ['/^[^<>"\'&$\\\\\/]+$/', 'May not contain < > " \' & $ \\ or /.'],
			'fax_extension' => ['/^[0-9]+$/', 'May only contain digits.'],
			'fax_destination_number' => ['/^[0-9]+$/', 'May only contain digits.'],
			'accountcode' => ['/^[A-Za-z0-9._@\-]+$/', 'May only contain letters, digits, dot, underscore, @ and dash.'],
			'fax_prefix' => ['/^[0-9*#+]+$/', 'May only contain digits, +, * and #.'],
			'fax_caller_id_name' => ['/^[^<>"\'`{}\[\]|,;$\\\\]+$/', 'May not contain quotes, brackets, | , ; $ or \\.'],
			'fax_caller_id_number' => ['/^\+?[0-9]+$/', 'May only contain digits, with an optional leading +.'],
			'fax_forward_number' => ['/^[0-9+*#]+$/', 'May only contain digits, +, * and #.'],
			'fax_toll_allow' => ['/^[A-Za-z0-9_,\-]+$/', 'May only contain letters, digits, underscore, dash and comma.'],
			'fax_file' => ['/^(attach|link)$/', "Must be 'attach' or 'link'."],
		];
		foreach ($formats as $name => [$pattern, $message]) {
			if (isset($input[$name]) && $input[$name] !== '' && !isset($errors[$name]) && !preg_match($pattern, $input[$name])) {
				$errors[$name] = $message;
			}
		}
		foreach (['fax_email', 'fax_email_confirmation'] as $name) {
			if (isset($input[$name]) && $input[$name] !== '') {
				foreach (explode(',', $input[$name]) as $address) {
					if (!valid_email($address)) {
						$errors[$name] = 'Must be one or more valid email addresses, separated by commas.';
					}
				}
			}
		}
		if (isset($input['fax_send_channels']) && $input['fax_send_channels'] !== '' && (int)$input['fax_send_channels'] < 1) {
			$errors['fax_send_channels'] = 'Must be 1 or more.';
		}

		$this->stop_on_errors($errors);
		return $input;
	}

}

?>
