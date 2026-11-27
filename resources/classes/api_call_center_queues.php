<?php

/**
 * /v1/call_center_queues
 *
 * A call center queue is an extension number that holds callers and offers
 * them to agents (see /v1/call_center_agents). Agents are assigned to a queue
 * with tiers.
 *
 *   POST /v1/call_center_queues
 *   {"queue_name": "Sales", "queue_extension": "400",
 *    "tiers": [{"call_center_agent_uuid": "...", "tier_level": 1, "tier_position": 1}]}
 *
 * Follows app/call_centers/call_center_queue_edit.php, including the dialplan
 * it creates for the queue's number, the tier removal of
 * call_center::delete_tiers(), the queue removal of
 * call_center::delete_queues() and the load / reload of
 * app/call_centers/cmd.php (the Reload button). The event socket commands
 * are listed above switch_commands().
 *
 * Not handled: copying queues, the call_center_all (all domains) view, and
 * save_call_center_xml() which writes callcenter.conf.xml for every domain
 * when the "switch > call_center" setting is used. That function is not
 * called; mod_callcenter gets its configuration from the XML handler.
 */
class api_call_center_queues extends api_resource {

	const app_name = 'call_center';
	const app_uuid = '95788e50-9500-079e-2807-fd530b0ea370';

	const strategies = [
		'ring-all', 'longest-idle-agent', 'round-robin', 'top-down', 'agent-with-least-talk-time',
		'agent-with-fewest-calls', 'sequentially-by-agent-order', 'sequentially-by-next-agent-order', 'random',
	];

	const time_base_scores = ['system', 'queue'];

	/**
	 * Writable fields: name => [type, permission needed to set it (null = none)]
	 */
	const fields = [
		'queue_name' => ['string', null],
		'queue_extension' => ['string', null],
		'queue_greeting' => ['string', null],
		'queue_language' => ['string', null],
		'queue_dialect' => ['string', null],
		'queue_voice' => ['string', null],
		'queue_strategy' => ['string', null],
		'queue_moh_sound' => ['string', null],
		'queue_limit' => ['integer', null],
		'queue_time_base_score' => ['string', null],
		'queue_time_base_score_sec' => ['integer', null],
		'queue_max_wait_time' => ['integer', null],
		'queue_max_wait_time_with_no_agent' => ['integer', null],
		'queue_max_wait_time_with_no_agent_time_reached' => ['integer', null],
		'queue_timeout_action' => ['string', null],
		'queue_tier_rules_apply' => ['boolean', null],
		'queue_tier_rule_wait_second' => ['integer', null],
		'queue_tier_rule_wait_multiply_level' => ['boolean', null],
		'queue_tier_rule_no_agent_no_wait' => ['boolean', null],
		'queue_discard_abandoned_after' => ['integer', null],
		'queue_abandoned_resume_allowed' => ['boolean', null],
		'queue_cid_prefix' => ['string', null],
		'queue_outbound_caller_id_name' => ['string', 'call_center_outbound_caller_id_name'],
		'queue_outbound_caller_id_number' => ['string', 'call_center_outbound_caller_id_number'],
		'queue_announce_position' => ['boolean', 'call_center_announce_position'],
		'queue_announce_sound' => ['string', 'call_center_announce_sound'],
		'queue_announce_frequency' => ['integer', 'call_center_announce_frequency'],
		'queue_cc_exit_keys' => ['string', null],
		'queue_email_address' => ['string', 'call_center_email_address'],
		'queue_context' => ['string', 'call_center_queue_context'],
		'queue_description' => ['string', null],
	];

	const read_only = [
		'call_center_queue_uuid', 'domain_uuid', 'dialplan_uuid', 'queue_record_template',
		'insert_date', 'update_date',
	];

	const tier_fields = [
		'call_center_agent_uuid' => ['string', null],
		'tier_level' => ['integer', null],
		'tier_position' => ['integer', null],
	];

	/**
	 * GET /v1/call_center_queues?limit=50&offset=0&search=
	 */
	public function index(): void {
		$this->require_permission('call_center_queue_view');

		$limit = $this->request->query_int('limit', 50, 1, 500);
		$offset = $this->request->query_int('offset', 0, 0, PHP_INT_MAX);

		$where = "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $this->domain_uuid;
		$search = $this->request->query['search'] ?? '';
		if (is_string($search) && $search !== '') {
			$where .= "and (lower(queue_name) like :search or queue_extension like :search or lower(queue_description) like :search) ";
			$parameters['search'] = '%' . strtolower($search) . '%';
		}

		$total = (int)$this->database->select("select count(*) from v_call_center_queues " . $where, $parameters, 'column');
		$sql = "select " . $this->columns() . " from v_call_center_queues " . $where;
		$sql .= "order by queue_extension asc, call_center_queue_uuid asc ";
		$sql .= "limit " . $limit . " offset " . $offset;
		$rows = $this->database->select($sql, $parameters, 'all');
		$rows = is_array($rows) ? $rows : [];
		foreach ($rows as &$row) {
			$row = $this->output($row);
		}

		api_response::collection($rows, $total, $limit, $offset);
	}

	/**
	 * GET /v1/call_center_queues/<uuid>
	 */
	public function show(string $id): void {
		$this->require_permission('call_center_queue_view');
		api_response::data($this->output($this->find($id)));
	}

	/**
	 * POST /v1/call_center_queues
	 * "queue_timeout_action" is where the call goes when it leaves the queue
	 * unanswered, in the form the GUI uses, for example
	 * "transfer:*99101 XML <domain>" for voicemail.
	 */
	public function create(): void {
		$this->require_permission('call_center_queue_add');
		[$input, $tiers, $record_enabled, $reload] = $this->input(null);

		$errors = [];
		foreach (['queue_name', 'queue_extension'] as $name) {
			if (!isset($input[$name]) || $input[$name] === '') {
				$errors[$name] = 'Required.';
			}
		}
		$this->stop_on_errors($errors);

		//enforce the domain's call center queue limit
		$limit = $this->settings->get('limit', 'call_center_queues', null);
		if ($limit !== null && $limit !== '') {
			$sql = "select count(*) from v_call_center_queues where domain_uuid = :domain_uuid ";
			if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid], 'column') >= (int)$limit) {
				throw new api_exception(409, 'limit_reached', 'The domain has reached its limit of ' . (int)$limit . ' call center queues.');
			}
		}
		$this->check_unique($input['queue_extension'], null);

		//build the record with the defaults of the page
		$record = $input + [
			'queue_greeting' => '',
			'queue_language' => '',
			'queue_dialect' => '',
			'queue_voice' => '',
			'queue_strategy' => 'longest-idle-agent',
			'queue_moh_sound' => '$${hold_music}',
			'queue_limit' => '',
			'queue_time_base_score' => 'system',
			'queue_time_base_score_sec' => '',
			'queue_max_wait_time' => '0',
			'queue_max_wait_time_with_no_agent' => '90',
			'queue_max_wait_time_with_no_agent_time_reached' => '30',
			'queue_timeout_action' => '',
			'queue_tier_rules_apply' => 'false',
			'queue_tier_rule_wait_second' => '30',
			'queue_tier_rule_wait_multiply_level' => 'true',
			'queue_tier_rule_no_agent_no_wait' => 'true',
			'queue_discard_abandoned_after' => '900',
			'queue_abandoned_resume_allowed' => 'false',
			'queue_cid_prefix' => '',
			'queue_cc_exit_keys' => '',
			'queue_context' => $this->domain_name,
			'queue_description' => '',
		];
		$record['queue_record_template'] = $record_enabled === true ? $this->record_template() : '';
		$record['call_center_queue_uuid'] = uuid();
		$record['dialplan_uuid'] = uuid();
		$record['domain_uuid'] = $this->domain_uuid;

		$this->store($record, $record, null, $tiers ?? [], $reload);
		api_response::data($this->output($this->find($record['call_center_queue_uuid'])), 201);
	}

	/**
	 * PUT or PATCH /v1/call_center_queues/<uuid>
	 * Only the fields that are sent are changed. If "tiers" is sent it
	 * replaces all of the queue's tiers.
	 */
	public function update(string $id): void {
		$this->require_permission('call_center_queue_edit');
		$before = $this->find($id);
		[$input, $tiers, $record_enabled, $reload] = $this->input($before);
		if (empty($input) && $tiers === null && $record_enabled === null && !$reload) {
			throw new api_exception(422, 'validation_failed', 'No fields to update.');
		}

		$errors = [];
		foreach (['queue_name', 'queue_extension'] as $name) {
			if (array_key_exists($name, $input) && $input[$name] === '') {
				$errors[$name] = 'Cannot be empty.';
			}
		}
		$this->stop_on_errors($errors);
		if (isset($input['queue_extension']) && $input['queue_extension'] !== $before['queue_extension']) {
			$this->check_unique($input['queue_extension'], $id);
		}

		//the fields to save
		$record = $input;
		if ($record_enabled !== null) {
			$record['queue_record_template'] = $record_enabled ? $this->record_template() : '';
		}
		$record['call_center_queue_uuid'] = $id;
		$record['dialplan_uuid'] = is_uuid($before['dialplan_uuid']) ? $before['dialplan_uuid'] : uuid();
		$record['domain_uuid'] = $this->domain_uuid;
		$record['queue_context'] = $input['queue_context'] ?? (!empty($before['queue_context']) ? $before['queue_context'] : $this->domain_name);

		//the dialplan is rebuilt from the whole record
		$complete = $record;
		foreach (['queue_name', 'queue_extension', 'queue_greeting', 'queue_language', 'queue_dialect', 'queue_voice', 'queue_limit', 'queue_time_base_score_sec', 'queue_timeout_action', 'queue_cid_prefix', 'queue_cc_exit_keys', 'queue_description'] as $name) {
			if (!array_key_exists($name, $complete)) {
				$complete[$name] = (string)($before[$name] ?? '');
			}
		}

		$this->store($record, $complete, $before, $tiers, $reload);
		api_response::data($this->output($this->find($id)));
	}

	/**
	 * DELETE /v1/call_center_queues/<uuid>
	 * Removes the queue with its tiers and dialplan, and unloads it from
	 * mod_callcenter. Follows call_center::delete_queues().
	 */
	public function delete(string $id): void {
		$this->require_permission('call_center_queue_delete');
		$row = $this->find($id);

		//build the delete array
		$array['call_center_queues'][0]['call_center_queue_uuid'] = $id;
		$array['call_center_queues'][0]['domain_uuid'] = $this->domain_uuid;
		$array['call_center_tiers'][0]['call_center_queue_uuid'] = $id;
		$array['call_center_tiers'][0]['domain_uuid'] = $this->domain_uuid;
		$temporary = ['call_center_tier_delete'];
		$queue_id = $this->queue_id($row['queue_extension']);
		if ($queue_id !== null) {
			//tiers saved by old versions have the queue name and no queue uuid
			$array['call_center_tiers'][1]['queue_name'] = $queue_id;
			$array['call_center_tiers'][1]['domain_uuid'] = $this->domain_uuid;
		}
		if (is_uuid($row['dialplan_uuid'])) {
			$array['dialplans'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplans'][0]['domain_uuid'] = $this->domain_uuid;
			$array['dialplan_details'][0]['dialplan_uuid'] = $row['dialplan_uuid'];
			$array['dialplan_details'][0]['domain_uuid'] = $this->domain_uuid;
			$temporary[] = 'dialplan_delete';
			$temporary[] = 'dialplan_detail_delete';
		}

		//delete the queue in the switch
		if ($queue_id !== null) {
			$this->switch_commands(['callcenter_config queue unload ' . $queue_id]);
		}

		$this->delete_rows($array, $temporary, self::app_name, self::app_uuid);

		$sql = "select count(*) from v_call_center_queues where call_center_queue_uuid = :call_center_queue_uuid ";
		if ((int)$this->database->select($sql, ['call_center_queue_uuid' => $id], 'column') !== 0) {
			throw new api_exception(500, 'delete_failed', 'The call center queue could not be deleted.');
		}

		$this->clear_cache([$row['queue_context']]);
		api_response::send(204);
	}

	/**
	 * Save the queue with its tiers and dialplan, then tell FreeSWITCH.
	 *
	 * @param array      $record   The fields to save
	 * @param array      $complete The whole queue, for the dialplan
	 * @param array|null $before   The queue before the change, null when it is new
	 * @param array|null $tiers    The new list of tiers, null to leave the tiers as they are
	 * @param bool       $reload   Load or reload the queue in mod_callcenter
	 */
	private function store(array $record, array $complete, ?array $before, ?array $tiers, bool $reload): void {
		$queue_uuid = $record['call_center_queue_uuid'];

		//work out which tiers are added, changed and removed
		$added = $changed = $removed = [];
		if ($tiers !== null) {
			$existing = [];
			if ($before !== null) {
				foreach ($this->tiers($queue_uuid) as $row) {
					$existing[$row['call_center_agent_uuid']][] = $row;
				}
			}
			foreach ($tiers as $tier) {
				$agent_uuid = $tier['call_center_agent_uuid'];
				$tier['domain_uuid'] = $this->domain_uuid;
				if (!empty($existing[$agent_uuid])) {
					$row = array_shift($existing[$agent_uuid]);
					$tier['call_center_tier_uuid'] = $row['call_center_tier_uuid'];
					if ((int)$row['tier_level'] !== (int)$tier['tier_level'] || (int)$row['tier_position'] !== (int)$tier['tier_position']) {
						$changed[] = $tier;
					}
				}
				else {
					$tier['call_center_tier_uuid'] = uuid();
					$added[] = $tier;
				}
			}
			foreach ($existing as $rows) {
				foreach ($rows as $row) {
					$removed[] = $row;
				}
			}
			if (!empty($added)) { $this->require_permission('call_center_tier_add'); }
			if (!empty($changed)) { $this->require_permission('call_center_tier_edit'); }
			if (!empty($removed)) { $this->require_permission('call_center_tier_delete'); }
			foreach (array_merge($added, $changed) as $tier) {
				$record['call_center_tiers'][] = $tier;
			}
		}

		//the recording path of the greeting
		$greeting = trim((string)$complete['queue_greeting']);
		if ($greeting !== '') {
			$path = $this->settings->get('switch', 'recordings', '') . '/' . $this->domain_name . '/' . $greeting;
			if (strpos($greeting, '/') === false && file_exists($path)) {
				$greeting = $path;
			}
		}

		//variables to export to the agent's call leg
		$export_variables = 'call_center_queue_uuid,sip_h_Alert-Info,sound_prefix';
		$export_setting = $this->settings->get('call_center', 'export_vars', []);
		foreach (is_array($export_setting) ? $export_setting : [] as $export_variable) {
			if (is_string($export_variable) && preg_match('/^[A-Za-z0-9_\-]+$/', $export_variable)) {
				$export_variables .= ',' . $export_variable;
			}
		}

		//set the default language, dialect and voice
		$language = (string)$complete['queue_language'];
		$dialect = (string)$complete['queue_dialect'];
		$voice = (string)$complete['queue_voice'];
		if ($language === '' && $dialect === '' && $voice === '') {
			$language = 'en';
			$dialect = 'us';
			$voice = 'callie';
		}

		//where the call goes when it leaves the queue
		$timeout_app = $timeout_data = '';
		if (strpos((string)$complete['queue_timeout_action'], ':') !== false) {
			[$timeout_app, $timeout_data] = explode(':', $complete['queue_timeout_action'], 2);
		}

		//build the xml dialplan
		$extension = $this->xml_attribute($complete['queue_extension']);
		$xml = "<extension name=\"" . $this->xml_attribute($complete['queue_name']) . "\" continue=\"\" uuid=\"" . $this->xml_attribute($record['dialplan_uuid']) . "\">\n";
		if (!empty($complete['queue_limit'])) {
			$xml .= "	<condition field=\"destination_number\" expression=\"^(callcenter\+)?" . $extension . "$\" break=\"on-false\">\n";
			$xml .= "		<action application=\"limit\" data=\"hash inbound \${destination_number} " . $this->xml_attribute($complete['queue_limit']) . " !NORMAL_CIRCUIT_CONGESTION\"/>\n";
			$xml .= "	</condition>\n";
		}
		$xml .= "	<condition field=\"destination_number\" expression=\"^([^#]+#)(.*)\$\" break=\"never\">\n";
		$xml .= "		<action application=\"set\" data=\"caller_id_name=\$2\"/>\n";
		$xml .= "	</condition>\n";
		$xml .= "	<condition field=\"destination_number\" expression=\"^(callcenter\+)?" . $extension . "$\">\n";
		$xml .= "		<action application=\"answer\" data=\"\"/>\n";
		$xml .= "		<action application=\"set\" data=\"sound_prefix=" . $this->settings->get('switch', 'sounds', '') . '/' . $this->xml_attribute($language) . "/" . $this->xml_attribute($dialect) . "/" . $this->xml_attribute($voice) . "\"/>\n";
		$xml .= "		<action application=\"set\" data=\"call_center_queue_uuid=" . $this->xml_attribute($queue_uuid) . "\"/>\n";
		$xml .= "		<action application=\"set\" data=\"queue_extension=" . $extension . "\"/>\n";
		$xml .= "		<action application=\"set\" data=\"cc_export_vars=\${cc_export_vars}," . $export_variables . "\"/>\n";
		$xml .= "		<action application=\"set\" data=\"hangup_after_bridge=true\"/>\n";
		if (!empty($complete['queue_time_base_score_sec'])) {
			$xml .= "		<action application=\"set\" data=\"cc_base_score=" . $this->xml_attribute($complete['queue_time_base_score_sec']) . "\"/>\n";
		}
		if ($greeting !== '') {
			$xml .= "		<action application=\"sleep\" data=\"1000\"/>\n";
			$greeting_array = explode(':', $greeting);
			if (count($greeting_array) == 1) {
				$xml .= "		<action application=\"playback\" data=\"" . $this->xml_attribute($greeting) . "\"/>\n";
			}
			elseif (in_array($greeting_array[0], ['say', 'tone_stream', 'phrase'], true)) {
				$xml .= "		<action application=\"" . $this->xml_attribute($greeting_array[0]) . "\" data=\"" . $this->xml_attribute($greeting_array[1]) . "\"/>\n";
			}
		}
		if (!empty($complete['queue_cid_prefix'])) {
			$xml .= "		<action application=\"set\" data=\"effective_caller_id_name=" . $this->xml_attribute($complete['queue_cid_prefix']) . "#\${caller_id_name}\"/>\n";
		}
		$xml .= "		<action application=\"set\" data=\"cc_exit_keys=" . $this->xml_attribute((string)$complete['queue_cc_exit_keys']) . "\"/>\n";
		$xml .= "		<action application=\"callcenter\" data=\"" . $extension . "@" . $this->xml_attribute($this->domain_name) . "\"/>\n";
		if ($timeout_app !== '') {
			$xml .= "		<action application=\"" . $this->xml_attribute($timeout_app) . "\" data=\"" . $this->xml_attribute($timeout_data) . "\"/>\n";
		}
		$xml .= "	</condition>\n";
		$xml .= "</extension>\n";

		$dialplan = [
			'domain_uuid' => $this->domain_uuid,
			'dialplan_uuid' => $record['dialplan_uuid'],
			'dialplan_name' => $complete['queue_name'],
			'dialplan_number' => $complete['queue_extension'],
			'dialplan_context' => $record['queue_context'],
			'dialplan_continue' => 'false',
			'dialplan_xml' => $xml,
			'dialplan_order' => '230',
			'dialplan_enabled' => 'true',
			'dialplan_description' => $complete['queue_description'],
			'app_uuid' => self::app_uuid,
		];

		//save, with temporary permissions for the dialplan as the GUI does
		$permissions = permissions::new();
		$permissions->add('dialplan_add', 'temp');
		$permissions->add('dialplan_edit', 'temp');
		try {
			$this->save(['call_center_queues' => [$record], 'dialplans' => [$dialplan]], self::app_name, self::app_uuid);
		}
		finally {
			$permissions->delete('dialplan_add', 'temp');
			$permissions->delete('dialplan_edit', 'temp');
		}

		//delete the tiers that are no longer in the list
		if (!empty($removed)) {
			$array = [];
			foreach ($removed as $row) {
				$array['call_center_tiers'][] = ['call_center_tier_uuid' => $row['call_center_tier_uuid'], 'domain_uuid' => $this->domain_uuid];
			}
			$this->delete_rows($array, [], self::app_name, self::app_uuid);
		}

		//clear the cache
		$this->clear_cache([$record['queue_context'], $before['queue_context'] ?? null]);

		//tell mod_callcenter
		$commands = [];
		$queue_id = $this->queue_id($complete['queue_extension']);
		$queue_id_before = $before !== null ? $this->queue_id($before['queue_extension']) : null;
		foreach ($removed as $row) {
			$tier_queue_id = $queue_id_before ?? $queue_id;
			if ($tier_queue_id !== null && is_uuid($row['call_center_agent_uuid'])) {
				$commands[] = 'callcenter_config tier del ' . $tier_queue_id . ' ' . $row['call_center_agent_uuid'];
			}
		}
		if ($queue_id !== null) {
			foreach ($added as $tier) {
				$commands[] = 'callcenter_config tier add ' . $queue_id . ' ' . $tier['call_center_agent_uuid'] . ' ' . (int)$tier['tier_level'] . ' ' . (int)$tier['tier_position'];
			}
			foreach (array_merge($added, $changed) as $tier) {
				$commands[] = 'callcenter_config tier set level ' . $queue_id . ' ' . $tier['call_center_agent_uuid'] . ' ' . (int)$tier['tier_level'];
				$commands[] = 'callcenter_config tier set position ' . $queue_id . ' ' . $tier['call_center_agent_uuid'] . ' ' . (int)$tier['tier_position'];
			}
		}
		if ($reload && $queue_id !== null) {
			$commands[] = 'reloadxml';
			if ($before === null) {
				$commands[] = 'callcenter_config queue load ' . $queue_id;
			}
			elseif ($queue_id_before !== null && $queue_id_before !== $queue_id) {
				$commands[] = 'callcenter_config queue unload ' . $queue_id_before;
				$commands[] = 'callcenter_config queue load ' . $queue_id;
			}
			else {
				$commands[] = 'callcenter_config queue reload ' . $queue_id;
			}
		}
		$this->switch_commands($commands);
	}

	/**
	 * Send commands to FreeSWITCH over the event socket. These are the
	 * commands this class can send, and where the GUI sends the same one:
	 *
	 *   callcenter_config tier del <extension>@<domain> <agent uuid>
	 *       call_center::delete_tiers() and call_center_queue_edit.php (a=delete)
	 *   callcenter_config tier add <extension>@<domain> <agent uuid> <level> <position>
	 *   callcenter_config tier set level <extension>@<domain> <agent uuid> <level>
	 *   callcenter_config tier set position <extension>@<domain> <agent uuid> <position>
	 *       call_center_queue_edit.php "add agent/tier to queue". The page
	 *       leaves the agent uuid out of "tier set position", which
	 *       mod_callcenter rejects; it is included here.
	 *   reloadxml
	 *   callcenter_config queue load|reload|unload <extension>@<domain>
	 *       cmd.php (the Reload button); only sent when "reload" is true
	 *   callcenter_config queue unload <extension>@<domain>
	 *       call_center::delete_queues()
	 *
	 * The extension is digits only, the domain name is checked by queue_id()
	 * and the agent uuids are checked with is_uuid().
	 */
	private function switch_commands(array $commands): void {
		if (empty($commands)) {
			return;
		}
		$event_socket = event_socket::create();
		if (!$event_socket->is_connected()) {
			error_log('api: event socket not connected; call center changes load when the queue is next loaded or reloaded');
			return;
		}
		foreach ($commands as $command) {
			if (preg_match('/[\x00-\x1f\x7f]/', $command)) {
				continue;
			}
			event_socket::api($command);
			usleep(200);
		}
	}

	/**
	 * The name mod_callcenter knows the queue by, <extension>@<domain>, or null
	 * when it is not safe to put in an event socket command.
	 */
	private function queue_id(?string $extension): ?string {
		if ($extension === null || !preg_match('/^[0-9]{1,32}$/', $extension) || !preg_match('/^[A-Za-z0-9._\-]+$/', $this->domain_name)) {
			return null;
		}
		return $extension . '@' . $this->domain_name;
	}

	/**
	 * The record template mod_callcenter uses when recording is enabled.
	 */
	private function record_template(): string {
		$template = $this->settings->get('switch', 'recordings', '') . '/' . $this->domain_name . '/archive/';
		$template .= $this->settings->get('call_center', 'record_name', "\${strftime(%Y)}/\${strftime(%b)}/\${strftime(%d)}/\${uuid}.\${record_ext}");
		return $template;
	}

	private function clear_cache(array $contexts): void {
		$cache = new cache($this->settings);
		$contexts[] = $this->domain_name;
		foreach (array_unique(array_filter($contexts)) as $context) {
			$cache->delete('dialplan:' . $context);
		}
		$cache->delete(gethostname() . ':configuration:callcenter.conf');
		$cache->delete('configuration:callcenter.conf');
	}

	private function columns(): string {
		return implode(', ', array_merge(self::read_only, array_keys(self::fields)));
	}

	private function find(string $id): array {
		$sql = "select " . $this->columns() . " from v_call_center_queues ";
		$sql .= "where domain_uuid = :domain_uuid and call_center_queue_uuid = :call_center_queue_uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'call_center_queue_uuid' => $id], 'row');
		if (empty($row) || !is_array($row)) {
			throw new api_exception(404, 'not_found', 'Call center queue not found.');
		}
		return $row;
	}

	/**
	 * The queue as it is returned to the client.
	 */
	private function output(array $row): array {
		$row['queue_announce_position'] = $row['queue_announce_position'] === 'true';
		$row['queue_record_enabled'] = !empty($row['queue_record_template']);
		if (permission_exists('call_center_tier_view')) {
			$row['tiers'] = $this->tiers($row['call_center_queue_uuid']);
		}
		return $row;
	}

	private function tiers(string $queue_uuid): array {
		$sql = "select t.call_center_tier_uuid, t.call_center_agent_uuid, a.agent_name, t.tier_level, t.tier_position ";
		$sql .= "from v_call_center_tiers as t left join v_call_center_agents as a on a.call_center_agent_uuid = t.call_center_agent_uuid ";
		$sql .= "where t.domain_uuid = :domain_uuid and t.call_center_queue_uuid = :call_center_queue_uuid ";
		$sql .= "order by t.tier_level asc, t.tier_position asc, a.agent_name asc ";
		$rows = $this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'call_center_queue_uuid' => $queue_uuid], 'all');
		return is_array($rows) ? $rows : [];
	}

	/**
	 * The number must not be used by an extension, a ring group or another
	 * call center queue in the domain.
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
			$sql = "select count(*) from v_call_center_queues where domain_uuid = :domain_uuid and queue_extension = :number ";
			if ($exclude_uuid !== null) {
				$sql .= "and call_center_queue_uuid <> :call_center_queue_uuid ";
				$parameters['call_center_queue_uuid'] = $exclude_uuid;
			}
			$in_use = (int)$this->database->select($sql, $parameters, 'column') !== 0;
		}
		if ($in_use) {
			throw new api_exception(409, 'conflict', "The number '$number' is already in use.");
		}
	}

	/**
	 * The values the GUI offers in a sound select.
	 *
	 * @param bool $announce True for the announce sound (recordings with their
	 *                       full path), false for the greeting
	 */
	private function sound_values(bool $announce): array {
		$sounds = new sounds(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
		if ($announce) {
			$sounds->sound_types = ['recordings'];
			$sounds->full_path = ['recordings'];
		}
		$values = [];
		foreach ($sounds->get() as $type => $rows) {
			if ($type === 'miscellaneous') {
				continue;
			}
			foreach ($rows as $row) {
				if (isset($row['value']) && $row['value'] !== '') {
					$values[] = (string)$row['value'];
				}
			}
		}
		return $values;
	}

	/**
	 * Validate the request body.
	 *
	 * @param array|null $before The queue before the change, null when it is new
	 *
	 * @return array [fields to save, tiers or null when "tiers" was not sent,
	 *               queue_record_enabled or null when it was not sent, reload]
	 */
	private function input(?array $before): array {
		$body = $this->request->body;
		$tiers_body = $body['tiers'] ?? null;
		$has_tiers = array_key_exists('tiers', $body);
		$record_enabled = $body['queue_record_enabled'] ?? null;
		$reload = $body['reload'] ?? false;
		unset($body['tiers'], $body['queue_record_enabled'], $body['reload']);

		$errors = [];
		$input = $this->convert($body, self::fields, self::read_only, $errors);

		if ($record_enabled !== null && !is_bool($record_enabled)) {
			$errors['queue_record_enabled'] = 'Must be true or false.';
		}
		if (!is_bool($reload)) {
			$errors['reload'] = 'Must be true or false.';
			$reload = false;
		}

		//a field that is sent back unchanged is not checked again
		$changed = function (string $name) use ($input, $before): bool {
			return isset($input[$name]) && $input[$name] !== '' && ($before === null || $input[$name] !== (string)($before[$name] ?? ''));
		};

		if (isset($input['queue_extension']) && $input['queue_extension'] !== '' && !preg_match('/^[0-9]{1,32}$/', $input['queue_extension'])) {
			$errors['queue_extension'] = 'May only contain digits.';
		}
		if (isset($input['queue_strategy']) && !in_array($input['queue_strategy'], self::strategies, true)) {
			$errors['queue_strategy'] = 'Must be one of: ' . implode(', ', self::strategies) . '.';
		}
		if (isset($input['queue_time_base_score']) && !in_array($input['queue_time_base_score'], self::time_base_scores, true)) {
			$errors['queue_time_base_score'] = 'Must be one of: ' . implode(', ', self::time_base_scores) . '.';
		}
		foreach (['queue_tier_rules_apply', 'queue_tier_rule_wait_multiply_level', 'queue_tier_rule_no_agent_no_wait', 'queue_abandoned_resume_allowed', 'queue_announce_position'] as $name) {
			if (isset($input[$name]) && $input[$name] === '') {
				$errors[$name] = 'Must be true or false.';
			}
		}
		if (isset($input['queue_cc_exit_keys']) && !preg_match('/^[0-9*#]*$/', $input['queue_cc_exit_keys'])) {
			$errors['queue_cc_exit_keys'] = 'May only contain digits, * and #.';
		}
		if (isset($input['queue_context']) && !preg_match('/^[A-Za-z0-9._\-]+$/', $input['queue_context'])) {
			$errors['queue_context'] = 'Required. May only contain letters, digits, dot, dash and underscore.';
		}
		if ($changed('queue_email_address')) {
			foreach (preg_split('/[,;]\s*/', $input['queue_email_address']) as $address) {
				if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
					$errors['queue_email_address'] = 'Must be an email address.';
				}
			}
		}

		//remove invalid characters
		if (isset($input['queue_cid_prefix'])) {
			$input['queue_cid_prefix'] = str_replace(':', '-', $input['queue_cid_prefix']);
			$input['queue_cid_prefix'] = str_replace(['"', '@', '\\', '/'], '', $input['queue_cid_prefix']);
		}

		//language, dialect and voice of the sounds
		if (isset($input['queue_language']) || isset($input['queue_dialect']) || isset($input['queue_voice'])) {
			$parts = [];
			foreach (['queue_language', 'queue_dialect', 'queue_voice'] as $name) {
				$parts[$name] = $input[$name] ?? (string)($before[$name] ?? '');
				if ($parts[$name] !== '' && !preg_match('/^[A-Za-z0-9_\-]{1,32}$/', $parts[$name])) {
					$errors[$name] = 'May only contain letters, digits, dash and underscore.';
				}
			}
			$empty = count(array_filter($parts, function ($value) { return $value === ''; }));
			if ($empty !== 0 && $empty !== 3) {
				$errors['queue_language'] = 'Set queue_language, queue_dialect and queue_voice together, or leave all three empty.';
			}
			elseif ($empty === 0 && !isset($errors['queue_language']) && !isset($errors['queue_dialect']) && !isset($errors['queue_voice'])) {
				if (!is_dir($this->settings->get('switch', 'sounds', '') . '/' . implode('/', $parts))) {
					$errors['queue_language'] = "The sounds for '" . implode('/', $parts) . "' are not installed.";
				}
			}
		}

		//sounds and music
		if ($changed('queue_greeting') && !in_array($input['queue_greeting'], $this->sound_values(false), true)) {
			$errors['queue_greeting'] = 'Must be a recording, phrase or sound of the domain, as the GUI lists them.';
		}
		if ($changed('queue_announce_sound') && !in_array($input['queue_announce_sound'], $this->sound_values(true), true)) {
			$errors['queue_announce_sound'] = 'Must be the full path of a recording of the domain, as the GUI lists them.';
		}
		if ($changed('queue_moh_sound') && $input['queue_moh_sound'] !== '$${hold_music}') {
			$ringbacks = new ringbacks(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid, 'username' => $this->context['username'] ?? '']);
			if (!@$ringbacks->valid($input['queue_moh_sound'])) {
				$errors['queue_moh_sound'] = 'Must be "$${hold_music}" or a music on hold, recording, ringtone, tone or stream value, as the GUI lists them.';
			}
		}

		//where the call goes when it leaves the queue
		if ($changed('queue_timeout_action')) {
			$validator = new destinations(['database' => $this->database, 'settings' => $this->settings, 'domain_uuid' => $this->domain_uuid, 'domain_name' => $this->domain_name, 'user_uuid' => $this->user_uuid]);
			if (strpos($input['queue_timeout_action'], ':') === false) {
				$errors['queue_timeout_action'] = "Must be in the form 'app:data', for example 'transfer:101 XML " . $this->domain_name . "'.";
			}
			elseif (!$validator->valid($input['queue_timeout_action'])) {
				$errors['queue_timeout_action'] = 'Not a destination this user may route calls to in this domain.';
			}
		}

		//tiers
		$tiers = null;
		if ($has_tiers) {
			if (!is_array($tiers_body) || !array_is_list($tiers_body)) {
				$errors['tiers'] = 'Must be a list.';
			}
			else {
				$tiers = [];
				$agent_uuids = [];
				foreach ($tiers_body as $i => $tier_body) {
					if (!is_array($tier_body) || array_is_list($tier_body)) {
						$errors["tiers[$i]"] = 'Must be an object.';
						continue;
					}
					$tier_errors = [];
					$tier = $this->convert($tier_body, self::tier_fields, ['call_center_tier_uuid', 'agent_name'], $tier_errors);
					foreach ($tier_errors as $name => $message) {
						$errors["tiers[$i].$name"] = $message;
					}
					$tier += ['tier_level' => '0', 'tier_position' => '0'];
					foreach (['tier_level', 'tier_position'] as $name) {
						if (!isset($tier_errors[$name]) && !preg_match('/^[0-9]$/', $tier[$name])) {
							$errors["tiers[$i].$name"] = 'Must be a whole number from 0 to 9.';
						}
					}
					if (!isset($tier['call_center_agent_uuid']) || !is_uuid($tier['call_center_agent_uuid'])) {
						$errors["tiers[$i].call_center_agent_uuid"] = 'Required. Must be the uuid of a call center agent.';
						continue;
					}
					$tier['call_center_agent_uuid'] = strtolower($tier['call_center_agent_uuid']);
					if (in_array($tier['call_center_agent_uuid'], $agent_uuids, true)) {
						$errors["tiers[$i].call_center_agent_uuid"] = 'The agent is in the list more than once.';
						continue;
					}
					$sql = "select count(*) from v_call_center_agents where domain_uuid = :domain_uuid and call_center_agent_uuid = :call_center_agent_uuid ";
					if ((int)$this->database->select($sql, ['domain_uuid' => $this->domain_uuid, 'call_center_agent_uuid' => $tier['call_center_agent_uuid']], 'column') === 0) {
						$errors["tiers[$i].call_center_agent_uuid"] = 'Not a call center agent in this domain.';
						continue;
					}
					$agent_uuids[] = $tier['call_center_agent_uuid'];
					$tiers[] = $tier;
				}
			}
		}

		$this->stop_on_errors($errors);
		return [$input, $tiers, $record_enabled, $reload];
	}

}

?>
