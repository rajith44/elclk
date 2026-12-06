<?php
// Autoloader
$autoloader = new \Opencart\System\Engine\Autoloader();
$autoloader->register('Opencart\\' . APPLICATION, DIR_APPLICATION);
$autoloader->register('Opencart\Extension', DIR_EXTENSION);
$autoloader->register('Opencart\System', DIR_SYSTEM);

// Auto-register extension namespaces for extensions that exist
// This allows extension routes to work even if not fully installed
if (defined('DIR_EXTENSION') && is_dir(DIR_EXTENSION) && defined('APPLICATION')) {
	$extensions = glob(DIR_EXTENSION . '*/' . strtolower(APPLICATION) . '/controller/*/*.php');
	if ($extensions) {
		$registered = [];
		foreach ($extensions as $file) {
			$path = substr($file, strlen(DIR_EXTENSION));
			$parts = explode('/', $path);
			if (count($parts) >= 4) {
				$extension = $parts[0];
				if (!in_array($extension, $registered)) {
					$namespace = str_replace(['_', '/'], ['', '\\'], ucwords($extension, '_/'));
					
					// Register controller namespace
					$controller_namespace = 'Opencart\\' . APPLICATION . '\Controller\Extension\\' . $namespace;
					$controller_directory = DIR_EXTENSION . $extension . '/' . strtolower(APPLICATION) . '/controller/';
					if (is_dir($controller_directory)) {
						$autoloader->register($controller_namespace, $controller_directory);
					}
					
					// Register model namespace
					$model_namespace = 'Opencart\\' . APPLICATION . '\Model\Extension\\' . $namespace;
					$model_directory = DIR_EXTENSION . $extension . '/' . strtolower(APPLICATION) . '/model/';
					if (is_dir($model_directory)) {
						$autoloader->register($model_namespace, $model_directory);
					}
					
					$registered[] = $extension;
				}
			}
		}
	}
}

//require_once(DIR_SYSTEM . 'helper/vendor.php');
//oc_generate_vendor();

require_once(DIR_SYSTEM . 'vendor.php');

// Registry
$registry = new \Opencart\System\Engine\Registry();
$registry->set('autoloader', $autoloader);

// Config
$config = new \Opencart\System\Engine\Config();
$config->addPath(DIR_CONFIG);
// Load the default config
$config->load('default');
$config->load(strtolower(APPLICATION));
$registry->set('config', $config);

// Set the default application
$config->set('application', APPLICATION);

// Set the default time zone
date_default_timezone_set($config->get('date_timezone'));

// Logging
$log = new \Opencart\System\Library\Log($config->get('error_filename'));
$registry->set('log', $log);

// Error Handler
set_error_handler(function(int $code, string $message, string $file, int $line) use ($log, $config) {
	// Respect the @ operator and the error_reporting level
	if (!(error_reporting() & $code)) {
		return false;
	}

	switch ($code) {
		case E_NOTICE:
		case E_USER_NOTICE:
			$error = 'Notice';
			break;
		case E_WARNING:
		case E_USER_WARNING:
			$error = 'Warning';
			break;
		case E_ERROR:
		case E_USER_ERROR:
			$error = 'Fatal Error';
			break;
		default:
			$error = 'Unknown';
			break;
	}

	if ($config->get('error_log')) {
		$log->write('PHP ' . $error . ':  ' . $message . ' in ' . $file . ' on line ' . $line);
	}

	if ($config->get('error_display')) {
		echo '<b>' . $error . '</b>: ' . $message . ' in <b>' . $file . '</b> on line <b>' . $line . '</b>';
	} elseif ($error == 'Fatal Error') {
		header('Location: ' . $config->get('error_page'));
		exit();
	}

	// Notices, warnings and deprecations are logged only: on a live site
	// (error display off) aborting the whole page for one of them, e.g. a
	// libpng colour-profile warning while resizing a product image, takes
	// down category and search pages

	return true;
});

// Exception Handler
set_exception_handler(function(\Throwable $e) use ($log, $config): void {
	$output  = 'Error: ' . $e->getMessage() . "\n";
	$output .= 'File: ' . $e->getFile() . "\n";
	$output .= 'Line: ' . $e->getLine() . "\n\n";

	foreach ($e->getTrace() as $key => $trace) {
		$output .= 'Backtrace: ' . $key . "\n";
		$output .= 'File: ' . $trace['file'] . "\n";
		$output .= 'Line: ' . $trace['line'] . "\n";

		if (isset($trace['class'])) {
			$output .= 'Class: ' . $trace['class'] . "\n";
		}

		$output .= 'Function: ' . $trace['function'] . "\n\n";
	}

	if ($config->get('error_log')) {
		$log->write(trim($output));
	}

	if ($config->get('error_display')) {
		echo $output;
	} else {
		header('Location: ' . $config->get('error_page'));
		exit();
	}
});

// Event
$event = new \Opencart\System\Engine\Event($registry);
$registry->set('event', $event);

// Event Register
if ($config->has('action_event')) {
	foreach ($config->get('action_event') as $key => $value) {
		foreach ($value as $priority => $action) {
			$event->register($key, new \Opencart\System\Engine\Action($action), $priority);
		}
	}
}

// Factory
$registry->set('factory', new \Opencart\System\Engine\Factory($registry));

// Loader
$loader = new \Opencart\System\Engine\Loader($registry);
$registry->set('load', $loader);

// Request
$request = new \Opencart\System\Library\Request();
$registry->set('request', $request);

// Compatibility
if (isset($request->get['route'])) {
	$request->get['route'] = str_replace('|', '.', $request->get['route']);
	$request->get['route'] = str_replace('%7C', '|', (string)$request->get['route']);
}

// Response
$response = new \Opencart\System\Library\Response();
$registry->set('response', $response);

foreach ($config->get('response_header') as $header) {
	$response->addHeader($header);
}

$response->addHeader('Access-Control-Allow-Origin: *');
$response->addHeader('Access-Control-Allow-Credentials: true');
$response->addHeader('Access-Control-Max-Age: 1000');
$response->addHeader('Access-Control-Allow-Headers: X-Requested-With, Content-Type, Origin, Cache-Control, Pragma, Authorization, Accept, Accept-Encoding');
$response->addHeader('Access-Control-Allow-Methods: PUT, POST, GET, OPTIONS, DELETE');
$response->addHeader('Cache-Control: no-store, no-cache, must-revalidate, post-check=0, pre-check=0');
$response->addHeader('Pragma: no-cache');
$response->setCompression((int)$config->get('response_compression'));

// Database
if ($config->get('db_autostart')) {
	$db = new \Opencart\System\Library\DB($config->get('db_engine'), $config->get('db_hostname'), $config->get('db_username'), $config->get('db_password'), $config->get('db_database'), $config->get('db_port'), $config->get('db_ssl_key'), $config->get('db_ssl_cert'), $config->get('db_ssl_ca'));
	$registry->set('db', $db);
}

// Session
if ($config->get('session_autostart')) {
	$session = new \Opencart\System\Library\Session($config->get('session_engine'), $registry);
	$registry->set('session', $session);

	if (isset($request->cookie[$config->get('session_name')])) {
		$session_id = $request->cookie[$config->get('session_name')];
	} else {
		$session_id = '';
	}

	$session->start($session_id);

	// Require higher security for session cookies
	$option = [
		'expires'  => 0,
		'path'     => $config->get('session_path'),
		'domain'   => $config->get('session_domain'),
		'secure'   => $request->server['HTTPS'],
		'httponly' => false,
		'SameSite' => $config->get('session_samesite')
	];

	setcookie($config->get('session_name'), $session->getId(), $option);
}

// Cache
$registry->set('cache', new \Opencart\System\Library\Cache($config->get('cache_engine'), $config->get('cache_expire')));

// Template
$template = new \Opencart\System\Library\Template($config->get('template_engine'));
$template->addPath(DIR_TEMPLATE);
$registry->set('template', $template);

// Language
$language = new \Opencart\System\Library\Language($config->get('language_code'));
$language->addPath(DIR_LANGUAGE);
$language->load('default');
$registry->set('language', $language);

// Auto-register extension template and language paths
if (defined('DIR_EXTENSION') && is_dir(DIR_EXTENSION) && defined('APPLICATION')) {
	$extension_dirs = glob(DIR_EXTENSION . '*/' . strtolower(APPLICATION) . '/view/template', GLOB_ONLYDIR);
	if ($extension_dirs) {
		foreach ($extension_dirs as $dir) {
			$path = substr($dir, strlen(DIR_EXTENSION));
			$parts = explode('/', $path);
			if (count($parts) >= 2) {
				$extension = $parts[0];
				$template->addPath('extension/' . $extension, $dir . '/');
			}
		}
	}
	
	$language_dirs = glob(DIR_EXTENSION . '*/' . strtolower(APPLICATION) . '/language', GLOB_ONLYDIR);
	if ($language_dirs) {
		foreach ($language_dirs as $dir) {
			$path = substr($dir, strlen(DIR_EXTENSION));
			$parts = explode('/', $path);
			if (count($parts) >= 2) {
				$extension = $parts[0];
				$language->addPath('extension/' . $extension, $dir . '/');
			}
		}
	}
}

// Url
$registry->set('url', new \Opencart\System\Library\Url($config->get('site_url')));

// Document
$registry->set('document', new \Opencart\System\Library\Document());

$action = '';
$args = [];

// Action error object to execute if any other actions cannot be executed.
$error = new \Opencart\System\Engine\Action($config->get('action_error'));

// Pre Actions
foreach ($config->get('action_pre_action') as $pre_action) {
	$pre_action = new \Opencart\System\Engine\Action($pre_action);

	$result = $pre_action->execute($registry, $args);

	if ($result instanceof \Opencart\System\Engine\Action) {
		$action = $result;

		break;
	}

	// If action cannot be executed, we return an action error object.
	if ($result instanceof \Exception) {
		$action = $error;

		// In case there is an error we only want to execute once.
		$error = '';

		break;
	}
}

// Route
if (isset($request->get['route'])) {
	$route = (string)$request->get['route'];
} else {
	$route = (string)$config->get('action_default');
}

// To block calls to controller methods we want to keep from being accessed directly
if (str_contains($route, '._')) {
	$action = new \Opencart\System\Engine\Action($config->get('action_error'));
}

if ($action) {
	$route = $action->getId();
}

// Keep the original trigger
$trigger = $route;

$args = [];

// Trigger the pre events
$event->trigger('controller/' . $trigger . '/before', [&$route, &$args]);

// Action to execute
if (!$action) {
	$action = new \Opencart\System\Engine\Action($route);
}

// Dispatch
while ($action) {
	// Execute action
	$output = $action->execute($registry, $args);

	// Make action a non-object so it's not infinitely looping
	$action = '';

	// Action object returned then we keep the loop going
	if ($output instanceof \Opencart\System\Engine\Action) {
		$action = $output;
	}

	// If action cannot be executed, we return the action error object.
	if ($output instanceof \Exception) {
		$action = $error;

		// In case there is an error we don't want to infinitely keep calling the action error object.
		$error = '';
	}
}

// Trigger the post events
$event->trigger('controller/' . $trigger . '/after', [&$route, &$args, &$output]);

// Output
$response->output();
