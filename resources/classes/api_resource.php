<?php

/**
 * Base class for an API resource. Override the methods the resource supports;
 * each one must end by calling an api_response method.
 */
abstract class api_resource {

	protected $database;
	protected $settings;
	protected $request;
	protected $context;
	protected $domain_uuid;
	protected $domain_name;
	protected $user_uuid;

	public function __construct(database $database, settings $settings, array $context, api_request $request) {
		$this->database = $database;
		$this->settings = $settings;
		$this->request = $request;
		$this->context = $context;
		$this->domain_uuid = $context['domain_uuid'];
		$this->domain_name = $context['domain_name'];
		$this->user_uuid = $context['user_uuid'];
	}

	public function index(): void { $this->not_allowed(); }
	public function show(string $id): void { $this->not_allowed(); }
	public function create(): void { $this->not_allowed(); }
	public function update(string $id): void { $this->not_allowed(); }
	public function delete(string $id): void { $this->not_allowed(); }

	/**
	 * GET and POST /v1/<resource>/<uuid>/<name>, for something under a record
	 * such as its audio file. $name is lower case letters, digits and _.
	 */
	public function member_get(string $id, string $name): void { $this->no_member(); }
	public function member_post(string $id, string $name): void { $this->no_member(); }

	private function no_member(): void {
		throw new api_exception(404, 'not_found', 'Resource not found.');
	}

	private function not_allowed(): void {
		throw new api_exception(405, 'method_not_allowed', 'Method not allowed.');
	}

	/**
	 * Stop with 403 unless the user has the permission.
	 */
	protected function require_permission(string $name): void {
		if (!permission_exists($name)) {
			throw new api_exception(403, 'forbidden', "This user does not have the '$name' permission.");
		}
	}

	/**
	 * Save through database::save() so permissions are enforced and the change
	 * is recorded in Database Transactions, the same as a change in the GUI.
	 */
	protected function save(array $array, string $app_name, string $app_uuid): void {
		$this->database->app_name = $app_name;
		$this->database->app_uuid = $app_uuid;
		$result = $this->database->save($array);
		$code = is_array($result) ? (string)($result['code'] ?? '') : '';
		if ($code === '200') {
			return;
		}

		//not saved: report the first failure
		$details = is_array($result) ? ($result['details'] ?? []) : [];
		foreach ($details as $row) {
			if (($row['code'] ?? '200') === '403') {
				throw new api_exception(403, 'forbidden', 'This user is not allowed to make this change.');
			}
		}
		error_log('api: save failed: ' . json_encode($details, JSON_PARTIAL_OUTPUT_ON_ERROR));
		throw new api_exception(500, 'save_failed', 'The change could not be saved.');
	}

	/**
	 * Get another resource class for the same request, to reuse its logic.
	 */
	protected function resource(string $class): api_resource {
		return new $class($this->database, $this->settings, $this->context, $this->request);
	}

	/**
	 * Convert request fields to the values database::save() expects.
	 *
	 * @param array $body   Field name => value from the request
	 * @param array $fields Field name => [type, permission needed to set it or null].
	 *                      Types: string, boolean, integer
	 * @param array $ignore Read-only field names that are accepted and skipped,
	 *                      so a fetched record can be sent back
	 * @param array $errors Receives field name => message for each invalid field
	 *
	 * @return array Field name => value
	 */
	protected function convert(array $body, array $fields, array $ignore, array &$errors): array {
		$input = [];
		foreach ($body as $name => $value) {
			if (in_array($name, $ignore, true)) {
				continue;
			}
			if (!isset($fields[$name])) {
				$errors[$name] = 'Unknown field.';
				continue;
			}
			[$type, $permission] = $fields[$name];
			if ($permission !== null && !permission_exists($permission)) {
				throw new api_exception(403, 'forbidden', "Setting '$name' requires the '$permission' permission.");
			}
			if ($value === null) {
				$input[$name] = '';
			}
			elseif ($type === 'boolean') {
				if (!is_bool($value)) {
					$errors[$name] = 'Must be true or false.';
					continue;
				}
				$input[$name] = $value ? 'true' : 'false';
			}
			elseif ($type === 'integer') {
				if (!is_int($value) && !(is_string($value) && preg_match('/^\d{1,9}$/', $value))) {
					$errors[$name] = 'Must be a whole number.';
					continue;
				}
				$input[$name] = (string)$value;
			}
			else {
				if (!is_string($value) && !is_int($value)) {
					$errors[$name] = 'Must be a string.';
					continue;
				}
				$value = trim((string)$value);
				if (strlen($value) > 255 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
					$errors[$name] = 'Must be at most 255 characters with no control characters.';
					continue;
				}
				$input[$name] = $value;
			}
		}
		return $input;
	}

	/**
	 * Stop with 422 when there are field errors.
	 */
	protected function stop_on_errors(array $errors): void {
		if (!empty($errors)) {
			throw new api_exception(422, 'validation_failed', 'One or more fields are invalid.', $errors);
		}
	}

	/**
	 * Delete through database::delete(), with temporary permissions for the
	 * related tables, the same way the FusionPBX classes do.
	 */
	protected function delete_rows(array $array, array $temporary, string $app_name, string $app_uuid): void {
		$permissions = permissions::new();
		foreach ($temporary as $name) {
			$permissions->add($name, 'temp');
		}
		$this->database->app_name = $app_name;
		$this->database->app_uuid = $app_uuid;
		$this->database->delete($array);
		foreach ($temporary as $name) {
			$permissions->delete($name, 'temp');
		}
	}

	/**
	 * Write the provisioning files for devices. Does nothing unless the
	 * provision path setting is in use.
	 */
	protected function write_provision(array $device_uuids): void {
		if (empty($this->settings->get('provision', 'path', '')) || !is_dir(dirname(__DIR__, 4) . '/app/provision')) {
			return;
		}
		foreach (array_unique($device_uuids) as $device_uuid) {
			$provision = new provision(['settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
			$provision->device_uuid = $device_uuid;
			$provision->write();
		}
	}

	/**
	 * Escape a value for an attribute of dialplan xml. Like xml::sanitize()
	 * it removes ${variables}, and it also escapes quotes, which
	 * xml::sanitize() leaves in.
	 */
	protected function xml_attribute($value): string {
		$value = preg_replace('/\$\{[^}]+\}/', '', (string)$value);
		return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
	}

	/**
	 * Check an uploaded audio file and return it, or stop with an error.
	 *
	 * @param string $part       The name of the multipart form part
	 * @param array  $extensions Allowed file extensions, lower case
	 * @param bool   $required   Stop with 422 when the part was not sent
	 *
	 * @return array|null name (base name with only safe characters), tmp_name, size, extension
	 */
	protected function uploaded_audio(string $part, array $extensions = ['wav', 'mp3', 'ogg'], bool $required = true): ?array {
		$file = $this->request->file($part);
		if ($file === null) {
			if ($required) {
				throw new api_exception(422, 'validation_failed', "Send the audio file as multipart/form-data in a part named '$part'.");
			}
			return null;
		}
		if (!in_array($file['extension'], $extensions, true)) {
			throw new api_exception(422, 'validation_failed', 'The file must be one of: ' . implode(', ', $extensions) . '.');
		}
		if ($file['size'] < 1) {
			throw new api_exception(422, 'validation_failed', 'The file is empty.');
		}
		//keep letters, digits, space, dot, dash and underscore; the name must not start with a dot
		$name = preg_replace('/[^A-Za-z0-9._ -]/', '_', $file['name']);
		$name = ltrim($name, '. ');
		if ($name === '' || strlen($name) > 200) {
			throw new api_exception(422, 'validation_failed', 'The file name is not usable.');
		}
		$file['name'] = $name;
		return $file;
	}

	/**
	 * Stop with 404 unless the file is inside the directory. Use before
	 * sending or deleting a file whose path comes from the database.
	 *
	 * @return string The real path of the file
	 */
	protected function file_within(string $path, string $directory): string {
		$real_directory = realpath($directory);
		$real_path = realpath($path);
		if ($real_directory === false || $real_path === false || !is_file($real_path) || strpos($real_path, $real_directory . DIRECTORY_SEPARATOR) !== 0) {
			throw new api_exception(404, 'not_found', 'File not found.');
		}
		return $real_path;
	}

}

?>
