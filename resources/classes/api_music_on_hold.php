<?php

/**
 * /v1/music_on_hold
 *
 * Music on hold is kept in categories. A category is one row in
 * v_music_on_hold per sample rate, and each row points at a directory of
 * audio files that FreeSWITCH (mod_local_stream) plays in turn. A record of
 * this resource is one such row with the files in its directory.
 *
 *   POST /v1/music_on_hold                      multipart: file, data={"music_on_hold_name": "jazz", "music_on_hold_rate": 48000}
 *   POST /v1/music_on_hold/<uuid>/file          multipart: file, adds a file
 *   GET  /v1/music_on_hold/<uuid>/file?name=    one audio file
 *   POST /v1/music_on_hold/<uuid>/delete_file   {"name": "song.wav"}
 *
 * Follows app/music_on_hold/music_on_hold.php (list, upload, download),
 * music_on_hold_edit.php (settings) and switch_music_on_hold::delete().
 * After an upload or a change of settings the cached local_stream
 * configuration is cleared and the stream is started and reloaded over the
 * event socket, as the GUI does; after a delete only the cache is cleared,
 * as the GUI does.
 *
 * Rows of the current domain and the global rows (no domain) are listed.
 * Global rows can only be changed with the music_on_hold_global permission.
 * A new category always belongs to the current domain.
 *
 * Left out: changing the name, rate, path or domain of a row (the edit page
 * allows it but does not move the directory), a free text chime list, rows
 * of other domains (music_on_hold_all), and rows whose directory is outside
 * the music directory of their domain, which are listed without files and
 * cannot be changed.
 */
class api_music_on_hold extends api_resource {

	const app_name = 'music_on_hold';
	const app_uuid = '1dafe0f8-c08a-289b-0312-15baf4f20f81';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'music_on_hold_shuffle' => ['boolean', null],
		'music_on_hold_channels' => ['integer', null],
		'music_on_hold_interval' => ['integer', null],
		'music_on_hold_timer_name' => ['string', null],
		'music_on_hold_chime_list' => ['string', null],
		'music_on_hold_chime_freq' => ['integer', null],
		'music_on_hold_chime_max' => ['integer', null],
	];

	const read_only = ['music_on_hold_uuid', 'domain_uuid', 'global', 'music_on_hold_name', 'music_on_hold_rate', 'music_on_hold_path', 'stream', 'directory_exists', 'files', 'insert_date', 'update_date'];

	/**
	 * Audio types the GUI accepts and lists for music on hold
	 */
	const extensions = ['wav', 'mp3', 'ogg'];

	const rates = ['8000', '16000', '32000', '48000'];

	/**
	 * A file name the API will create: letters, digits, dot, dash and
	 * underscore, starting with a letter or digit, with an audio extension.
	 */
	const filename_pattern = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.(wav|mp3|ogg)$/';

	/** @var array|null directory names under the music directory that belong to a domain */
	private $domain_directories;

	/**
	 * GET /v1/music_on_hold?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('music_on_hold_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where (domain_uuid = :domain_uuid or domain_uuid is null) ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and lower(music_on_hold_name) like :search ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_music_on_hold " . $where, $parameters, 'column');
		$sql = "select * from v_music_on_hold " . $where;
		$sql .= "order by domain_uuid desc, music_on_hold_name asc, music_on_hold_rate asc, music_on_hold_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');

		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as $index => $row) {
			$rows[$index] = $this->present($row);
		}
		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/music_on_hold/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('music_on_hold_view');
		api_response::data($this->present($this->find($id)));
	}

	/**
	 * POST /v1/music_on_hold
	 * Makes a category and rate in the current domain from its first file,
	 * as an upload with a new category name does in the GUI.
	 */
	public function create(): void {
		$this->require_permission('music_on_hold_add');
		$file = $this->uploaded_audio('file', self::extensions);

		//the name and the rate
		$errors = [];
		$body = $this->request->body;
		$name = $body['music_on_hold_name'] ?? null;
		$rate = $body['music_on_hold_rate'] ?? '';
		foreach (array_diff(array_keys($body), ['music_on_hold_name', 'music_on_hold_rate']) as $unknown) {
			$errors[$unknown] = 'Unknown field. A new category takes music_on_hold_name and music_on_hold_rate; change its settings after it is made.';
		}
		if (!is_string($name) || trim($name) === '') {
			$errors['music_on_hold_name'] = 'Required.';
		}
		else {
			//the GUI replaces spaces with underscores
			$name = str_replace(' ', '_', trim($name));
			if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $name)) {
				$errors['music_on_hold_name'] = 'Use letters, digits, dash and underscore, starting with a letter or digit, at most 64 characters.';
			}
		}
		if (is_int($rate)) {
			$rate = (string)$rate;
		}
		if ($rate === null) {
			$rate = '';
		}
		if (!is_string($rate) || ($rate !== '' && !in_array($rate, self::rates, true))) {
			$errors['music_on_hold_rate'] = 'Must be 8000, 16000, 32000, 48000 or null for the default.';
		}
		$this->stop_on_errors($errors);
		$filename = $this->new_filename($file);

		//the directory: <sounds>/music/<domain name>/<name>/<rate>, 48000 for the default rate
		$sounds = $this->sounds();
		if ($sounds === null || !$this->valid_domain_name()) {
			throw new api_exception(409, 'unsupported', 'The music directory of this domain cannot be used through the API.');
		}
		$stream_path = $sounds . '/music/' . $this->domain_name . '/' . $name . '/' . ($rate !== '' ? $rate : '48000');
		$stream_path = str_replace('.loc', '._loc', $stream_path); // 14.03.22 freeswitch bug, as the GUI

		//the GUI adds the file to the row that already has this path; the API has a separate request for that
		$sql = "select music_on_hold_uuid, music_on_hold_name, music_on_hold_rate, music_on_hold_path, domain_uuid from v_music_on_hold ";
		$sql .= "where (domain_uuid = :domain_uuid or domain_uuid is null) ";
		$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid], 'all');
		foreach (is_array($rows) ? $rows : [] as $row) {
			$same_path = rtrim($this->resolve((string)$row['music_on_hold_path']), '/') === $stream_path;
			$same_name = !empty($row['domain_uuid']) && strtolower((string)$row['music_on_hold_name']) === strtolower($name) && (string)$row['music_on_hold_rate'] === $rate;
			if ($same_path || $same_name) {
				throw new api_exception(409, 'conflict', 'This category and rate already exists. Add the file with POST /v1/music_on_hold/' . $row['music_on_hold_uuid'] . '/file.');
			}
		}

		//make the directory
		$directory = $this->confine($stream_path, false);
		if ($directory === null) {
			throw new api_exception(409, 'unsupported', 'The music directory of this domain cannot be used through the API.');
		}
		$directory = $this->make_directory($directory, $stream_path);
		$target = $directory . '/' . $filename;
		if (file_exists($target) || is_link($target)) {
			throw new api_exception(409, 'conflict', "A file named '$filename' already exists in the directory of this category.");
		}

		//add the row, with the values the GUI gives a new category
		$music_on_hold_uuid = uuid();
		$record = [
			'music_on_hold_uuid' => $music_on_hold_uuid,
			'domain_uuid' => $this->domain_uuid,
			'music_on_hold_name' => $name,
			'music_on_hold_path' => $stream_path,
			'music_on_hold_rate' => $rate !== '' ? $rate : null,
			'music_on_hold_shuffle' => 'false',
			'music_on_hold_channels' => 1,
			'music_on_hold_interval' => 20,
			'music_on_hold_timer_name' => 'soft',
			'music_on_hold_chime_list' => null,
			'music_on_hold_chime_freq' => null,
			'music_on_hold_chime_max' => null,
		];
		$permissions = permissions::new();
		$permissions->add('music_on_hold_add', 'temp');
		try {
			$this->save(['music_on_hold' => [$record]], self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete('music_on_hold_add', 'temp');
		}

		//store the file
		$stored = $this->store($file, $target);
		$row = $this->find($music_on_hold_uuid);
		$this->reload($row);
		if (!$stored) {
			throw new api_exception(500, 'upload_failed', 'The category was made but the file could not be stored. Add it with POST /v1/music_on_hold/' . $music_on_hold_uuid . '/file.');
		}
		api_response::data($this->present($row), 201);
	}

	/**
	 * PUT or PATCH /v1/music_on_hold/<uuid>
	 * Changes the settings of a category and rate.
	 */
	public function update(string $id): void {
		$this->require_permission('music_on_hold_edit');
		$before = $this->find($id);
		if (empty($before['domain_uuid'])) {
			//the edit page keeps a row global only for a user with music_on_hold_domain
			$this->require_permission('music_on_hold_global');
			$this->require_permission('music_on_hold_domain');
		}

		$errors = [];
		$input = $this->convert($this->request->body, self::fields, self::read_only, $errors);
		if (array_key_exists('music_on_hold_shuffle', $input) && $input['music_on_hold_shuffle'] === '') {
			$errors['music_on_hold_shuffle'] = 'Must be true or false.';
		}
		if (isset($input['music_on_hold_channels']) && !in_array($input['music_on_hold_channels'], ['1', '2'], true)) {
			$errors['music_on_hold_channels'] = 'Must be 1 (mono) or 2 (stereo).';
		}
		if (isset($input['music_on_hold_interval']) && $input['music_on_hold_interval'] !== '' && ((int)$input['music_on_hold_interval'] < 10 || (int)$input['music_on_hold_interval'] > 120)) {
			$errors['music_on_hold_interval'] = 'Must be between 10 and 120 (milliseconds).';
		}
		if (isset($input['music_on_hold_timer_name']) && $input['music_on_hold_timer_name'] !== '' && !preg_match('/^[a-z0-9_]{1,32}$/', $input['music_on_hold_timer_name'])) {
			$errors['music_on_hold_timer_name'] = "Must be a timer name such as 'soft'.";
		}
		foreach (['music_on_hold_chime_freq', 'music_on_hold_chime_max'] as $name) {
			if (isset($input[$name]) && $input[$name] !== '' && ((int)$input[$name] < 1 || (int)$input[$name] > 86400)) {
				$errors[$name] = 'Must be between 1 and 86400 (seconds).';
			}
		}
		if (isset($input['music_on_hold_chime_list']) && $input['music_on_hold_chime_list'] !== '' && !isset($errors['music_on_hold_chime_list'])
			&& !$this->valid_chime($input['music_on_hold_chime_list'])) {
			$errors['music_on_hold_chime_list'] = "Must be the file name of a recording of this domain, 'phrase:<uuid>' of a phrase of this domain, or a sound file such as 'ivr/ivr-please_hold.wav'.";
		}
		$this->stop_on_errors($errors);
		if (empty($input)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$record = $input;
		$record['music_on_hold_uuid'] = $id;
		if (!empty($before['domain_uuid'])) {
			$record['domain_uuid'] = $this->domain_uuid;
		}
		$this->save(['music_on_hold' => [$record]], self::app_name, self::app_uuid);

		$row = $this->find($id);
		$this->reload($row);
		api_response::data($this->present($row));
	}

	/**
	 * DELETE /v1/music_on_hold/<uuid>
	 * Removes the row, the audio files in its directory and the directory,
	 * as the GUI does when a category and rate is selected with all its
	 * files and deleted.
	 */
	public function delete(string $id): void {
		$this->require_permission('music_on_hold_delete');
		$row = $this->find($id);
		if (empty($row['domain_uuid'])) {
			$this->require_permission('music_on_hold_global');
		}
		$directory = $this->directory($row);

		//the directory is left alone when another row uses it
		$shared = false;
		$others = $this->database->select("select music_on_hold_uuid, music_on_hold_path from v_music_on_hold where music_on_hold_uuid <> :music_on_hold_uuid ", ['music_on_hold_uuid' => $id], 'all');
		foreach (is_array($others) ? $others : [] as $other) {
			$other_path = rtrim($this->resolve((string)$other['music_on_hold_path']), '/');
			if ($other_path === rtrim($this->resolve((string)$row['music_on_hold_path']), '/') || ($directory !== null && @realpath($other_path) === $directory)) {
				$shared = true;
			}
		}

		//delete the row
		$record = ['music_on_hold_uuid' => $id];
		if (!empty($row['domain_uuid'])) {
			$record['domain_uuid'] = $this->domain_uuid;
		}
		$this->delete_rows(['music_on_hold' => [$record]], [], self::app_name, self::app_uuid);
		$sql = "select count(*) from v_music_on_hold where music_on_hold_uuid = :music_on_hold_uuid ";
		if ((int)$this->database->select($sql, ['music_on_hold_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The music on hold could not be deleted.');
		}

		//delete the audio files, the rate directory, and the category directory when it is empty
		if ($directory !== null && is_dir($directory) && !$shared) {
			foreach ($this->files($directory) as $file) {
				try {
					@unlink($this->file_within($directory . '/' . $file['name'], $directory));
				}
				catch (api_exception $exception) {
					//not a file in the directory: leave it
				}
			}
			@rmdir($directory);
			$parent = dirname($directory);
			$contents = @scandir($parent);
			if (is_array($contents) && count($contents) == 2 && $this->confine($parent, empty($row['domain_uuid'])) === $parent) {
				@rmdir($parent);
			}
		}

		//clear the cache
		$cache = new cache($this->settings);
		$cache->delete('configuration:local_stream.conf');
		api_response::send(204);
	}

	/**
	 * GET /v1/music_on_hold/<uuid>/file?name=<file name>
	 */
	public function member_get(string $id, string $name): void {
		if ($name !== 'file') {
			throw new api_exception(404, 'not_found', 'Resource not found.');
		}
		$this->require_permission('music_on_hold_view');
		$row = $this->find($id);
		[$directory, $filename] = $this->listed_file($row, $this->request->query['name'] ?? null);
		$content_type = api_response::audio_type(pathinfo($filename, PATHINFO_EXTENSION));
		if ($content_type === null) {
			throw new api_exception(404, 'not_found', 'File not found.');
		}
		api_response::file($this->file_within($directory . '/' . $filename, $directory), $content_type, $filename);
	}

	/**
	 * POST /v1/music_on_hold/<uuid>/file          adds an uploaded file
	 * POST /v1/music_on_hold/<uuid>/delete_file   {"name": "song.wav"} deletes one file
	 */
	public function member_post(string $id, string $name): void {
		if ($name === 'file') {
			$this->add_file($id);
		}
		if ($name === 'delete_file') {
			$this->delete_file($id);
		}
		throw new api_exception(404, 'not_found', 'Resource not found.');
	}

	/**
	 * Add an uploaded file to the directory of a category and rate, as an
	 * upload to an existing category does in the GUI.
	 */
	private function add_file(string $id): void {
		$this->require_permission('music_on_hold_add');
		$row = $this->find($id);
		if (empty($row['domain_uuid'])) {
			$this->require_permission('music_on_hold_global');
		}
		$file = $this->uploaded_audio('file', self::extensions);
		if (!empty($this->request->body)) {
			throw new api_exception(422, 'validation_failed', 'This request takes only the file.');
		}
		$filename = $this->new_filename($file);

		$path = rtrim($this->resolve((string)$row['music_on_hold_path']), '/');
		$directory = $this->confine($path, empty($row['domain_uuid']));
		if ($directory === null) {
			throw new api_exception(409, 'unsupported', 'The directory of this music on hold is outside the music directory of its domain. Manage it in the GUI.');
		}
		$directory = $this->make_directory($directory, $path);
		$target = $directory . '/' . $filename;
		if (file_exists($target) || is_link($target)) {
			throw new api_exception(409, 'conflict', "A file named '$filename' already exists. Delete it first to replace it.");
		}
		if (!$this->store($file, $target)) {
			throw new api_exception(500, 'upload_failed', 'The file could not be stored.');
		}
		$this->reload($row);
		api_response::data($this->present($row), 201);
	}

	/**
	 * Delete one file from the directory of a category and rate.
	 */
	private function delete_file(string $id): void {
		$this->require_permission('music_on_hold_delete');
		$row = $this->find($id);
		if (empty($row['domain_uuid'])) {
			$this->require_permission('music_on_hold_global');
		}
		$body = $this->request->body;
		if (array_keys($body) !== ['name']) {
			throw new api_exception(422, 'validation_failed', 'Send the name of the file, for example {"name": "song.wav"}.');
		}
		[$directory, $filename] = $this->listed_file($row, $body['name']);
		if (!@unlink($this->file_within($directory . '/' . $filename, $directory))) {
			throw new api_exception(500, 'delete_failed', 'The file could not be deleted.');
		}

		//clear the cache
		$cache = new cache($this->settings);
		$cache->delete('configuration:local_stream.conf');
		api_response::data($this->present($row));
	}

	/**
	 * Clear the cached configuration and make mod_local_stream load the
	 * stream, as the GUI does after an upload and after an edit.
	 */
	private function reload(array $row): void {
		//clear the cache
		$cache = new cache($this->settings);
		$cache->delete('configuration:local_stream.conf');

		//the stream name the GUI uses: the domain name and the category name
		$stream_name = (!empty($row['domain_uuid']) ? $this->domain_name . '/' : '') . $row['music_on_hold_name'];
		if (!preg_match('#^[A-Za-z0-9._/-]{1,200}$#', $stream_name)) {
			error_log('api: music on hold stream name is not safe for an event socket command; not reloaded');
			return;
		}

		//reload local stream
		$event_socket = event_socket::create();
		if (!$event_socket->is_connected()) {
			error_log('api: event socket not connected; music on hold is loaded when mod_local_stream next reloads');
			return;
		}
		event_socket::api('local_stream start ' . escapeshellarg($stream_name));
		event_socket::api('local_stream reload ' . escapeshellarg($stream_name));
	}

	/**
	 * Copy an uploaded file into place and remove the temporary file, as
	 * the GUI does.
	 */
	private function store(array $file, string $target): bool {
		if (file_exists($target) || is_link($target) || !is_dir(dirname($target))) {
			return false;
		}
		if (!@copy($file['tmp_name'], $target)) {
			return false;
		}
		@unlink($file['tmp_name']);
		return true;
	}

	/**
	 * The name an uploaded file gets: the GUI replaces spaces with dashes.
	 */
	private function new_filename(array $file): string {
		$filename = str_replace(' ', '-', pathinfo($file['name'], PATHINFO_FILENAME)) . '.' . $file['extension'];
		if (preg_match(self::filename_pattern, $filename) !== 1 || strpos($filename, '..') !== false) {
			throw new api_exception(422, 'validation_failed', 'The file name is not usable. Use letters, digits, dot, dash and underscore, starting with a letter or digit.');
		}
		return $filename;
	}

	/**
	 * Make a confined directory when it does not exist, as the GUI does,
	 * and return its real path.
	 *
	 * @param string $directory The path confine() returned
	 * @param string $path      The path as stored in the row
	 */
	private function make_directory(string $directory, string $path): string {
		if (!is_dir($directory)) {
			if (file_exists($directory) || is_link($directory) || !@mkdir($directory, 0770, true)) {
				throw new api_exception(500, 'upload_failed', 'The music directory could not be made. Check that the web server can write to the sounds directory.');
			}

			// 14.03.22 freeswitch bug - shouldn't be needed with freeswitch 1.10.8, as the GUI
			if (preg_match('|^(/usr/share/freeswitch/sounds/music/(.*?\._loc.*?))/|', $path, $matches)) {
				$link = str_replace('._loc', '.loc', $matches[1]);
				if (!file_exists($link) && !is_link($link) && preg_match('/^[A-Za-z0-9._-]+$/', $matches[2])) {
					@symlink($matches[2], $link);
				}
			}
		}
		$real = realpath($directory);
		if ($real === false || $real !== $directory || !is_dir($real) || !is_writable($real)) {
			throw new api_exception(500, 'upload_failed', 'The music directory cannot be written to.');
		}
		return $real;
	}

	/**
	 * The sounds directory of the switch, or null when it is not set.
	 */
	private function sounds(): ?string {
		$sounds = rtrim((string)$this->settings->get('switch', 'sounds', ''), '/');
		return ($sounds === '' || $sounds[0] !== '/') ? null : $sounds;
	}

	/**
	 * A path from a row with the sounds directory filled in.
	 */
	private function resolve(string $path): string {
		return str_replace('$${sounds_dir}', (string)$this->sounds(), $path);
	}

	private function valid_domain_name(): bool {
		$name = (string)$this->domain_name;
		return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) === 1 && strpos($name, '..') === false;
	}

	/**
	 * Whether a directory directly under the music directory may hold the
	 * music of a row: the current domain's own directory for a row of the
	 * domain, and any directory that does not belong to a domain for a
	 * global row.
	 */
	private function allowed_top(string $segment, bool $global): bool {
		if (!$global) {
			return $this->valid_domain_name() && in_array($segment, [$this->domain_name, str_replace('.loc', '._loc', $this->domain_name)], true);
		}
		if ($this->domain_directories === null) {
			$this->domain_directories = [];
			$rows = $this->database->select("select domain_name from v_domains ", null, 'all');
			foreach (is_array($rows) ? $rows : [] as $row) {
				$this->domain_directories[] = strtolower((string)$row['domain_name']);
				$this->domain_directories[] = strtolower(str_replace('.loc', '._loc', (string)$row['domain_name']));
			}
		}
		return !in_array(strtolower($segment), $this->domain_directories, true);
	}

	/**
	 * Confine a directory path to the part of the music directory that
	 * belongs to the current domain, or to the global part.
	 *
	 * @param string $path   An absolute path; the directory may not exist yet
	 * @param bool   $global True for the directory of a global row
	 *
	 * @return string|null The path with every existing part resolved, or null
	 *                     when it is not inside the allowed directory
	 */
	private function confine(string $path, bool $global): ?string {
		$sounds = $this->sounds();
		$music = $sounds === null ? false : realpath($sounds . '/music');
		if ($music === false || !is_dir($music)) {
			return null;
		}

		//the part below the music directory
		$relative = null;
		foreach ([$sounds . '/music', $music] as $prefix) {
			if (strpos($path, $prefix . '/') === 0) {
				$relative = rtrim(substr($path, strlen($prefix) + 1), '/');
				break;
			}
		}
		if ($relative === null || $relative === '') {
			return null;
		}
		$segments = explode('/', $relative);
		foreach ($segments as $segment) {
			if ($segment === '' || $segment === '.' || $segment === '..' || preg_match('/[\x00-\x1f\x7f\\\\]/', $segment)) {
				return null;
			}
		}
		if (!$this->allowed_top($segments[0], $global) || (!$global && count($segments) < 2)) {
			return null;
		}
		$candidate = $music . '/' . implode('/', $segments);

		//resolve the part that exists; it must still be inside after links are followed
		$existing = $candidate;
		while (!file_exists($existing) && strlen($existing) > strlen($music)) {
			$existing = dirname($existing);
		}
		$real = realpath($existing);
		if ($real === false || !is_dir($real)) {
			return null;
		}
		if ($real !== $music) {
			if (strpos($real, $music . '/') !== 0) {
				return null;
			}
			$real_segments = explode('/', substr($real, strlen($music) + 1));
			if (!$this->allowed_top($real_segments[0], $global)) {
				return null;
			}
		}
		$resolved = $real . substr($candidate, strlen($existing));
		if (!$global && substr_count(substr($resolved, strlen($music) + 1), '/') < 1) {
			return null;
		}
		return $resolved;
	}

	/**
	 * The real path of the directory of a row, or null when it does not
	 * exist or is outside the music directory of the row's domain.
	 */
	private function directory(array $row): ?string {
		$directory = $this->confine(rtrim($this->resolve((string)$row['music_on_hold_path']), '/'), empty($row['domain_uuid']));
		return ($directory !== null && is_dir($directory)) ? $directory : null;
	}

	/**
	 * The audio files in a directory, as the GUI lists them.
	 */
	private function files(string $directory): array {
		$files = [];
		$names = @scandir($directory);
		foreach (is_array($names) ? $names : [] as $name) {
			$path = $directory . '/' . $name;
			if ($name[0] === '.' || !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::extensions, true) || is_link($path) || !is_file($path)) {
				continue;
			}
			$files[] = [
				'name' => $name,
				'size' => (int)filesize($path),
				'modified' => gmdate('Y-m-d H:i:s', (int)filemtime($path)) . '+00',
			];
		}
		return $files;
	}

	/**
	 * Find a file a client named in the directory of a row. The name must
	 * be exactly one of the listed files.
	 *
	 * @return array The real directory and the file name
	 */
	private function listed_file(array $row, $name): array {
		if (!is_string($name) || $name === '') {
			throw new api_exception(422, 'validation_failed', "Give the file name in 'name'.");
		}
		$directory = $this->directory($row);
		if ($directory !== null && basename($name) === $name && strpos($name, '..') === false) {
			foreach ($this->files($directory) as $file) {
				if ($file['name'] === $name) {
					return [$directory, $name];
				}
			}
		}
		throw new api_exception(404, 'not_found', 'File not found.');
	}

	/**
	 * A chime the edit page offers: a recording or a phrase of the domain,
	 * or one of the switch's sound files.
	 */
	private function valid_chime(string $value): bool {
		if (preg_match('/^phrase:([0-9a-fA-F-]{36})$/', $value, $matches) && is_uuid($matches[1])) {
			$sql = "select count(*) from v_phrases where domain_uuid = :domain_uuid and phrase_uuid = :phrase_uuid ";
			return (int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'phrase_uuid' => $matches[1]], 'column') > 0;
		}
		if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]{0,200}$#', $value) || strpos($value, '..') !== false) {
			return false;
		}
		$sql = "select count(*) from v_recordings where domain_uuid = :domain_uuid and recording_filename = :recording_filename ";
		if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'recording_filename' => $value], 'column') > 0) {
			return true;
		}
		$file = new file(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'user_uuid' => $this->user_uuid]);
		return in_array($value, $file->sounds(), true);
	}

	/**
	 * A row as the API returns it, with the files in its directory.
	 */
	private function present(array $row): array {
		$global = empty($row['domain_uuid']);
		$directory = $this->directory($row);
		$record = [
			'music_on_hold_uuid' => $row['music_on_hold_uuid'],
			'domain_uuid' => $row['domain_uuid'],
			'global' => $global,
			'music_on_hold_name' => $row['music_on_hold_name'],
			'music_on_hold_rate' => $row['music_on_hold_rate'],
			'stream' => 'local_stream://' . ($global ? '' : $this->domain_name . '/') . $row['music_on_hold_name'],
			'music_on_hold_shuffle' => $row['music_on_hold_shuffle'] === null || $row['music_on_hold_shuffle'] === '' ? null : $row['music_on_hold_shuffle'] === 'true',
			'music_on_hold_channels' => $row['music_on_hold_channels'],
			'music_on_hold_interval' => $row['music_on_hold_interval'],
			'music_on_hold_timer_name' => $row['music_on_hold_timer_name'],
			'music_on_hold_chime_list' => $row['music_on_hold_chime_list'],
			'music_on_hold_chime_freq' => $row['music_on_hold_chime_freq'],
			'music_on_hold_chime_max' => $row['music_on_hold_chime_max'],
			'directory_exists' => $directory !== null,
			'files' => $directory !== null ? $this->files($directory) : [],
			'insert_date' => $row['insert_date'],
			'update_date' => $row['update_date'],
		];
		//the GUI shows the path only with this permission
		if (permission_exists('music_on_hold_path')) {
			$record['music_on_hold_path'] = $row['music_on_hold_path'];
		}
		return $record;
	}

	/**
	 * A row of the current domain or a global row.
	 */
	private function find(string $id): array {
		$sql = "select * from v_music_on_hold ";
		$sql .= "where (domain_uuid = :domain_uuid or domain_uuid is null) and music_on_hold_uuid = :music_on_hold_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'music_on_hold_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Music on hold not found.');
		}
		return $row;
	}

}

?>
