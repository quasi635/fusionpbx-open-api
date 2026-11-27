<?php

/*
	REST API front controller.

	nginx rewrites /app/api/<path> to /app/api/index.php?rewrite_uri=<path>
	(the "#REST api" rule in the stock FusionPBX nginx config).

	Every request is stateless: no session or cookie is created, and the
	caller is identified by an API key sent in a header.
*/

//do not start a session
	$no_session = true;

//includes files
	require_once dirname(__DIR__, 2) . '/resources/require.php';

//handle the request
	try {
		//parse the request
		$request = new api_request();

		//identify the caller
		$auth = new api_auth($database);
		$context = $auth->authenticate($request);

		//set the variables the FusionPBX classes and functions expect
		$domain_uuid = $context['domain_uuid'];
		$domain_name = $context['domain_name'];
		$user_uuid = $context['user_uuid'];
		$settings = $context['settings'];

		//legacy classes read these from the session array; this array is in
		//memory only because no session was started
		$_SESSION['domain_uuid'] = $domain_uuid;
		$_SESSION['domain_name'] = $domain_name;
		$_SESSION['domains'][$domain_uuid] = ['domain_uuid' => $domain_uuid, 'domain_name' => $domain_name];
		$_SESSION['context'] = $domain_name;
		$_SESSION['user_uuid'] = $user_uuid;
		$_SESSION['username'] = $context['username'];

		//route the request
		$router = new api_router($database, $settings, $context);
		$router->dispatch($request);
	}
	catch (api_exception $e) {
		api_response::error($e->status, $e->error_code, $e->getMessage(), $e->details);
	}
	catch (Throwable $e) {
		error_log('api: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
		api_response::error(500, 'internal_error', 'An internal error occurred.');
	}

?>
