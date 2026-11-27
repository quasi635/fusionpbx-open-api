<?php

/**
 * /v1/phrases
 *
 * A phrase is a named sequence of audio steps: play a recording or sound
 * file, pause. IVR menus and other features use it as a greeting with
 * "phrase:<phrase_uuid>".
 *
 *   POST /v1/phrases
 *   {"phrase_name": "welcome", "details": [
 *     {"phrase_detail_function": "play-file", "phrase_detail_data": "welcome.wav"},
 *     {"phrase_detail_function": "execute", "phrase_detail_data": "sleep(500)"},
 *     {"phrase_detail_function": "play-file", "phrase_detail_data": "ivr/ivr-please_hold.wav"}]}
 *
 * Follows app/phrases/phrase_edit.php and the phrases class. FreeSWITCH
 * reads phrases from the database through the xml handler (languages.lua),
 * so after a change only the cache of the phrase is cleared; the GUI no
 * longer writes phrase XML files (save_phrases_xml is commented out there)
 * and neither does the API.
 *
 * Phrases always belong to the current domain; global phrases
 * (phrase_domain), copying, and typing a free play-file path are not
 * handled.
 */
class api_phrases extends api_resource {

	const app_name = 'phrases';
	const app_uuid = '5c6f597c-9b78-11e4-89d3-123b93f75cba';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'phrase_name' => ['string', null],
		'phrase_language' => ['string', null],
		'phrase_enabled' => ['boolean', null],
		'phrase_description' => ['string', null],
	];

	const read_only = ['phrase_uuid', 'domain_uuid', 'insert_date', 'update_date'];

	const detail_fields = [
		'phrase_detail_function' => ['string', null],
		'phrase_detail_data' => ['string', null],
	];

	const detail_read_only = ['phrase_detail_uuid', 'phrase_detail_order'];

	//the most steps a phrase can have; the order is stored as three digits
	const detail_limit = 99;

	//applications that run code or commands; never accepted in an execute step
	const execute_denied = [
		'system', 'bgsystem', 'lua', 'luarun', 'python', 'perl', 'perlrun', 'js', 'jsrun', 'javascript', 'v8',
		'java', 'managed', 'mono', 'spawn', 'bg_spawn', 'bgapi', 'api', 'expr', 'eval', 'execute_extension',
		'set', 'export', 'set_global', 'unset', 'multiset', 'curl', 'http', 'socket', 'erlang', 'record',
		'record_session', 'bridge', 'transfer', 'originate', 'enum', 'event', 'sched_api', 'sched_transfer',
		'sched_broadcast', 'sched_hangup', 'eavesdrop', 'userspy', 'three_way', 'intercept', 'db', 'hash', 'group',
	];

	private $recordings;
	private $sounds;

	/**
	 * GET /v1/phrases?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('phrase_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(phrase_name) like :search or lower(phrase_language) like :search or lower(phrase_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_phrases " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_phrases " . $where;
		$sql .= "order by phrase_name asc, phrase_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row['details'] = $this->details($row['phrase_uuid']);
		}

		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/phrases/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('phrase_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/phrases
	 */
	public function create(): void {
		$this->require_permission('phrase_add');
		[$input, $details] = $this->input();

		$errors = [];
		if (!isset($input['phrase_name']) || $input['phrase_name'] === '') {
			$errors['phrase_name'] = 'Required.';
		}
		$this->stop_on_errors($errors);
		if (($input['phrase_language'] ?? '') === '') {
			unset($input['phrase_language']);
		}

		$record = $input + [
			'phrase_language' => 'en',
			'phrase_enabled' => 'true',
			'phrase_description' => '',
		];
		$record['phrase_uuid'] = uuid();
		$record['domain_uuid'] = $this->domain_uuid;

		$this->store($record, $details ?? []);
		$this->clear_cache($record['phrase_uuid'], [$record['phrase_language']]);
		api_response::data($this->find($record['phrase_uuid']), 201);
	}

	/**
	 * PUT or PATCH /v1/phrases/<uuid>
	 * Only the fields that are sent are changed. If "details" is sent it
	 * replaces all of the phrase's steps.
	 */
	public function update(string $id): void {
		$this->require_permission('phrase_edit');
		$before = $this->find($id);
		[$input, $details] = $this->input();
		if (empty($input) && $details === null) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		foreach (['phrase_name', 'phrase_language'] as $name) {
			if (array_key_exists($name, $input) && $input[$name] === '') {
				$errors[$name] = 'Cannot be empty.';
			}
		}
		$this->stop_on_errors($errors);

		$record = $input;
		$record['phrase_uuid'] = $id;
		$record['domain_uuid'] = $this->domain_uuid;

		//replace the steps
		if ($details !== null) {
			$array = ['phrase_details' => [['phrase_uuid' => $id, 'domain_uuid' => $this->domain_uuid]]];
			$this->delete_rows($array, ['phrase_detail_delete'], self::app_name, self::app_uuid);
		}

		$this->store($record, $details ?? []);
		$this->clear_cache($id, [(string)$before['phrase_language'], $input['phrase_language'] ?? '']);
		api_response::data($this->find($id));
	}

	/**
	 * DELETE /v1/phrases/<uuid>
	 * Removes the phrase with its steps. As in the GUI, it is not checked
	 * whether an IVR menu or another feature still uses the phrase.
	 */
	public function delete(string $id): void {
		$this->require_permission('phrase_delete');
		$row = $this->find($id);

		$array = [];
		foreach (['phrases', 'phrase_details'] as $table) {
			$array[$table][0]['phrase_uuid'] = $id;
			$array[$table][0]['domain_uuid'] = $this->domain_uuid;
		}
		$this->delete_rows($array, ['phrase_detail_delete'], self::app_name, self::app_uuid);

		$sql = "select count(*) from v_phrases where phrase_uuid = :phrase_uuid ";
		if ((int)$this->database->select($sql, ['phrase_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The phrase could not be deleted.');
		}

		$this->clear_cache($id, [(string)$row['phrase_language']]);
		api_response::send(204);
	}

	/**
	 * Save the phrase with its steps, with the temporary permission the GUI
	 * grants for the steps.
	 */
	private function store(array $record, array $details): void {
		foreach ($details as $i => $detail) {
			$record['phrase_details'][] = [
				'phrase_detail_uuid' => uuid(),
				'phrase_uuid' => $record['phrase_uuid'],
				'domain_uuid' => $this->domain_uuid,
				//three digits, because FreeSWITCH's xml handler sorts the order as text
				'phrase_detail_order' => str_pad((string)(($i + 1) * 10), 3, '0', STR_PAD_LEFT),
				'phrase_detail_tag' => 'action',
				'phrase_detail_pattern' => null,
				'phrase_detail_function' => $detail['phrase_detail_function'],
				'phrase_detail_data' => $detail['phrase_detail_data'],
				'phrase_detail_method' => null,
				'phrase_detail_type' => null,
				'phrase_detail_group' => '0',
			];
		}

		$permissions = permissions::new();
		$permissions->add('phrase_detail_add', 'temp');
		try {
			$this->save(['phrases' => [$record]], self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete('phrase_detail_add', 'temp');
		}
	}

	/**
	 * Clear the cached XML of the phrase. languages.lua caches each phrase
	 * as "languages:<language>:<phrase_uuid>"; the phrases class also clears
	 * "languages:<language>".
	 */
	private function clear_cache(string $phrase_uuid, array $languages): void {
		$cache = new cache($this->settings);
		foreach (array_unique($languages) as $language) {
			if (!$this->valid_language($language) || !is_uuid($phrase_uuid)) {
				continue;
			}
			$cache->delete('languages:' . $language . ':' . $phrase_uuid);
			$cache->delete('languages:' . $language);
		}
	}

	private function valid_language($language): bool {
		return is_string($language) && preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})?$/D', $language) === 1;
	}

	private function columns(): string {
		return implode(', ', array_merge(self::read_only, array_keys(self::fields)));
	}

	private function find(string $id): array {
		$sql = "select " . $this->columns() . " from v_phrases ";
		$sql .= "where domain_uuid = :domain_uuid and phrase_uuid = :phrase_uuid ";
		$row = is_uuid($id) ? $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'phrase_uuid' => $id], 'row') : null;
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Phrase not found.');
		}
		$row['details'] = $this->details($id);
		return $row;
	}

	private function details(string $phrase_uuid): array {
		$sql = "select phrase_detail_uuid, phrase_detail_function, phrase_detail_data, phrase_detail_order from v_phrase_details ";
		$sql .= "where domain_uuid = :domain_uuid and phrase_uuid = :phrase_uuid ";
		$sql .= "order by phrase_detail_order asc, phrase_detail_uuid asc ";
		$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'phrase_uuid' => $phrase_uuid], 'all');
		return is_array($rows) ? $rows : [];
	}

	/**
	 * The directory of the domain's recordings, with a slash at the end.
	 */
	private function recordings_path(): string {
		return rtrim((string)$this->settings->get('switch', 'recordings', ''), '/') . '/' . $this->domain_name . '/';
	}

	/**
	 * Check the data of a play-file step against what the GUI offers: a
	 * recording of the domain or a sound file of the switch.
	 *
	 * @return string|null The value to store, or null when it is neither
	 */
	private function play_file(string $data): ?string {
		//recordings, by file name or in the form the GUI stores
		$filename = $data;
		$path = $this->recordings_path();
		if (strpos($filename, $path) === 0) {
			$filename = substr($filename, strlen($path));
		}
		elseif (preg_match('/^\$\{lua streamfile\.lua ([^}]+)\}$/D', $filename, $matches)) {
			$filename = $matches[1];
		}
		if ($this->recordings === null) {
			$sql = "select recording_filename from v_recordings where domain_uuid = :domain_uuid ";
			$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid], 'all');
			$this->recordings = array_column(is_array($rows) ? $rows : [], 'recording_filename');
		}
		if ($filename !== '' && strpos($filename, '/') === false && in_array($filename, $this->recordings, true)) {
			if ($this->settings->get('recordings', 'storage_type', '') === 'base64') {
				return '${lua streamfile.lua ' . $filename . '}';
			}
			return $path . $filename;
		}

		//sound files
		if ($this->sounds === null) {
			$file = new file(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
			$sounds = $file->sounds();
			$this->sounds = is_array($sounds) ? $sounds : [];
		}
		if ($data !== '' && in_array($data, $this->sounds, true)) {
			return $data;
		}
		return null;
	}

	/**
	 * Check the data of an execute step. Everyone may pause, with the
	 * lengths the GUI offers; other applications need phrase_execute.
	 *
	 * @return string|null An error message, or null when the data is fine
	 */
	private function execute(string $data): ?string {
		//pause: 0.1 to 5 seconds in steps of 0.1
		if (preg_match('/^sleep\(([0-9]{3,4})\)$/D', $data, $matches)) {
			$milliseconds = (int)$matches[1];
			if ($milliseconds >= 100 && $milliseconds <= 5000 && $milliseconds % 100 === 0) {
				return null;
			}
		}
		if (!permission_exists('phrase_execute')) {
			return "Must be a pause of 100 to 5000 milliseconds in steps of 100, for example 'sleep(500)'. Other applications require the 'phrase_execute' permission.";
		}

		//an application with its arguments, limited to what is safe inside the generated XML
		if (!preg_match('/^([a-z][a-z0-9_]{0,31})\(([A-Za-z0-9 _.,:;\/=+@*#%!?-]{0,200})\)$/D', $data, $matches) || strpos($matches[2], '..') !== false) {
			return "Must be in the form 'application(arguments)'; the arguments may only contain letters, digits, spaces and _ . , : ; / = + @ * # % ! ? -, without '..'.";
		}
		if (in_array($matches[1], self::execute_denied, true)) {
			return "The application '" . $matches[1] . "' is not allowed in a phrase.";
		}
		return null;
	}

	/**
	 * Validate the request body.
	 *
	 * @return array [fields to save, details or null when not sent]
	 */
	private function input(): array {
		$body = $this->request->body;
		$details_body = $body['details'] ?? null;
		$has_details = array_key_exists('details', $body);
		unset($body['details']);

		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);

		//clean the name as the GUI does; it is limited to what is safe in a destination label
		if (isset($input['phrase_name']) && $input['phrase_name'] !== '') {
			$input['phrase_name'] = str_replace([' ', "'"], ['_', ''], $input['phrase_name']);
			if (!preg_match('/^[A-Za-z0-9_.-]{1,100}$/D', $input['phrase_name'])) {
				$errors['phrase_name'] = 'May only contain letters, digits, _ . and - (spaces become _), at most 100 characters.';
			}
		}
		//the language is part of the cache key and of the generated XML
		if (isset($input['phrase_language']) && $input['phrase_language'] !== '' && !$this->valid_language($input['phrase_language'])) {
			$errors['phrase_language'] = "Must be a language code such as 'en' or 'fr'.";
		}
		if (array_key_exists('phrase_enabled', $input) && $input['phrase_enabled'] === '') {
			$errors['phrase_enabled'] = 'Must be true or false.';
		}

		//steps
		$details = null;
		if ($has_details) {
			if (!is_array($details_body) || !array_is_list($details_body)) {
				$errors['details'] = 'Must be a list.';
			}
			elseif (count($details_body) > self::detail_limit) {
				$errors['details'] = 'At most ' . self::detail_limit . ' steps.';
			}
			else {
				$details = [];
				foreach ($details_body as $i => $detail_body) {
					if (!is_array($detail_body) || (array_is_list($detail_body) && !empty($detail_body))) {
						$errors["details[$i]"] = 'Must be an object.';
						continue;
					}
					$detail_errors = [];
					$detail = $this->convert($detail_body, self::detail_fields, self::detail_read_only, $detail_errors);
					foreach ($detail_errors as $name => $message) {
						$errors["details[$i].$name"] = $message;
					}
					if (!empty($detail_errors)) {
						continue;
					}
					$function = $detail['phrase_detail_function'] ?? '';
					$data = $detail['phrase_detail_data'] ?? '';
					if ($function !== 'play-file' && $function !== 'execute') {
						$errors["details[$i].phrase_detail_function"] = "Required. Must be 'play-file' or 'execute'.";
						continue;
					}
					if ($data === '') {
						$errors["details[$i].phrase_detail_data"] = 'Required.';
						continue;
					}
					if ($function === 'play-file') {
						$stored = $this->play_file($data);
						if ($stored === null) {
							$errors["details[$i].phrase_detail_data"] = 'Must be the file name of a recording of this domain or a sound file of the switch.';
							continue;
						}
						$data = $stored;
					}
					else {
						$error = $this->execute($data);
						if ($error !== null) {
							$errors["details[$i].phrase_detail_data"] = $error;
							continue;
						}
					}
					$details[] = ['phrase_detail_function' => $function, 'phrase_detail_data' => $data];
				}
			}
		}

		$this->stop_on_errors($errors);
		return [$input, $details];
	}

}

?>
