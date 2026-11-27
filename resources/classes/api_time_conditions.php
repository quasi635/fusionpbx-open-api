<?php

/**
 * /v1/time_conditions
 *
 * A time condition is an extension number that sends a call one way during
 * given hours or days and another way otherwise.
 *
 *   POST /v1/time_conditions
 *   {"name": "Business Hours", "extension": "7000",
 *    "rules": [{"conditions": [{"variable": "wday", "start": "2", "stop": "6"},
 *                              {"variable": "time-of-day", "start": "09:00", "stop": "17:00"}],
 *               "action": "transfer:6000 XML <domain>"}],
 *    "presets": [{"name": "christmas_day"}],
 *    "default_action": "transfer:*99101 XML <domain>"}
 *
 * Follows app/time_conditions/time_condition_edit.php. A time condition has
 * no table of its own: it is a dialplan with the time conditions app_uuid
 * whose details hold one group per rule. This class builds the detail rows
 * the page would save for the same form input and reads them back the way
 * the page does.
 *
 * A dialplan whose details this class could not rebuild exactly (changed in
 * the Dialplan Manager, a customised preset, a disabled detail...) is listed
 * with "editable": false and can be deleted but not updated.
 *
 * Not handled: global time conditions and the context (time_condition_domain,
 * time_condition_context), the yday, minute and minute-of-day variables the
 * page does not offer either, changing the conditions of a holiday preset,
 * and promoting a rule that matches a preset to that preset as the page
 * does when it is opened.
 */
class api_time_conditions extends api_resource {

	const app_name = 'time_conditions';
	const app_uuid = '4b821450-926b-175a-af93-a03c441818b1';

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'name' => ['string', null],
		'extension' => ['string', null],
		'order' => ['integer', null],
		'time_zone' => ['string', null],
		'enabled' => ['boolean', null],
		'description' => ['string', null],
	];

	const read_only = ['dialplan_uuid', 'domain_uuid', 'context', 'editable', 'date_time_zone', 'insert_date', 'update_date'];

	const columns = 'dialplan_uuid, domain_uuid, dialplan_name, dialplan_number, dialplan_context, dialplan_order, dialplan_enabled, dialplan_description, insert_date, update_date';

	/**
	 * The condition variables the page offers. The whole number ones have a
	 * lowest and highest value; year is the current year - 5 to + 10.
	 */
	const variables = ['year', 'mon', 'mday', 'wday', 'week', 'mweek', 'hour', 'time-of-day', 'date-time'];
	const ranges = ['mon' => [1, 12], 'mday' => [1, 31], 'wday' => [1, 7], 'week' => [1, 53], 'mweek' => [1, 5], 'hour' => [0, 23]];

	/**
	 * The dialplan detail types the page reads as time conditions.
	 */
	const time_types = ['year', 'mon', 'mday', 'wday', 'yday', 'week', 'mweek', 'hour', 'minute', 'minute-of-day', 'time-of-day', 'date-time'];

	/**
	 * Dialplan detail groups: 0 holds the time zone, holiday presets start at
	 * 100, new rules at 500 and the default action is 999.
	 */
	const preset_group = 100;
	const rule_group = 500;
	const default_group = 999;
	const group_step = 5;

	protected $presets;
	protected $date_time;
	protected $validator;

	/**
	 * GET /v1/time_conditions?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('time_condition_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid and app_uuid = :app_uuid ";
		$parameters = ['domain_uuid' => $this->domain_uuid, 'app_uuid' => self::app_uuid];
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(dialplan_name) like :search or lower(dialplan_number) like :search or lower(dialplan_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_dialplans " . $where, $parameters, 'column');
		$sql = "select " . self::columns . " from v_dialplans " . $where;
		$sql .= "order by dialplan_number asc, dialplan_name asc, dialplan_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row = $this->present($row);
		}

		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/time_conditions/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('time_condition_view');
		api_response::data($this->present($this->find($id)));
	}

	/**
	 * POST /v1/time_conditions
	 */
	public function create(): void {
		$this->require_permission('time_condition_add');
		[$input, $definition] = $this->input('');

		$errors = [];
		foreach (['name', 'extension'] as $name) {
			if (!isset($input[$name]) || $input[$name] === '') {
				$errors[$name] = 'Required.';
			}
		}
		$this->stop_on_errors($errors);

		$definition += ['rules' => [], 'presets' => [], 'default_action' => ''];
		$definition['extension'] = $input['extension'];
		$definition['time_zone'] = $input['time_zone'] ?? '';
		$this->require_route($definition);
		$this->check_unique($input['extension'], null);

		//the dialplan, as the page adds it
		$dialplan_uuid = uuid();
		$record = [
			'dialplan_uuid' => $dialplan_uuid,
			'app_uuid' => self::app_uuid,
			'dialplan_continue' => 'false',
			'dialplan_context' => $this->domain_name,
			'domain_uuid' => $this->domain_uuid,
			'dialplan_name' => $input['name'],
			'dialplan_number' => $input['extension'],
			'dialplan_order' => $input['order'] ?? '300',
			'dialplan_enabled' => $input['enabled'] ?? 'true',
			'dialplan_description' => $input['description'] ?? '',
		];

		$this->store($record, $definition, false, $this->domain_name);
		api_response::data($this->present($this->find($dialplan_uuid)), 201);
	}

	/**
	 * PUT or PATCH /v1/time_conditions/<uuid>
	 * Only the fields that are sent are changed. "rules" and "presets" are
	 * each replaced as a whole when sent. As on the page, all the dialplan's
	 * details are deleted and written again.
	 */
	public function update(string $id): void {
		$this->require_permission('time_condition_edit');
		$row = $this->find($id);
		[$before, $editable] = $this->read($row);
		if (!$editable) {
			throw new api_exception(409, 'unsupported', 'This time condition has dialplan details the API cannot rebuild exactly, so it cannot be updated here. Change it in the GUI, or delete it and add it again.');
		}
		[$input, $definition] = $this->input($before['default_action']);
		if (empty($input) && empty($definition)) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		foreach (['name', 'extension'] as $name) {
			if (array_key_exists($name, $input) && $input[$name] === '') {
				$errors[$name] = 'Cannot be empty.';
			}
		}
		$this->stop_on_errors($errors);

		//what was not sent stays as it is
		$definition += ['rules' => $before['rules'], 'presets' => $before['presets'], 'default_action' => $before['default_action']];
		$definition['extension'] = $input['extension'] ?? $before['extension'];
		$definition['time_zone'] = $input['time_zone'] ?? $before['time_zone'];
		$this->require_route($definition);
		if ($definition['extension'] !== $before['extension']) {
			$this->check_unique($definition['extension'], $id);
		}

		//the dialplan, as the page updates it
		$record = [
			'dialplan_uuid' => $id,
			'dialplan_continue' => 'false',
			'domain_uuid' => $this->domain_uuid,
			'dialplan_number' => $definition['extension'],
		];
		foreach (['name', 'order', 'enabled', 'description'] as $name) {
			if (array_key_exists($name, $input)) {
				$record['dialplan_' . $name] = $input[$name];
			}
		}

		$this->store($record, $definition, true, $row['dialplan_context']);
		api_response::data($this->present($this->find($id)));
	}

	/**
	 * DELETE /v1/time_conditions/<uuid>
	 * Removes the dialplan and its details.
	 */
	public function delete(string $id): void {
		$this->require_permission('time_condition_delete');
		$row = $this->find($id);

		$array = [];
		$array['dialplans'][0]['dialplan_uuid'] = $id;
		$array['dialplans'][0]['domain_uuid'] = $this->domain_uuid;
		$array['dialplan_details'][0]['dialplan_uuid'] = $id;
		$this->delete_rows($array, ['dialplan_delete', 'dialplan_detail_delete'], self::app_name, self::app_uuid);

		$sql = "select count(*) from v_dialplans where dialplan_uuid = :dialplan_uuid ";
		if ((int)$this->database->select($sql, ['dialplan_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The time condition could not be deleted.');
		}

		$this->clear_cache($row['dialplan_context']);
		api_response::send(204);
	}

	/**
	 * Save the dialplan with its details, build its XML from the details
	 * and make FreeSWITCH reload the dialplan.
	 *
	 * @param array  $record     The v_dialplans row
	 * @param array  $definition extension, time_zone, rules, presets, default_action
	 * @param bool   $exists     True when updating
	 * @param string $context    The dialplan's context
	 */
	private function store(array $record, array $definition, bool $exists, ?string $context): void {
		$dialplan_uuid = $record['dialplan_uuid'];

		//the details
		$details = [];
		foreach ($this->rows($definition) as $row) {
			$details[] = [
				'domain_uuid' => $this->domain_uuid,
				'dialplan_uuid' => $dialplan_uuid,
				'dialplan_detail_uuid' => uuid(),
				'dialplan_detail_tag' => $row[0],
				'dialplan_detail_type' => $row[1],
				'dialplan_detail_data' => $row[2],
				'dialplan_detail_break' => $row[3],
				'dialplan_detail_inline' => $row[4],
				'dialplan_detail_group' => $row[5],
				'dialplan_detail_order' => $row[6],
				'dialplan_detail_enabled' => 'true',
			];
		}

		//remove the details that are replaced
		if ($exists) {
			$array = ['dialplan_details' => [['dialplan_uuid' => $dialplan_uuid]]];
			$this->delete_rows($array, ['dialplan_detail_delete'], self::app_name, self::app_uuid);
		}

		//save, with temporary permissions for the dialplan as the page does
		$permissions = permissions::new();
		$temporary = [$exists ? 'dialplan_edit' : 'dialplan_add', 'dialplan_detail_add', 'dialplan_detail_edit'];
		foreach ($temporary as $permission) {
			$permissions->add($permission, 'temp');
		}
		try {
			$this->save(['dialplans' => [$record], 'dialplan_details' => $details], self::app_name, self::app_uuid);

			//update the dialplan xml
			$dialplan = new dialplan(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'user_uuid' => $this->user_uuid]);
			$dialplan->source = 'details';
			$dialplan->destination = 'database';
			$dialplan->uuid = $dialplan_uuid;
			$dialplan->xml();
		}
		finally {
			foreach ($temporary as $permission) {
				$permissions->delete($permission, 'temp');
			}
		}

		$this->clear_cache($context);
	}

	private function clear_cache(?string $context): void {
		$cache = new cache($this->settings);
		$cache->delete('dialplan:' . $this->domain_name);
		if (!empty($context) && $context !== $this->domain_name) {
			$cache->delete('dialplan:' . $context);
		}

		//clear the destinations session array
		if (isset($_SESSION['destinations']['array'])) {
			unset($_SESSION['destinations']['array']);
		}
	}

	private function find(string $id): array {
		$sql = "select " . self::columns . " from v_dialplans ";
		$sql .= "where domain_uuid = :domain_uuid and dialplan_uuid = :dialplan_uuid and app_uuid = :app_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'dialplan_uuid' => $id, 'app_uuid' => self::app_uuid], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Time condition not found.');
		}
		return $row;
	}

	/**
	 * Read a dialplan's details back into rules, presets, default action and
	 * time zone.
	 *
	 * @return array [definition, true when rows() would write the same details again]
	 */
	private function read(array $row): array {
		$sql = "select dialplan_detail_uuid, dialplan_detail_tag, dialplan_detail_type, dialplan_detail_data, dialplan_detail_break, ";
		$sql .= "dialplan_detail_inline, dialplan_detail_group, dialplan_detail_order, dialplan_detail_enabled ";
		$sql .= "from v_dialplan_details where dialplan_uuid = :dialplan_uuid ";
		$sql .= "order by dialplan_detail_group asc, dialplan_detail_order asc, dialplan_detail_uuid asc ";
		$details = $this->database->select($sql, ['dialplan_uuid' => $row['dialplan_uuid']], 'all');

		$stored = [];
		$enabled = true;
		foreach (is_array($details) ? $details : [] as $detail) {
			$stored[] = [
				(string)$detail['dialplan_detail_tag'],
				(string)$detail['dialplan_detail_type'],
				(string)$detail['dialplan_detail_data'],
				(string)$detail['dialplan_detail_break'] === '' ? null : (string)$detail['dialplan_detail_break'],
				in_array($detail['dialplan_detail_inline'], [true, 'true', 't', '1', 1], true) ? 'true' : null,
				(int)$detail['dialplan_detail_group'],
				(int)$detail['dialplan_detail_order'],
			];
			if (in_array($detail['dialplan_detail_enabled'], [false, 'false', 'f', '0', 0], true)) {
				$enabled = false;
			}
		}

		[$definition, $clean] = $this->parse($stored);
		$definition['extension'] = (string)$row['dialplan_number'];
		$editable = $clean && $enabled && $this->signature($this->rows($definition)) === $this->signature($stored);
		return [$definition, $editable];
	}

	/**
	 * The time condition as returned to the client.
	 */
	private function present(array $row): array {
		[$definition, $editable] = $this->read($row);
		$rules = [];
		foreach ($definition['rules'] as $rule) {
			$rules[] = ['group' => $rule['group'], 'conditions' => $rule['conditions'], 'action' => $rule['action']];
		}
		$presets = [];
		foreach ($definition['presets'] as $preset) {
			$presets[] = ['name' => $preset['name'], 'conditions' => $preset['conditions'], 'action' => $preset['action']];
		}
		return [
			'dialplan_uuid' => $row['dialplan_uuid'],
			'domain_uuid' => $row['domain_uuid'],
			'name' => $row['dialplan_name'],
			'extension' => $row['dialplan_number'],
			'context' => $row['dialplan_context'],
			'order' => $row['dialplan_order'],
			'time_zone' => $definition['time_zone'] !== '' ? $definition['time_zone'] : null,
			'enabled' => $row['dialplan_enabled'],
			'description' => $row['dialplan_description'],
			'rules' => $rules,
			'presets' => $presets,
			'default_action' => $definition['default_action'] !== '' ? $definition['default_action'] : null,
			'editable' => $editable,
			'date_time_zone' => $this->date_time()[1],
			'insert_date' => $row['insert_date'],
			'update_date' => $row['update_date'],
		];
	}

	/**
	 * Build the dialplan details the page saves: the time zone in group 0,
	 * one group for each checked preset and each rule, then the default
	 * action in group 999. Every group starts with a condition on the number.
	 *
	 * @param array $definition extension, time_zone, rules, presets, default_action
	 *
	 * @return array List of [tag, type, data, break, inline, group, order]
	 */
	protected function rows(array $definition): array {
		$rows = [];
		$number = ['condition', 'destination_number', '^' . $definition['extension'] . '$', null, null];
		$add = function (int $group, array $entries) use (&$rows) {
			$order = 0;
			foreach ($entries as $entry) {
				$order += 10;
				$entry[] = $group;
				$entry[] = $order;
				$rows[] = $entry;
			}
		};

		//time zone
		if ($definition['time_zone'] !== '') {
			$add(0, [$number, ['action', 'set', 'timezone=' . $definition['time_zone'], null, 'true']]);
		}

		//presets, in the order of the settings, marked with the preset's name
		$selected = array_column($definition['presets'], null, 'name');
		foreach ($this->presets() as $name => $preset) {
			if (!isset($selected[$name]) || (string)$selected[$name]['action'] === '') {
				continue;
			}
			$entries = [$number];
			foreach ($preset['conditions'] as $condition) {
				$entries[] = $this->condition_row($condition);
			}
			$entries[] = ['action', 'set', 'preset=' . $name, null, 'true'];
			$entries[] = $this->action_row($selected[$name]['action']);
			$add($preset['group'], $entries);
		}

		//rules
		foreach ($definition['rules'] as $rule) {
			if (empty($rule['conditions']) || (string)$rule['action'] === '') {
				continue;
			}
			$entries = [$number];
			foreach ($rule['conditions'] as $condition) {
				$entries[] = $this->condition_row($condition);
			}
			$entries[] = $this->action_row($rule['action']);
			$add($rule['group'], $entries);
		}

		//default action
		if ($definition['default_action'] !== '') {
			$add(self::default_group, [$number, $this->action_row($definition['default_action'])]);
		}

		return $rows;
	}

	/**
	 * Read dialplan details the way the page does when it fills its form.
	 *
	 * @param array $rows List of [tag, type, data, break, inline, group, order]
	 *
	 * @return array [definition without the extension, false when something
	 *               was found that the definition cannot hold]
	 */
	protected function parse(array $rows): array {
		$definition = ['time_zone' => '', 'rules' => [], 'presets' => [], 'default_action' => ''];
		$clean = true;
		$presets = $this->presets();

		//sort by group and order
		usort($rows, function ($a, $b) {
			return [$a[5], $a[6]] <=> [$b[5], $b[6]];
		});
		$groups = [];
		foreach ($rows as $row) {
			$groups[$row[5]][] = $row;
		}

		foreach ($groups as $group => $group_rows) {
			$conditions = [];
			$variables = [];
			$action = '';
			$preset = null;
			foreach ($group_rows as [$tag, $type, $data]) {
				if ($tag === 'action') {
					if ($type === 'set' && strpos($data, 'timezone=') === 0) {
						$definition['time_zone'] = explode('=', $data)[1];
					}
					if ($type === 'set' && strpos($data, 'preset=') === 0 && isset($presets[explode('=', $data)[1]])) {
						$preset = explode('=', $data)[1];
					}
					//the last action of the group is its action
					$action = $type . ($data !== '' || $type === 'hangup' ? ':' . $data : '');
				}
				elseif ($tag === 'condition' && in_array($type, self::time_types, true)) {
					$condition = $this->condition_read($type, $data);
					if ($condition === null) {
						$clean = false;
						$condition = ['variable' => $type, 'start' => $data, 'stop' => null];
					}
					if (in_array($condition['variable'], $variables, true)) {
						$clean = false;
					}
					$variables[] = $condition['variable'];
					$conditions[] = $condition;
				}
			}

			if ($group === self::default_group) {
				$definition['default_action'] = $action;
			}
			elseif (!empty($conditions)) {
				if ($action === '') {
					$clean = false;
				}
				if ($preset === null && ($group < 1 || $group > self::default_group || in_array($group, array_column($presets, 'group'), true))) {
					//a rule in a group the page keeps for something else
					$clean = false;
				}
				if ($preset !== null) {
					$definition['presets'][] = ['name' => $preset, 'conditions' => $conditions, 'action' => $action, 'group' => $group];
				}
				else {
					$definition['rules'][] = ['group' => $group, 'conditions' => $conditions, 'action' => $action];
				}
			}
		}

		return [$definition, $clean];
	}

	/**
	 * Details in the order dialplan::xml() uses, without the order numbers,
	 * to compare what is stored with what rows() would write.
	 */
	protected function signature(array $rows): string {
		$rank = ['condition' => 0, 'regex' => 1, 'action' => 2, 'anti-action' => 3];
		usort($rows, function ($a, $b) use ($rank) {
			return [$a[5], $rank[$a[0]] ?? 100, $a[6]] <=> [$b[5], $rank[$b[0]] ?? 100, $b[6]];
		});
		foreach ($rows as &$row) {
			$row = [$row[5], $row[0], $row[1], (string)$row[2], (string)$row[3], (string)$row[4]];
		}
		return json_encode($rows);
	}

	/**
	 * The detail for a condition. As on the page a time of day is saved as
	 * minute-of-day, with the start one minute later, and a date-time is
	 * saved in UTC when that is the server's time zone.
	 */
	protected function condition_row(array $condition): array {
		$type = $condition['variable'];
		$start = (string)$condition['start'];
		$stop = (string)($condition['stop'] ?? '');
		if ($type === 'time-of-day' && preg_match('/^\d\d:\d\d$/', $start)) {
			$type = 'minute-of-day';
			$start = (string)((int)substr($start, 0, 2) * 60 + (int)substr($start, 3, 2) + 1);
			if ($stop !== '') {
				$stop = (string)((int)substr($stop, 0, 2) * 60 + (int)substr($stop, 3, 2));
			}
		}
		elseif ($type === 'date-time') {
			$start = $this->date_time_shift($start, true) ?? $start;
			$stop = $stop !== '' ? ($this->date_time_shift($stop, true) ?? $stop) : '';
		}
		$data = $start . ($stop !== '' ? ($type === 'date-time' ? '~' : '-') . $stop : '');
		return ['condition', $type, $data, 'never', null];
	}

	/**
	 * The condition for a detail, or null when it is not one the page offers.
	 */
	protected function condition_read(string $type, string $data): ?array {
		if ($type === 'minute-of-day') {
			if (!preg_match('/^(\d{1,4})(?:-(\d{1,4}))?$/', $data, $matches)) {
				return null;
			}
			$start = (int)$matches[1] - 1;
			$stop = isset($matches[2]) ? (int)$matches[2] : null;
			if ($start < 0 || $start > 1439 || ($stop !== null && $stop > 1439)) {
				return null;
			}
			$condition = ['variable' => 'time-of-day', 'start' => sprintf('%02d:%02d', intdiv($start, 60), $start % 60), 'stop' => null];
			if ($stop !== null) {
				$condition['stop'] = sprintf('%02d:%02d', intdiv($stop, 60), $stop % 60);
			}
		}
		elseif ($type === 'date-time') {
			$parts = explode('~', $data);
			if (count($parts) !== 2) {
				return null;
			}
			$condition = ['variable' => $type, 'start' => $this->date_time_shift($parts[0], false), 'stop' => $this->date_time_shift($parts[1], false)];
			if ($condition['start'] === null || $condition['stop'] === null) {
				return null;
			}
		}
		elseif ($type === 'year' || isset(self::ranges[$type])) {
			$parts = explode('-', $data);
			if (count($parts) > 2) {
				return null;
			}
			$condition = ['variable' => $type, 'start' => $parts[0], 'stop' => $parts[1] ?? null];
		}
		else {
			return null;
		}
		$error = null;
		return $this->condition($condition, false, $error);
	}

	/**
	 * Validate one condition.
	 *
	 * @param mixed  $condition {"variable": ..., "start": ..., "stop": ...}
	 * @param bool   $input     True for a condition from a request: the year
	 *                          must then be one the page offers today
	 * @param string $error     Receives the message when it is invalid
	 *
	 * @return array|null The condition with its values as strings, stop null when not set
	 */
	protected function condition($condition, bool $input, ?string &$error): ?array {
		if (!is_array($condition) || array_is_list($condition)) {
			$error = 'Must be an object.';
			return null;
		}
		foreach (array_keys($condition) as $key) {
			if (!in_array($key, ['variable', 'start', 'stop'], true)) {
				$error = "Unknown field '$key'.";
				return null;
			}
		}
		$variable = $condition['variable'] ?? null;
		if (!is_string($variable) || !in_array($variable, self::variables, true)) {
			$error = "'variable' must be one of: " . implode(', ', self::variables) . '.';
			if ($variable === 'minute-of-day') {
				$error .= " Use time-of-day with times as HH:MM.";
			}
			return null;
		}

		$values = [];
		foreach (['start', 'stop'] as $key) {
			$value = $condition[$key] ?? '';
			if (is_int($value)) {
				$value = (string)$value;
			}
			if (!is_string($value)) {
				$error = "'$key' must be a string or a whole number.";
				return null;
			}
			$value = trim($value);
			if ($value !== '') {
				if ($variable === 'year' || isset(self::ranges[$variable])) {
					[$low, $high] = self::ranges[$variable] ?? ($input ? [(int)date('Y') - 5, (int)date('Y') + 10] : [1970, 2099]);
					if (!preg_match('/^\d{1,4}$/', $value) || (int)$value < $low || (int)$value > $high) {
						$error = "'$key' must be a whole number from $low to $high.";
						return null;
					}
					$value = (string)(int)$value;
				}
				elseif ($variable === 'time-of-day') {
					if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) {
						$error = "'$key' must be a time as HH:MM, from 00:00 to 23:59.";
						return null;
					}
				}
				elseif ($this->date_time_shift($value, true) === null) {
					$error = "'$key' must be a date and time as YYYY-MM-DD HH:MM that exists in the " . $this->date_time()[1] . " time zone.";
					return null;
				}
			}
			$values[$key] = $value;
		}
		if ($values['start'] === '') {
			$error = "'start' is required.";
			return null;
		}
		if ($variable === 'date-time' && $values['stop'] === '') {
			$error = "'stop' is required for date-time.";
			return null;
		}
		return ['variable' => $variable, 'start' => $values['start'], 'stop' => $values['stop'] === '' ? null : $values['stop']];
	}

	/**
	 * How the page handles date-time values: when the server's time zone is
	 * UTC they are entered in the domain's time zone and saved in UTC,
	 * otherwise they are saved as entered, in the server's time zone.
	 *
	 * @return array [true when values are converted, the time zone values are entered in]
	 */
	protected function date_time(): array {
		if ($this->date_time === null) {
			$server = trim((string)@shell_exec('date +%Z'));
			if ($server === 'UTC') {
				$zone = (string)$this->settings->get('domain', 'time_zone', date_default_timezone_get());
				if (!in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
					$zone = date_default_timezone_get();
				}
				$this->date_time = [true, $zone];
			}
			else {
				$this->date_time = [false, $server !== '' ? $server : date_default_timezone_get()];
			}
		}
		return $this->date_time;
	}

	/**
	 * Convert a "YYYY-MM-DD HH:MM" value to the form that is saved, or back.
	 *
	 * @return string|null Null when the value is not a date and time
	 */
	protected function date_time_shift(string $value, bool $save): ?string {
		[$convert, $zone] = $this->date_time();
		$utc = new DateTimeZone('UTC');
		$local = $convert ? new DateTimeZone($zone) : $utc;
		if (!preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d$/', $value)) {
			return null;
		}
		$date = DateTime::createFromFormat('!Y-m-d H:i', $value, $save ? $local : $utc);
		if ($date === false || $date->format('Y-m-d H:i') !== $value) {
			return null;
		}
		return $date->setTimezone($save ? $utc : $local)->format('Y-m-d H:i');
	}

	/**
	 * The holiday presets of the region in the time_conditions settings, as
	 * the page loads them. A preset's group is fixed by its place in the
	 * settings. Presets the page could not show correctly are left out.
	 *
	 * @return array name => ['group' => group number, 'conditions' => list of conditions]
	 */
	protected function presets(): array {
		if ($this->presets !== null) {
			return $this->presets;
		}
		$this->presets = [];
		$list = $this->settings->get('time_conditions', 'preset_' . $this->settings->get('time_conditions', 'region', ''), null);
		$number = 0;
		foreach (is_array($list) ? $list : [] as $json) {
			$preset = is_string($json) ? json_decode($json, true) : null;
			if (!is_array($preset)) {
				continue;
			}
			$group = self::preset_group + $number * self::group_step;
			$number++;
			$name = (string)array_key_first($preset);
			if (count($preset) !== 1 || !preg_match('/^[a-zA-Z0-9_-]+$/', $name) || isset($this->presets[$name]) || empty($preset[$name]) || !is_array($preset[$name])) {
				continue;
			}
			$conditions = [];
			foreach ($preset[$name] as $variable => $value) {
				$parts = is_string($value) || is_int($value) ? explode('-', (string)$value) : [];
				$error = null;
				$condition = null;
				if (($variable === 'year' || isset(self::ranges[$variable])) && count($parts) >= 1 && count($parts) <= 2) {
					$condition = $this->condition(['variable' => $variable, 'start' => $parts[0], 'stop' => $parts[1] ?? null], false, $error);
				}
				if ($condition === null) {
					continue 2;
				}
				$conditions[] = $condition;
			}
			$this->presets[$name] = ['group' => $group, 'conditions' => $conditions];
		}
		return $this->presets;
	}

	/**
	 * The detail for an action written as "app:data".
	 */
	private function action_row(string $action): array {
		$parts = explode(':', $action, 2);
		return ['action', $parts[0], $parts[1] ?? '', null, null];
	}

	/**
	 * Validate an action with the destinations class, as the page does.
	 *
	 * @return string The action, or '' when it is invalid
	 */
	protected function action($value, string $field, array &$errors): string {
		if (!is_string($value) || strlen($value) > 255 || !preg_match('/^[a-zA-Z0-9_-]+:/', $value)) {
			$errors[$field] = "Must be in the form 'app:data', for example 'transfer:101 XML " . $this->domain_name . "'.";
			return '';
		}
		if ($this->validator === null) {
			$this->validator = new destinations(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
		}
		if (!$this->validator->valid($value)) {
			$errors[$field] = 'Not a destination this user may route calls to in this domain.';
			return '';
		}
		return $value;
	}

	/**
	 * Validate a list of conditions; each variable may be used once.
	 */
	private function conditions($value, string $field, array &$errors): array {
		if (!is_array($value) || !array_is_list($value) || empty($value)) {
			$errors[$field] = 'Required. Must be a list with at least one condition.';
			return [];
		}
		$conditions = [];
		$variables = [];
		foreach ($value as $i => $item) {
			$error = null;
			$condition = $this->condition($item, true, $error);
			if ($condition === null) {
				$errors[$field . "[$i]"] = $error;
				continue;
			}
			if (in_array($condition['variable'], $variables, true)) {
				$errors[$field . "[$i]"] = "The variable '" . $condition['variable'] . "' is already used in this group of conditions.";
				continue;
			}
			$variables[] = $condition['variable'];
			$conditions[] = $condition;
		}
		return $conditions;
	}

	/**
	 * There must be somewhere to send the call, or the dialplan would be empty.
	 */
	private function require_route(array $definition): void {
		if (empty($definition['rules']) && empty($definition['presets']) && $definition['default_action'] === '') {
			throw new api_exception(422, 'validation_failed', 'One or more fields are invalid.', ['rules' => "At least one of 'rules', 'presets' and 'default_action' is required."]);
		}
	}

	/**
	 * The number must not be used by an extension, a ring group or another
	 * dialplan of the domain.
	 */
	private function check_unique(string $number, ?string $exclude_uuid): void {
		$parameters = ['domain_uuid' => $this->domain_uuid, 'number' => $number];
		$sql = "select count(*) from v_extensions where domain_uuid = :domain_uuid and (extension = :number or number_alias = :number) ";
		$in_use = (int)$this->database->select($sql, $parameters, 'column') !== 0;
		if (!$in_use) {
			$sql = "select count(*) from v_ring_groups where domain_uuid = :domain_uuid and ring_group_extension = :number ";
			$in_use = (int)$this->database->select($sql, $parameters, 'column') !== 0;
		}
		if (!$in_use) {
			$sql = "select count(*) from v_dialplans where (domain_uuid = :domain_uuid or domain_uuid is null) and dialplan_number = :number ";
			if ($exclude_uuid !== null) {
				$sql .= "and dialplan_uuid <> :dialplan_uuid ";
				$parameters['dialplan_uuid'] = $exclude_uuid;
			}
			$in_use = (int)$this->database->select($sql, $parameters, 'column') !== 0;
		}
		if ($in_use) {
			throw new api_exception(409, 'conflict', "The number '$number' is already in use.");
		}
	}

	/**
	 * Validate the request body.
	 *
	 * @param string $default_action The default action a preset without an
	 *                               action falls back to when the body has none
	 *
	 * @return array [fields to save, the parts of the definition that were
	 *               sent: rules, presets, default_action]
	 */
	private function input(string $default_action): array {
		$body = $this->request->body;
		$sent = [];
		foreach (['rules', 'presets', 'default_action'] as $name) {
			if (array_key_exists($name, $body)) {
				$sent[$name] = $body[$name];
				unset($body[$name]);
			}
		}

		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);

		if (isset($input['name']) && preg_match('#[/<>&"]#', $input['name'])) {
			$errors['name'] = 'May not contain / < > & or ".';
		}
		if (isset($input['extension']) && $input['extension'] !== '' && !preg_match('/^[0-9]{1,20}$/', $input['extension'])) {
			$errors['extension'] = 'May only contain digits.';
		}
		if (isset($input['order']) && !in_array($input['order'], array_map('strval', range(300, 990, 10)), true)) {
			$errors['order'] = 'Must be a multiple of 10 from 300 to 990.';
		}
		if (isset($input['time_zone']) && $input['time_zone'] !== '' && !in_array($input['time_zone'], DateTimeZone::listIdentifiers(), true)) {
			$errors['time_zone'] = "Must be a time zone name such as 'America/Los_Angeles'.";
		}
		if (isset($input['enabled']) && $input['enabled'] === '') {
			$errors['enabled'] = 'Must be true or false.';
		}

		$definition = [];

		//where the call goes when no rule matches
		if (array_key_exists('default_action', $sent)) {
			$default_action = '';
			if ($sent['default_action'] !== null && $sent['default_action'] !== '') {
				$default_action = $this->action($sent['default_action'], 'default_action', $errors);
			}
			$definition['default_action'] = $default_action;
		}

		//rules; the groups keep them in the order of the list
		$preset_groups = array_column($this->presets(), 'group');
		if (array_key_exists('rules', $sent)) {
			$definition['rules'] = [];
			if (!is_array($sent['rules']) || !array_is_list($sent['rules'])) {
				$errors['rules'] = 'Must be a list.';
				$sent['rules'] = [];
			}
			$previous = self::rule_group - self::group_step;
			foreach ($sent['rules'] as $i => $rule) {
				if (!is_array($rule) || array_is_list($rule)) {
					$errors["rules[$i]"] = 'Must be an object.';
					continue;
				}
				foreach (array_keys($rule) as $key) {
					if (!in_array($key, ['group', 'conditions', 'action'], true)) {
						$errors["rules[$i].$key"] = 'Unknown field.';
					}
				}
				$group = $rule['group'] ?? null;
				if ($group === null) {
					$group = max(self::rule_group, $previous + self::group_step);
					while (in_array($group, $preset_groups, true)) {
						$group += self::group_step;
					}
					if ($group >= self::default_group) {
						$errors["rules[$i].group"] = 'There is no group number left for this rule. Use fewer rules or set the groups.';
						continue;
					}
				}
				elseif (!is_int($group) || $group < 1 || $group >= self::default_group || in_array($group, $preset_groups, true)) {
					$errors["rules[$i].group"] = 'Must be a whole number from 1 to 998 that is not the group of a holiday preset (' . self::preset_group . ', ' . (self::preset_group + self::group_step) . '... one for each preset).';
					continue;
				}
				elseif ($i > 0 && $group <= $previous) {
					$errors["rules[$i].group"] = 'Must be higher than the group of the rule before it; rules are tried from the lowest group to the highest.';
					continue;
				}
				$previous = $group;
				$definition['rules'][] = [
					'group' => $group,
					'conditions' => $this->conditions($rule['conditions'] ?? null, "rules[$i].conditions", $errors),
					'action' => $this->action($rule['action'] ?? null, "rules[$i].action", $errors),
				];
			}
		}

		//holiday presets
		if (array_key_exists('presets', $sent)) {
			$definition['presets'] = [];
			if (!is_array($sent['presets']) || !array_is_list($sent['presets'])) {
				$errors['presets'] = 'Must be a list.';
				$sent['presets'] = [];
			}
			$presets = $this->presets();
			foreach ($sent['presets'] as $i => $preset) {
				if (!is_array($preset) || array_is_list($preset)) {
					$errors["presets[$i]"] = 'Must be an object.';
					continue;
				}
				foreach (array_keys($preset) as $key) {
					if (!in_array($key, ['name', 'conditions', 'action'], true)) {
						$errors["presets[$i].$key"] = 'Unknown field.';
					}
				}
				$name = $preset['name'] ?? null;
				if (!is_string($name) || !isset($presets[$name])) {
					$errors["presets[$i].name"] = empty($presets) ? 'This server has no holiday presets.' : 'Must be one of: ' . implode(', ', array_keys($presets)) . '.';
					continue;
				}
				if (in_array($name, array_column($definition['presets'], 'name'), true)) {
					$errors["presets[$i].name"] = 'This preset is already in the list.';
					continue;
				}
				if (isset($preset['conditions'])) {
					$ignore = [];
					if ($this->conditions($preset['conditions'], "presets[$i].conditions", $ignore) !== $presets[$name]['conditions']) {
						$errors["presets[$i].conditions"] = "The conditions of a preset cannot be changed. Leave them out, or add a rule instead.";
					}
				}
				$action = $preset['action'] ?? '';
				if ($action === '') {
					//as on the page, a preset without an action uses the default action
					$action = $default_action;
					if ($action === '' && !isset($errors['default_action'])) {
						$errors["presets[$i].action"] = "Required when there is no 'default_action'.";
					}
				}
				else {
					$action = $this->action($action, "presets[$i].action", $errors);
				}
				$definition['presets'][] = ['name' => $name, 'conditions' => $presets[$name]['conditions'], 'action' => $action];
			}
		}

		$this->stop_on_errors($errors);
		return [$input, $definition];
	}

}

?>
