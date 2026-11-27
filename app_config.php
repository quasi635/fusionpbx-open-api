<?php

	//application details
		$apps[$x]['name'] = 'API';
		$apps[$x]['uuid'] = '83f60f6f-58ed-4907-bcbe-f251dbd01b7e';
		$apps[$x]['category'] = 'system';
		$apps[$x]['subcategory'] = '';
		$apps[$x]['version'] = '0.1';
		$apps[$x]['license'] = 'Mozilla Public License 1.1';
		$apps[$x]['url'] = '';
		$apps[$x]['description']['en-us'] = 'REST API for FusionPBX.';

	//permission details
	//api_access gates the whole API; each endpoint also checks the same
	//permission the matching GUI page uses (extension_view, extension_add, ...)
		$y = 0;
		$apps[$x]['permissions'][$y]['name'] = 'api_access';
		$apps[$x]['permissions'][$y]['groups'][] = 'superadmin';
		//$apps[$x]['permissions'][$y]['groups'][] = 'admin';
		$y++;

?>
