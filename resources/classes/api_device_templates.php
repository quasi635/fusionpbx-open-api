<?php

/**
 * /v1/device_templates
 *
 * The provisioning templates a device can use: the values accepted in the
 * "device_template" field of api_devices.
 *
 *   GET /v1/device_templates?vendor=yealink
 *
 * Follows the template list of app/devices/device_edit.php: the model
 * directories of each enabled vendor (v_device_vendors) in the template
 * directory of device::get_template_dir(), which is the domain's own
 * directory when it has one.
 *
 * Read only, and a template has no UUID, so there is only the list. The
 * files of a template are not returned.
 */
class api_device_templates extends api_resource {

	/**
	 * GET /v1/device_templates?limit=50&offset=0&vendor=&search=
	 */
	public function index(): void {
		$this->require_permission('device_view');
		$this->require_permission('device_template');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);
		$vendor = $this->request->query['vendor'] ?? '';
		$vendor = is_string($vendor) ? strtolower(trim($vendor)) : '';
		$search = $this->request->query['search'] ?? '';
		$search = is_string($search) ? strtolower(trim($search)) : '';

		$rows = [];
		foreach ($this->templates() as $row) {
			if ($vendor !== '' && $row['vendor'] !== $vendor) {
				continue;
			}
			if ($search !== '' && strpos(strtolower($row['device_template']), $search) === false) {
				continue;
			}
			$rows[] = $row;
		}

		api_response::collection(array_slice($rows, $offset, $limit), count($rows), $limit, $offset);
	}

	/**
	 * Every template of the enabled vendors, by vendor and model.
	 */
	private function templates(): array {
		$device = new device(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
		$template_dir = $device->get_template_dir();
		if (!is_string($template_dir) || !is_dir($template_dir)) {
			return [];
		}

		$sql = "select name from v_device_vendors where enabled = 'true' order by name asc ";
		$vendors = $this->database->select($sql, null, 'all');

		$rows = [];
		foreach (is_array($vendors) ? $vendors : [] as $vendor) {
			//only names api_devices accepts in device_template
			$name = (string)$vendor['name'];
			if (!preg_match('/^[a-z0-9_-]+$/', $name) || !is_dir($template_dir . '/' . $name)) {
				continue;
			}
			foreach (scandir($template_dir . '/' . $name) ?: [] as $model) {
				if ($model[0] === '.' || !preg_match('/^[A-Za-z0-9_.-]+$/', $model) || !is_dir($template_dir . '/' . $name . '/' . $model)) {
					continue;
				}
				$rows[] = ['device_template' => $name . '/' . $model, 'vendor' => $name, 'model' => $model];
			}
		}
		return $rows;
	}

}

?>
