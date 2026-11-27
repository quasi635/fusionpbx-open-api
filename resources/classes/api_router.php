<?php

/**
 * Maps /v1/<resource>[/<uuid>] to a resource class.
 *
 *   GET    /v1/<resource>          index()
 *   POST   /v1/<resource>          create()
 *   GET    /v1/<resource>/<uuid>   show()
 *   PUT    /v1/<resource>/<uuid>   update()   (PATCH is the same)
 *   DELETE /v1/<resource>/<uuid>   delete()
 */
class api_router {

	const version = 'v1';

	/**
	 * Resource name => class. To add an endpoint, create a class that extends
	 * api_resource in resources/classes and register it here.
	 */
	const resources = [
		'domains' => 'api_domains',
		'extensions' => 'api_extensions',
		'voicemails' => 'api_voicemails',
		'devices' => 'api_devices',
		'ring_groups' => 'api_ring_groups',
		'destinations' => 'api_destinations',
		'gateways' => 'api_gateways',
		'outbound_routes' => 'api_outbound_routes',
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
		if (!isset(self::resources[$name]) || !empty($segments)) {
			throw new api_exception(404, 'not_found', 'Resource not found.');
		}
		if ($id !== null && !is_uuid($id)) {
			throw new api_exception(404, 'not_found', 'Resource not found.');
		}
		$class = self::resources[$name];
		$resource = new $class($this->database, $this->settings, $this->context, $request);

		//call the method
		$method = $request->method;
		if ($id === null) {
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
