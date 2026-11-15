<?php declare(strict_types=1);

// Standalone, isolated dispatch smoke test. Run with PHP CLI (no WordPress bootstrap needed).
namespace Base3\CoreFoundation\Api {
	interface IOutput {
		public static function getName(): string;
		public function getOutput(string $out = 'html', bool $final = false): string;
	}
	interface IRequest {
		public function get(string $key, $default = null);
	}
	interface IDisplay extends IOutput {
		public function setData($data);
	}
	interface IClassMap {
		public function getInstanceByInterfaceName($interface, $name, $retry = false);
	}
}

namespace Base3\CoreFoundation\Accesscontrol\Api {
	interface IAccesscontrol { public function authenticate(): void; }
}

namespace Base3\CoreFoundation\Usermanager {
	final class Permission {
		public function __construct(public string $scope, public string $permission) {}
		public static function for(string $scope, string $permission, mixed $target = null): self {
			return new self($scope, $permission);
		}
	}
}

namespace Base3\CoreFoundation\Usermanager\Api {
	interface IUsermanager {
		public function getUser(): ?object;
		public function getGroups(): array;
	}
}

namespace Base3\CoreFoundation\Authorization\Dto {
	final class AuthorizationRequest {
		public function __construct(public string $authority, public \Base3\CoreFoundation\Usermanager\Permission $permission) {}
	}
	final class AuthorizationDecision {
		public function __construct(private bool $allowed) {}
		public function isAllowed(): bool { return $this->allowed; }
	}
}
namespace Base3\CoreFoundation\Authorization\Api {
	interface IAuthorizationService {
		public function getDefaultAuthority(): string;
		public function decide(\Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest $request): \Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision;
	}
}

namespace Base3\CoreFoundation\Translation\Api {
	interface ITranslation {
		public function translate(string $scope, string $domain, string $key, string $fallback = ''): string;
	}
}

namespace Base3\CoreFoundation\LinkTarget\Api {
	interface ILinkTargetService {
		public function getLink(array $target, array $params = []): string;
	}
}

namespace Base3\ResourceFoundation\Api {
	interface IManagedFileStorageService { public const MODE_COLLECTION = 'collection'; }
}

namespace Base3\ClientStack\FileManager {
	/** Spy matching the shared HTTP adapter's public protocol. */
	final class FileManagerHttpService {
		public const DEFAULT_MAX_FILE_SIZE = 50 * 1024 * 1024;
		public static array $calls = [];
		public static function buildEndpoints(string $baseUrl, string $parameter = 'fm_action'): array {
			$result = [];
			foreach (['list','stat','mkdir','delete','rmdir','copy','move','uploadStart','uploadChunk','uploadStatus','uploadFinish','uploadAbort','download'] as $action) {
				$result[$action] = $baseUrl . (str_contains($baseUrl, '?') ? '&' : '?') . $parameter . '=' . $action;
			}
			return $result;
		}
		public function handle(string $action, string $group, string $name, string $mode, string $userId, int $maxFileSize): string {
			self::$calls[] = compact('action', 'group', 'name', 'mode', 'userId', 'maxFileSize');
			return '{"success":true}';
		}
	}
}

namespace Base3\Base3WordPress\Adapter {
	function check_ajax_referer(string $nonceAction, string $queryArg, bool $die = true): int|false {
		$GLOBALS['nonce_checks'][] = [$nonceAction, $queryArg, $die];
		return ($GLOBALS['nonce_valid'] ?? false) ? 1 : false;
	}

}

namespace Base3WordPressBridge {
	final class TestContainer {
		public function __construct(public object $map, public object $auth) {}
		public function get(string $key): object {
			return $key === \Base3\CoreFoundation\Api\IClassMap::class ? $this->map : $this->auth;
		}
	}
	final class Runtime {
		public static ?TestContainer $container = null;
		public static int $finishes = 0;
		public static function boot(): void {}
		public static function container(): TestContainer { return self::$container; }
		public static function finish(): void { self::$finishes++; }
	}
	final class DummyMap implements \Base3\CoreFoundation\Api\IClassMap {
		public array $calls = [];
		public function getInstanceByInterfaceName($interface, $name, $retry = false) {
			$this->calls[] = [$interface, $name];
			return $interface === \Base3\CoreFoundation\Api\IOutput::class ? new DummyOutput() : null;
		}
	}
	final class DummyOutput implements \Base3\CoreFoundation\Api\IOutput {
		public static function getName(): string { return 'base3wordpressfilemanageroutput'; }
		public function getOutput(string $out = 'html', bool $final = false): string {
			http_response_code(403);
			return '{"message":"denied"}';
		}
	}
	final class AdminBridge {
		public static function canDispatch(string $name, bool $ajax): bool { return true; }
	}
	final class DummyAuth implements \Base3\CoreFoundation\Accesscontrol\Api\IAccesscontrol {
		public function authenticate(): void {}
	}
}

namespace {
	function wp_unslash(mixed $value): mixed { return $value; }
	function wp_die(string $message, string $title, array $args): never {
		throw new \RuntimeException('wp_die response=' . ($args['response'] ?? 0));
	}
	use Base3\CoreFoundation\Api\IRequest;
	use Base3\CoreFoundation\LinkTarget\Api\ILinkTargetService;
	use Base3\CoreFoundation\Translation\Api\ITranslation;
	use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
	use Base3\CoreFoundation\Usermanager\Permission;
	use Base3\Base3WordPress\Adapter\Base3WordPressFileManagerOutput;
	use Base3\ClientStack\FileManager\FileManagerHttpService;
	use Base3\Base3WordPressLab\Service\WordPressChatbotDisplayConfiguration;

	require_once __DIR__ . '/../../src/Adapter/Base3WordPressFileManagerOutput.php';
	require_once __DIR__ . '/../../../Base3WordPressLab/src/Service/WordPressChatbotDisplayConfiguration.php';
	require_once __DIR__ . '/../../../../includes/AjaxBridge.php';

	ob_start();

	function verify(bool $result, string $message): void {
		if (!$result) throw new \RuntimeException('FAILED: ' . $message);
		echo 'PASS: ' . $message . PHP_EOL;
	}

	final class DummyRequest implements IRequest {
		public function __construct(private array $query) {}
		public function get(string $key, $default = null) { return $this->query[$key] ?? $default; }
	}

	final class DummyUsermanager implements IUsermanager {
		public function __construct(private bool $admin, private ?object $user) {}
		public function getGroups(): array { return []; }
		public function getUser(): ?object { return $this->user; }
	}

	final class DummyAuthorization implements \Base3\CoreFoundation\Authorization\Api\IAuthorizationService {
		public function __construct(private bool $allowed) {}
		public function getDefaultAuthority(): string { return 'wordpress'; }
		public function decide(\Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest $request): \Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision {
			return new \Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision($this->allowed && $request->permission->scope === 'system');
		}
	}

	final class DummyTranslation implements ITranslation {
		public function translate(string $scope, string $domain, string $key, string $fallback = ''): string { return 'translated:' . $key; }
	}

	final class DummyLinks implements ILinkTargetService {
		public array $calls = [];
		public function getLink(array $target, array $params = []): string {
			$this->calls[] = ['target' => $target, 'params' => $params];
			return 'admin-ajax.php?action=base3_dispatch&name=' . $target['name']
				. '&out=' . $target['out'];
		}
	}


	$links = new DummyLinks();
	$displayData = WordPressChatbotDisplayConfiguration::displayData($links, new DummyTranslation());
	verify(is_array($displayData), 'project settings contain the chatbot display configuration');
	verify(($displayData['group'] ?? null) === 'chatbot' && ($displayData['name'] ?? null) === 'default', 'storage owner is preserved');
	$actions = ['list', 'stat', 'mkdir', 'delete', 'rmdir', 'copy', 'move', 'uploadStart', 'uploadChunk', 'uploadStatus', 'uploadFinish', 'uploadAbort', 'download'];
	verify(count($displayData['resources']['endpoints'] ?? []) === count($actions), 'all 13 FileManager actions have endpoints');
	foreach ($actions as $action) {
		$url = $displayData['resources']['endpoints'][$action] ?? '';
		verify(str_contains($url, 'action=base3_dispatch')
			&& str_contains($url, 'name=base3wordpressfilemanageroutput')
			&& str_contains($url, 'fm_action=' . $action)
			&& !str_contains($url, 'action=base3_filemanager'), 'generic endpoint for ' . $action);
	}
	verify(Base3WordPressFileManagerOutput::getName() === strtolower((new \ReflectionClass(Base3WordPressFileManagerOutput::class))->getShortName()), 'BASE3 class-map naming contract');

	$service = new FileManagerHttpService();
	$request = new DummyRequest(['fm_action' => 'uploadChunk']);
	$owner = WordPressChatbotDisplayConfiguration::storageOwner();
	$GLOBALS['nonce_valid'] = true;
	$GLOBALS['nonce_checks'] = [];
	$output = new Base3WordPressFileManagerOutput($request, new DummyUsermanager(false, (object) ['id' => 1]), new DummyAuthorization(false), new DummyTranslation(), $service, $owner);
	http_response_code(200);
	verify(json_decode($output->getOutput('json', true), true) === ['message' => 'translated:access_denied'] && http_response_code() === 403, 'non-administrator is denied');
	verify($GLOBALS['nonce_checks'] === [], 'permission is checked before nonce');

	$GLOBALS['nonce_valid'] = false;
	$output = new Base3WordPressFileManagerOutput($request, new DummyUsermanager(true, (object) ['id' => 1]), new DummyAuthorization(true), new DummyTranslation(), $service, $owner);
	http_response_code(200);
	verify(json_decode($output->getOutput('json', true), true) === ['message' => 'translated:access_denied'] && http_response_code() === 403, 'invalid nonce is denied');
	verify(count($GLOBALS['nonce_checks']) === 1 && $GLOBALS['nonce_checks'][0] === ['base3_admin_display', '_wpnonce', false], 'same WordPress nonce contract');

	$GLOBALS['nonce_valid'] = true;
	$output = new Base3WordPressFileManagerOutput($request, new DummyUsermanager(true, null), new DummyAuthorization(true), new DummyTranslation(), $service, $owner);
	http_response_code(200);
	verify(json_decode($output->getOutput('json', true), true) === ['message' => 'translated:access_denied'] && http_response_code() === 403, 'missing user identity is denied');

	$output = new Base3WordPressFileManagerOutput($request, new DummyUsermanager(true, (object) ['id' => 42]), new DummyAuthorization(true), new DummyTranslation(), $service, []);
	http_response_code(200);
	verify(json_decode($output->getOutput('json', true), true) === ['message' => 'translated:owner_unavailable']
		&& http_response_code() === 503, 'missing configured storage owner is rejected');

	$output = new Base3WordPressFileManagerOutput($request, new DummyUsermanager(true, (object) ['id' => 42]), new DummyAuthorization(true), new DummyTranslation(), $service, $owner);
	http_response_code(200);
	verify(json_decode($output->getOutput('json', true), true) === ['success' => true], 'authorized request reaches shared ClientStack handler');
	verify(FileManagerHttpService::$calls === [[
		'action' => 'uploadChunk', 'group' => 'chatbot', 'name' => 'default', 'mode' => 'collection', 'userId' => '42', 'maxFileSize' => 50 * 1024 * 1024
	]], 'handler receives original action, storage owner, mode and WordPress user id');

	$map = new \Base3WordPressBridge\DummyMap();
	\Base3WordPressBridge\Runtime::$container = new \Base3WordPressBridge\TestContainer($map, new \Base3WordPressBridge\DummyAuth());
	$_GET = ['action' => 'base3_dispatch', 'name' => 'base3wordpressfilemanageroutput', 'out' => 'json'];
	$_REQUEST = $_GET;
	http_response_code(200);
	ob_start();
	$finishedWith403 = false;
	try { \Base3WordPressBridge\AjaxBridge::dispatch(); }
	catch (\RuntimeException $error) { $finishedWith403 = $error->getMessage() === 'wp_die response=403'; }
	$body = ob_get_clean();
	verify($finishedWith403 && $body === '{"message":"denied"}', 'generic AJAX dispatch retains output HTTP status');
	verify($map->calls === [[\Base3\CoreFoundation\Api\IDisplay::class, 'base3wordpressfilemanageroutput'], [\Base3\CoreFoundation\Api\IOutput::class, 'base3wordpressfilemanageroutput']], 'generic AJAX resolves discovered IOutput');
	verify(\Base3WordPressBridge\Runtime::$finishes === 1, 'generic AJAX completes framework runtime');

	echo 'PASS: FileManager dispatch smoke test complete' . PHP_EOL;
	$results = ob_get_clean();
	echo $results;
}
