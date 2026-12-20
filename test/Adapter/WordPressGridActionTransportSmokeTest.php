<?php declare(strict_types=1);

// CLI-only integration smoke for actual host links, request adapters and display endpoint builders.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;

use Base3\Base3WordPress\Adapter\WordPressLinkTargetService;
use Base3\Base3WordPress\Adapter\WordPressRequest;
use Base3\ClientStack\Display\JobsAdminDisplay;
use Base3\ClientStack\Display\LogAdminDisplay;
use Base3\Core\LinkTarget\Standard\StandardLinkTargetService;
use Base3\MissionBay\Display\ConnectionConfigDisplay;
use Base3\MissionBay\Display\EmbeddingConfigDisplay;
use Base3\MissionBay\Display\ImageConfigDisplay;
use Base3\MissionBay\Display\LlmConfigDisplay;
use Base3\MissionBay\Display\ParserServiceConfigDisplay;
use Base3\MissionBay\Display\SearchConfigDisplay;
use Base3\MissionBay\Display\SpeechToTextConfigDisplay;
use Base3\MissionBay\Display\TextToSpeechConfigDisplay;
use Base3\MissionBay\Display\VectorSearchConfigDisplay;
use Base3\MissionBay\Display\VectorStoreConfigDisplay;
use Base3WordPressBridge\AjaxBridge;
use Base3WordPressBridge\ModuleAutoloader;
use Base3WordPressBridge\ModuleCatalog;

$modules = dirname(__DIR__, 3);
$bridge = dirname($modules);
require_once $modules . '/CoreFoundation/src/Api/IModuleRegistry.php';
foreach (['WordPressModuleRoots', 'ModuleCatalog', 'ModuleAutoloader', 'AjaxBridge'] as $file) {
	require_once $bridge . '/includes/' . $file . '.php';
}
ModuleAutoloader::register(new ModuleCatalog($modules));

// Isolate WordPress-owned URL/nonce helpers. BASE3 production classes are not substituted.
function admin_url(string $path): string { return 'https://wordpress.example.invalid/wp-admin/' . $path; }
function current_user_can(string $capability): bool { return $capability === 'manage_options'; }
function wp_create_nonce(string $action): string { return $action === 'base3_admin_display' ? 'test-admin-nonce' : ''; }
function add_query_arg(array $query, string $url): string { return $url . '?' . http_build_query($query); }
function wp_doing_ajax(): bool { return true; }
function wp_unslash(mixed $value): mixed {
	if (is_array($value)) return array_map('wp_unslash', $value);
	return is_string($value) ? stripslashes($value) : $value;
}

function verifyGridTransport(bool $condition, string $message): void {
	if (!$condition) throw new RuntimeException($message);
}

$cases = [
	LogAdminDisplay::class => 'tail',
	JobsAdminDisplay::class => 'list',
	LlmConfigDisplay::class => 'list',
	EmbeddingConfigDisplay::class => 'list',
	SpeechToTextConfigDisplay::class => 'list',
	TextToSpeechConfigDisplay::class => 'list',
	ImageConfigDisplay::class => 'list',
	SearchConfigDisplay::class => 'list',
	ParserServiceConfigDisplay::class => 'list',
	VectorStoreConfigDisplay::class => 'list',
	VectorSearchConfigDisplay::class => 'list',
	ConnectionConfigDisplay::class => null
];

foreach ($cases as $class => $action) {
	$reflection = new ReflectionClass($class);
	// The production endpoint builder needs only the injected link target service.
	// No provider, logger, database or job is executed by this transport test.
	$display = $reflection->newInstanceWithoutConstructor();
	$reflection->getProperty('linkTargetService')->setValue($display, new WordPressLinkTargetService());
	$url = $reflection->getMethod('buildEndpointBase')->invoke($display);
	parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
	verifyGridTransport(($query['action'] ?? null) === 'base3_dispatch', $class . ': WordPress route changed');
	verifyGridTransport(($query['name'] ?? null) === $class::getName(), $class . ': wrong display');
	verifyGridTransport(($query['out'] ?? null) === 'json', $class . ': wrong output format');
	verifyGridTransport(($query['_wpnonce'] ?? null) === 'test-admin-nonce', $class . ': nonce missing');
	verifyGridTransport(($query['base3_action'] ?? null) === $action, $class . ': fixed BASE3 action missing');
	$_GET = $query + ['page' => '2', 'filters' => ['status' => 'enabled']];
	$_POST = [];
	$_REQUEST = $_GET;
	AjaxBridge::prepareRequest();
	$request = WordPressRequest::fromGlobals();
	verifyGridTransport($_REQUEST['action'] === 'base3_dispatch', $class . ': dispatch action changed');
	verifyGridTransport($request->get('action') === $action, $class . ': GET action was not decoded');
	verifyGridTransport($request->get('page') === '2' && $request->get('filters[status]') === 'enabled', $class . ': query data changed');

	$mutations = match ($class) {
		LogAdminDisplay::class, ConnectionConfigDisplay::class => [],
		JobsAdminDisplay::class => ['set_active', 'prio'],
		default => ['save', 'test', 'remove']
	};
	foreach ($mutations as $mutation) {
		$_POST = ['action' => $mutation, 'id' => 'fixture', 'csrf' => 'fixture-csrf'];
		$_REQUEST = array_replace($_GET, $_POST);
		AjaxBridge::prepareRequest();
		$request = WordPressRequest::fromGlobals();
		verifyGridTransport($_REQUEST['action'] === 'base3_dispatch', $class . ': POST displaced WordPress action');
		verifyGridTransport($request->get('action') === $action, $class . ': fixed GET action changed');
		verifyGridTransport($request->post('action') === $mutation && $request->request('action') === $mutation, $class . ': POST operation lost precedence');
		verifyGridTransport($request->post('csrf') === 'fixture-csrf', $class . ': CSRF field changed');
	}
	// The standard standalone link retains the original domain operation.
	$standardDisplay = $reflection->newInstanceWithoutConstructor();
	$reflection->getProperty('linkTargetService')->setValue($standardDisplay, new StandardLinkTargetService());
	$standard = $reflection->getMethod('buildEndpointBase')->invoke($standardDisplay);
	parse_str((string)parse_url($standard, PHP_URL_QUERY), $standardQuery);
	verifyGridTransport(($standardQuery['action'] ?? null) === $action, $class . ': standalone action changed');
}
$_GET = ['action' => 'another_wordpress_action'];
$_POST = [];
$_REQUEST = $_GET;
AjaxBridge::prepareRequest();
verifyGridTransport($_REQUEST['action'] === 'another_wordpress_action', 'Unrelated WordPress route was changed');

echo "WordPressGridActionTransportSmokeTest OK: 11 fixed GET endpoints, connection route, nonce, POST precedence and standalone links.\n";
