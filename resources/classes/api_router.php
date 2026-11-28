<?php

/**
 * Maps /v1/<resource>[/<uuid>] to a resource class.
 *
 *   GET    /v1/<resource>          index()
 *   POST   /v1/<resource>          create()
 *   GET    /v1/<resource>/<uuid>   show()
 *   PUT    /v1/<resource>/<uuid>   update()   (PATCH is the same)
 *   DELETE /v1/<resource>/<uuid>   delete()
 *
 * Some resources have something more under a record, such as its audio file:
 *   GET    /v1/<resource>/<uuid>/<name>   member_get($id, $name)
 *   POST   /v1/<resource>/<uuid>/<name>   member_post($id, $name)
 */
class api_router {

	const version = 'v1';

	/**
	 * Resource name => class. To add an endpoint, create a class that extends
	 * api_resource in resources/classes and register it here.
	 */
	const resources = [
		'domains' => 'api_domains',
		'users' => 'api_users',
		'extensions' => 'api_extensions',
		'voicemails' => 'api_voicemails',
		'voicemail_messages' => 'api_voicemail_messages',
		'voicemail_greetings' => 'api_voicemail_greetings',
		'devices' => 'api_devices',
		'device_profiles' => 'api_device_profiles',
		'device_templates' => 'api_device_templates',
		'gateways' => 'api_gateways',
		'outbound_routes' => 'api_outbound_routes',
		'bridges' => 'api_bridges',
		'destinations' => 'api_destinations',
		'call_block' => 'api_call_block',
		'ring_groups' => 'api_ring_groups',
		'paging_groups' => 'api_paging_groups',
		'recordings' => 'api_recordings',
		'music_on_hold' => 'api_music_on_hold',
		'phrases' => 'api_phrases',
		'ivr_menus' => 'api_ivr_menus',
		'time_conditions' => 'api_time_conditions',
		'call_flows' => 'api_call_flows',
		'fax' => 'api_fax',
		'conferences' => 'api_conferences',
		'conference_centers' => 'api_conference_centers',
		'conference_rooms' => 'api_conference_rooms',
		'call_center_queues' => 'api_call_center_queues',
		'call_center_agents' => 'api_call_center_agents',
		'call_records' => 'api_call_records',
		'call_recordings' => 'api_call_recordings',
		'active_calls' => 'api_active_calls',
		'calls' => 'api_calls',
		'call_broadcasts' => 'api_call_broadcasts',
	];

	private $database;
	private $settings;
	private $context;

	public function __construct(database $database, settings $settings, array $context) {
		$this->database = $database;
		$this->settings = $settings;
		$this->context = $context;
	}

	public function dispatch(api_request $request): void {
		$segments = $request->segments;

		//version
		if (array_shift($segments) !== self::version) {
			throw new api_exception(404, 'not_found', 'Unknown API version. Use /' . self::version . '/.');
		}

		//list the resources
		if (empty($segments)) {
			if ($request->method !== 'GET') {
				throw new api_exception(405, 'method_not_allowed', 'Method not allowed.');
			}
			api_response::data([
				'version' => self::version,
				'domain_uuid' => $this->context['domain_uuid'],
				'domain_name' => $this->context['domain_name'],
				'username' => $this->context['username'],
				'resources' => array_keys(self::resources),
			]);
		}

		//find the resource
		$name = array_shift($segments);
		$id = array_shift($segments);
		$member = array_shift($segments);
		if (!isset(self::resources[$name]) || !empty($segments)) {
			throw new api_exception(404, 'not_found', 'Resource not found.');
		}
		if ($id !== null && !is_uuid($id)) {
			throw new api_exception(404, 'not_found', 'Resource not found.');
		}
		if ($member !== null && !preg_match('/^[a-z][a-z0-9_]{0,31}$/', $member)) {
			throw new api_exception(404, 'not_found', 'Resource not found.');
		}
		$class = self::resources[$name];
		$resource = new $class($this->database, $this->settings, $this->context, $request);

		//call the method
		$method = $request->method;
		if ($member !== null) {
			if ($method === 'GET') { $resource->member_get($id, $member); }
			if ($method === 'POST') { $resource->member_post($id, $member); }
		}
		elseif ($id === null) {
			if ($method === 'GET') { $resource->index(); }
			if ($method === 'POST') { $resource->create(); }
		}
		else {
			if ($method === 'GET') { $resource->show($id); }
			if ($method === 'PUT' || $method === 'PATCH') { $resource->update($id); }
			if ($method === 'DELETE') { $resource->delete($id); }
		}
		throw new api_exception(405, 'method_not_allowed', 'Method not allowed.');
	}

}

?>
