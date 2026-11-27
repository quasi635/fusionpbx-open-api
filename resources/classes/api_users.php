<?php

/**
 * /v1/users
 *
 * A user is a login for the FusionPBX web interface, in one domain, with the
 * permissions of the groups it is a member of.
 *
 *   POST /v1/users
 *   {"username": "maria", "password": "Correct-Horse-42", "user_email": "maria@example.com",
 *    "groups": ["admin"]}
 *
 * Follows core/users/user_edit.php and the delete in
 * core/users/resources/classes/users.php. The group rules are the ones the
 * GUI applies (a group can be given out only if its level is below the
 * caller's own level, or the caller is a member of it; only a superadmin can
 * change a superadmin) and one that is stricter than the GUI: a user whose
 * group level is above the caller's cannot be fetched, changed or deleted.
 *
 * Not handled: the contact the GUI creates with a new user (it is optional),
 * user status, language, time zone and theme, the TOTP secret, passkeys, the
 * message key, moving a user to another domain, and setting an API key to a
 * chosen value (a key can only be generated).
 */
class api_users extends api_resource {

	const app_name = 'users';
	const app_uuid = '112124b3-95c2-5352-7e9d-d14c0b88f207';

	const types = ['default', 'virtual'];

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)].
	 * "password", "groups" and "generate_api_key" are handled in input().
	 */
	const fields = [
		'username' => ['string', null],
		'user_email' => ['string', null],
		'user_type' => ['string', 'user_type'],
		'user_enabled' => ['boolean', null],
	];

	const read_only = [
		'user_uuid', 'domain_uuid', 'contact_uuid', 'api_key_set',
		'add_user', 'add_date', 'insert_date', 'update_date',
	];

	/** @var array|null the caller's group level and groups, see caller() */
	private $caller = null;

	/**
	 * GET /v1/users?limit=50&offset=0&search=
	 * As in the GUI list, users in a group above the caller's level are left out.
	 */
	public function index(): void {
		$this->require_permission('user_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where u.domain_uuid = :domain_uuid ";
		$where .= "and coalesce((" . $this->level_sql() . "), 0) <= :group_level ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$parameters['group_level'] = $this->caller()['level'];
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(u.username) like :search or lower(u.user_email) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_users as u " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_users as u " . $where;
		$sql .= "order by u.username asc, u.user_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row = $this->output($row);
		}

		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/users/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('user_view');
		api_response::data($this->find($id));
	}

	/**
	 * POST /v1/users
	 */
	public function create(): void {
		$this->require_permission('user_add');
		[$input, $password, $groups, $generate_api_key] = $this->input();

		$errors = [];
		foreach (['username', 'user_email'] as $name) {
			if (!isset($input[$name]) || $input[$name] === '') {
				$errors[$name] = 'Required.';
			}
		}
		if ($password === null && permission_exists('user_password')) {
			$errors['password'] = 'Required.';
		}
		if (empty($groups)) {
			$errors['groups'] = 'Required. At least one group name.';
		}
		$this->stop_on_errors($errors);

		//enforce the domain's user limit
		$limit = $this->settings->get('limit', 'users', '');
		if ($limit !== null && $limit !== '') {
			$sql = "select count(*) from v_users where domain_uuid = :domain_uuid ";
			if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid], 'column') >= (int)$limit) {
				throw new api_exception(409, 'limit_reached', 'The domain has reached its limit of ' . (int)$limit . ' users.');
			}
		}
		$this->check_unique($input['username']);

		//only groups the caller may give out
		foreach ($groups as $group) {
			$this->check_assignable($group);
		}

		//build the record
		$record = $input + [
			'user_type' => 'default',
			'user_enabled' => 'true',
		];
		$record['user_uuid'] = uuid();
		$record['domain_uuid'] = $this->domain_uuid;
		if ($password !== null) {
			$record['password'] = password_hash($password, PASSWORD_DEFAULT, ['cost' => 10]);
			$record['salt'] = null;
		}
		$api_key = null;
		if ($generate_api_key) {
			$api_key = generate_password(32, 3);
			$record['api_key'] = $api_key;
		}
		$record['add_user'] = (string)($this->context['username'] ?? '');
		$record['add_date'] = date("Y-m-d H:i:s.uO");

		$array = ['users' => [$record], 'user_groups' => $this->group_rows($record['user_uuid'], $groups)];
		$this->store($array);

		//unlike the GUI, a new user is not sent the "password changed" email

		$data = $this->find($record['user_uuid']);
		if ($api_key !== null) {
			$data['api_key'] = $api_key;
		}
		api_response::data($data, 201);
	}

	/**
	 * PUT or PATCH /v1/users/<uuid>
	 * Only the fields that are sent are changed. If "groups" is sent it
	 * replaces all of the user's groups.
	 */
	public function update(string $id): void {
		$this->require_permission('user_edit');
		$before = $this->find($id);
		[$input, $password, $groups, $generate_api_key] = $this->input();
		if (empty($input) && $password === null && $groups === null && !$generate_api_key) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		foreach (['username', 'user_email', 'user_type', 'user_enabled'] as $name) {
			if (array_key_exists($name, $input) && $input[$name] === '') {
				$errors[$name] = 'Cannot be empty.';
			}
		}
		$this->stop_on_errors($errors);
		if (isset($input['username']) && $input['username'] !== $before['username']) {
			$this->check_unique($input['username']);
		}
		else {
			unset($input['username']);
		}

		//find the groups to add and to remove
		$add = [];
		$remove = [];
		if ($groups !== null) {
			$current = $this->memberships($id);
			foreach ($groups as $group_uuid => $group) {
				if (!isset($current[$group_uuid])) {
					$add[] = $group;
				}
			}
			foreach ($current as $group_uuid => $membership) {
				if (!isset($groups[$group_uuid])) {
					$remove[] = $membership;
				}
			}
			foreach (array_merge($add, $remove) as $group) {
				$this->check_assignable($group);
			}
			if (!empty($remove)) {
				$this->require_permission('user_group_delete');
			}
		}

		//build the record
		$record = $input;
		if ($password !== null) {
			$record['password'] = password_hash($password, PASSWORD_DEFAULT, ['cost' => 10]);
			$record['salt'] = null;
		}
		$api_key = null;
		if ($generate_api_key) {
			$api_key = generate_password(32, 3);
			$record['api_key'] = $api_key;
		}

		//save the changes, then remove the groups that are no longer wanted
		$array = [];
		if (!empty($record)) {
			$record['user_uuid'] = $id;
			$record['domain_uuid'] = $this->domain_uuid;
			$array['users'][] = $record;
		}
		if (!empty($add)) {
			$array['user_groups'] = $this->group_rows($id, $add);
		}
		if (!empty($array)) {
			$this->store($array);
		}
		if (!empty($remove)) {
			$array = [];
			foreach ($remove as $membership) {
				$array['user_groups'][] = ['user_group_uuid' => $membership['user_group_uuid'], 'user_uuid' => $id];
			}
			$this->delete_rows($array, [], self::app_name, self::app_uuid);
		}

		if ($password !== null) {
			$this->password_changed($id, $input['username'] ?? $before['username'], $input['user_email'] ?? (string)$before['user_email']);
		}

		$data = $this->find($id);
		if ($api_key !== null) {
			$data['api_key'] = $api_key;
		}
		api_response::data($data);
	}

	/**
	 * DELETE /v1/users/<uuid>
	 * Removes the user with its group memberships and user settings, as
	 * users::delete does.
	 */
	public function delete(string $id): void {
		$this->require_permission('user_delete');
		$this->find($id);
		if (!empty($this->user_uuid) && strtolower($id) === strtolower((string)$this->user_uuid)) {
			throw new api_exception(403, 'forbidden', 'A user cannot delete itself.');
		}

		$array = [];
		foreach (['users', 'user_settings', 'user_groups'] as $table) {
			$array[$table][0]['user_uuid'] = $id;
			$array[$table][0]['domain_uuid'] = $this->domain_uuid;
		}
		$this->delete_rows($array, ['user_setting_delete', 'user_group_delete'], self::app_name, self::app_uuid);

		$sql = "select count(*) from v_users where user_uuid = :user_uuid ";
		if ((int)$this->database->select($sql, ['user_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The user could not be deleted.');
		}

		api_response::send(204);
	}

	/**
	 * Save the user and new group memberships, with the temporary permission
	 * for the memberships the GUI grants.
	 */
	private function store(array $array): void {
		$permissions = permissions::new();
		$permissions->add('user_group_add', 'temp');
		try {
			$this->save($array, self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete('user_group_add', 'temp');
		}
	}

	/**
	 * What the GUI does when it saves a new password: end the user's GUI
	 * sessions and remember me tokens, send the "password changed" email when
	 * a template exists, and add a line to the user logs.
	 */
	private function password_changed(string $user_uuid, string $username, string $user_email): void {
		{
			//remove the session id files
			$sql = "select session_id from v_user_logs ";
			$sql .= "where user_uuid = :user_uuid ";
			$sql .= "and timestamp > NOW() - INTERVAL '4 hours' ";
			$user_logs = $this->database->select($sql, ['user_uuid' => $user_uuid], 'all');
			foreach (is_array($user_logs) ? $user_logs : [] as $row) {
				$file = session_save_path() . "/sess_" . $row['session_id'];
				if (preg_match('/^[a-zA-Z0-9,-]+$/', (string)$row['session_id']) && file_exists($file)) {
					@unlink($file);
				}
			}

			//delete remember me tokens
			remember_me::delete_user_tokens($user_uuid);
		}

		if (!valid_email($user_email)) {
			return;
		}
		try {
			//get user language code, if exists
			$sql = "select user_setting_value from v_user_settings ";
			$sql .= "where user_uuid = :user_uuid ";
			$sql .= "and domain_uuid = :domain_uuid ";
			$sql .= "and user_setting_category = 'domain' ";
			$sql .= "and user_setting_subcategory = 'language' ";
			$sql .= "and user_setting_name = 'code' ";
			$language = $this->database->select($sql, ['user_uuid' => $user_uuid, 'domain_uuid' => $this->domain_uuid], 'column');

			//get the email template from database
			$sql = "select template_subject, template_body from v_email_templates ";
			$sql .= "where template_language = :template_language ";
			$sql .= "and (domain_uuid = :domain_uuid or domain_uuid is null) ";
			$sql .= "and template_category = 'password_changed' ";
			$sql .= "and template_subcategory = 'default' ";
			$sql .= "and template_type = 'html' ";
			$sql .= "and template_enabled = true ";
			$parameters['template_language'] = !empty($language) ? $language : $this->settings->get('domain', 'language', 'en-us');
			$parameters['domain_uuid'] = $this->domain_uuid;
			$row = $this->database->select($sql, $parameters, 'row');

			//send email if the subject and body are not empty
			if (is_array($row) && !empty($row['template_subject']) && !empty($row['template_body'])) {
				$email_body = str_replace('${domain}', $this->domain_name, $row['template_body']);
				$email_error = '';
				send_email($user_email, $row['template_subject'], $email_body, $email_error);
			}

			//add the result to the user logs
			user_logs::add([
				'type' => 'Password Changed',
				'domain_uuid' => $this->domain_uuid,
				'username' => $username,
				'user_uuid' => $user_uuid,
				'authorized' => true,
			]);
		}
		catch (Throwable $e) {
			//the password is saved; do not fail the request over the notification
			error_log('api: password changed notification failed: ' . $e->getMessage());
		}
	}

	/**
	 * The caller's own group level and groups, from the groups of the caller's
	 * home domain as the groups class loads them at login.
	 *
	 * @return array level (float), group_uuids (array), superadmin (bool)
	 */
	private function caller(): array {
		if ($this->caller === null) {
			$this->caller = ['level' => 0.0, 'group_uuids' => [], 'superadmin' => false];
			if (!empty($this->user_uuid) && is_uuid($this->user_uuid)) {
				$sql = "select g.group_uuid, g.group_name, g.group_level ";
				$sql .= "from v_user_groups as ug, v_groups as g, v_users as u ";
				$sql .= "where ug.user_uuid = :user_uuid ";
				$sql .= "and u.user_uuid = ug.user_uuid ";
				$sql .= "and ug.domain_uuid = u.domain_uuid ";
				$sql .= "and ug.group_uuid = g.group_uuid ";
				$rows = $this->database->select($sql, ['user_uuid' => $this->user_uuid], 'all');
				foreach (is_array($rows) ? $rows : [] as $row) {
					$this->caller['level'] = max($this->caller['level'], (float)$row['group_level']);
					$this->caller['group_uuids'][] = $row['group_uuid'];
					if ($row['group_name'] === 'superadmin') {
						$this->caller['superadmin'] = true;
					}
				}
			}
		}
		return $this->caller;
	}

	/**
	 * The GUI rule for giving out a group: its level is below the caller's
	 * level, or the caller is a member of it. Also used for taking a group away.
	 */
	private function check_assignable(array $group): void {
		$caller = $this->caller();
		if ((float)$group['group_level'] < $caller['level'] || in_array($group['group_uuid'], $caller['group_uuids'], true)) {
			return;
		}
		throw new api_exception(403, 'forbidden', "This user is not allowed to assign or remove the group '" . $group['group_name'] . "'.");
	}

	/**
	 * Stop unless the caller may work on this user: only a superadmin may touch
	 * a superadmin, and nobody may touch a user above their own level.
	 */
	private function check_target(string $user_uuid): void {
		$caller = $this->caller();
		$level = 0.0;
		$superadmin = false;
		$sql = "select ug.group_name as membership_name, g.group_name, g.group_level ";
		$sql .= "from v_user_groups as ug left join v_groups as g on g.group_uuid = ug.group_uuid ";
		$sql .= "where ug.user_uuid = :user_uuid ";
		$rows = $this->database->select($sql, ['user_uuid' => $user_uuid], 'all');
		foreach (is_array($rows) ? $rows : [] as $row) {
			$level = max($level, (float)$row['group_level']);
			if ($row['membership_name'] === 'superadmin' || $row['group_name'] === 'superadmin') {
				$superadmin = true;
			}
		}
		if (($superadmin && !$caller['superadmin']) || $level > $caller['level']) {
			throw new api_exception(403, 'forbidden', 'This user is in a group above your own level.');
		}
	}

	/**
	 * Username must be unique in the domain, or on the whole server when the
	 * users > unique setting is "global".
	 */
	private function check_unique(string $username): void {
		$sql = "select count(*) from v_users where username = :username ";
		$parameters['username'] = $username;
		if ($this->settings->get('users', 'unique', '') !== 'global') {
			$sql .= "and domain_uuid = :domain_uuid ";
			$parameters['domain_uuid'] = $this->domain_uuid;
		}
		if ((int)$this->database->select($sql, $parameters, 'column') !== 0) {
			throw new api_exception(409, 'conflict', "The username '$username' is already in use.");
		}
	}

	/**
	 * Rows for v_user_groups.
	 */
	private function group_rows(string $user_uuid, array $groups): array {
		$rows = [];
		foreach ($groups as $group) {
			$rows[] = [
				'user_group_uuid' => uuid(),
				'domain_uuid' => $this->domain_uuid,
				'group_name' => $group['group_name'],
				'group_uuid' => $group['group_uuid'],
				'user_uuid' => $user_uuid,
			];
		}
		return $rows;
	}

	/**
	 * The user's group memberships: group_uuid => user_group_uuid, group_uuid, group_name, group_level
	 */
	private function memberships(string $user_uuid): array {
		$sql = "select ug.user_group_uuid, ug.group_uuid, coalesce(g.group_name, ug.group_name) as group_name, g.group_level ";
		$sql .= "from v_user_groups as ug left join v_groups as g on g.group_uuid = ug.group_uuid ";
		$sql .= "where ug.user_uuid = :user_uuid ";
		$sql .= "order by group_name asc ";
		$rows = $this->database->select($sql, ['user_uuid' => $user_uuid], 'all');
		$memberships = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			$memberships[(string)$row['group_uuid']] = $row;
		}
		return $memberships;
	}

	/**
	 * Highest group level of user u, as view_users calculates it.
	 */
	private function level_sql(): string {
		return "select max(g.group_level) from v_user_groups as ug, v_groups as g where ug.group_uuid = g.group_uuid and ug.user_uuid = u.user_uuid";
	}

	private function columns(): string {
		return "u.user_uuid, u.domain_uuid, u.contact_uuid, (u.api_key is not null and u.api_key <> '') as api_key_set, "
			. "u.add_user, u.add_date, u.insert_date, u.update_date, "
			. "u.username, u.user_email, u.user_type, u.user_enabled";
	}

	private function output(array $row): array {
		$row['api_key_set'] = !empty($row['api_key_set']);
		$row['groups'] = array_values(array_column($this->memberships($row['user_uuid']), 'group_name'));
		return $row;
	}

	private function find(string $id): array {
		$sql = "select " . $this->columns() . " from v_users as u ";
		$sql .= "where u.domain_uuid = :domain_uuid and u.user_uuid = :user_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'user_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'User not found.');
		}
		$this->check_target($id);
		return $this->output($row);
	}

	/**
	 * Validate the request body.
	 *
	 * @return array [fields to save, password or null, groups (group_uuid => row) or null
	 *               when "groups" was not sent, whether to generate an API key]
	 */
	private function input(): array {
		$body = $this->request->body;
		$has_password = array_key_exists('password', $body);
		$password = $body['password'] ?? null;
		$has_groups = array_key_exists('groups', $body);
		$groups_body = $body['groups'] ?? null;
		$has_generate = array_key_exists('generate_api_key', $body);
		$generate_api_key = $body['generate_api_key'] ?? null;
		$has_api_key = array_key_exists('api_key', $body);
		unset($body['password'], $body['groups'], $body['generate_api_key'], $body['api_key']);

		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);

		if ($has_api_key) {
			$errors['api_key'] = "Cannot be set. Send 'generate_api_key': true to create a new key.";
		}

		//username, in the format the users > username_format setting asks for
		if (isset($input['username']) && $input['username'] !== '') {
			$format = $this->settings->get('users', 'username_format', 'any');
			if ($format === 'email' && !valid_email($input['username'])) {
				$errors['username'] = 'Must be an email address.';
			}
			if ($format === 'no_email' && valid_email($input['username'])) {
				$errors['username'] = 'Must not be an email address.';
			}
		}
		if (isset($input['user_email']) && $input['user_email'] !== '' && !valid_email($input['user_email'])) {
			$errors['user_email'] = 'Must be a valid email address.';
		}
		if (isset($input['user_type']) && $input['user_type'] !== '' && !in_array($input['user_type'], self::types, true)) {
			$errors['user_type'] = 'Must be one of: ' . implode(', ', self::types) . '.';
		}

		//password, with the strength the users > password_* settings ask for
		if ($has_password) {
			if (!permission_exists('user_password')) {
				throw new api_exception(403, 'forbidden', "Setting 'password' requires the 'user_password' permission.");
			}
			if (!is_string($password) || $password === '' || strlen($password) > 255) {
				$errors['password'] = 'Must be a string of 1 to 255 characters.';
				$password = null;
			}
			else {
				$missing = [];
				$length = $this->settings->get('users', 'password_length', 12);
				if (!empty($length) && is_numeric($length) && $length != 0 && strlen($password) < $length) {
					$missing[] = 'at least ' . (int)$length . ' characters';
				}
				if ($this->settings->get('users', 'password_number', false) && !preg_match('/(?=.*[\d])/', $password)) {
					$missing[] = 'a number';
				}
				if ($this->settings->get('users', 'password_lowercase', false) && !preg_match('/(?=.*[a-z])/', $password)) {
					$missing[] = 'a lowercase letter';
				}
				if ($this->settings->get('users', 'password_uppercase', false) && !preg_match('/(?=.*[A-Z])/', $password)) {
					$missing[] = 'an uppercase letter';
				}
				if ($this->settings->get('users', 'password_special', false) && !preg_match('/(?=.*[\W])/', $password)) {
					$missing[] = 'a special character';
				}
				if (!empty($missing)) {
					$errors['password'] = 'Must have ' . implode(', ', $missing) . '.';
				}
			}
		}

		//api key
		if ($has_generate) {
			if (!is_bool($generate_api_key)) {
				$errors['generate_api_key'] = 'Must be true or false.';
			}
			elseif ($generate_api_key) {
				$this->require_permission('api_key');
			}
		}

		//groups, by name; a group of the domain is chosen before a global group with the same name
		$groups = null;
		if ($has_groups) {
			if (!is_array($groups_body) || !array_is_list($groups_body)) {
				$errors['groups'] = 'Must be a list of group names.';
			}
			else {
				$sql = "select group_uuid, group_name, group_level from v_groups ";
				$sql .= "where (domain_uuid = :domain_uuid or domain_uuid is null) ";
				$sql .= "order by domain_uuid asc nulls first, group_name asc ";
				$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid], 'all');
				$available = [];
				foreach (is_array($rows) ? $rows : [] as $row) {
					$available[(string)$row['group_name']] = $row;
				}
				$groups = [];
				foreach ($groups_body as $i => $name) {
					if (!is_string($name) || $name === '') {
						$errors["groups[$i]"] = 'Must be a group name.';
					}
					elseif (!isset($available[$name])) {
						$errors["groups[$i]"] = 'Unknown group.';
					}
					else {
						$groups[(string)$available[$name]['group_uuid']] = $available[$name];
					}
				}
			}
		}

		$this->stop_on_errors($errors);
		return [$input, $has_password ? $password : null, $groups, $generate_api_key === true];
	}

}

?>
