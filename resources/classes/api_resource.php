<?php

/**
 * Base class for an API resource. Override the methods the resource supports;
 * each one must end by calling an api_response method.
 */
abstract class api_resource {

	protected $database;
	protected $settings;
	protected $request;
	protected $domain_uuid;
	protected $domain_name;
	protected $user_uuid;

	public function __construct(database $database, settings $settings, array $context, api_request $request) {
		$this->database = $database;
		$this->settings = $settings;
		$this->request = $request;
		$this->domain_uuid = $context['domain_uuid'];
		$this->domain_name = $context['domain_name'];
		$this->user_uuid = $context['user_uuid'];
	}

	public function index(): void { $this->not_allowed(); }
	public function show(string $id): void { $this->not_allowed(); }
	public function create(): void { $this->not_allowed(); }
	public function update(string $id): void { $this->not_allowed(); }
	public function delete(string $id): void { $this->not_allowed(); }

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

}

?>
