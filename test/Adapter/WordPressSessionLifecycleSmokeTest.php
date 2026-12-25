<?php declare(strict_types=1);

// Native file-session lifecycle, with isolated WordPress login-token doubles.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;

use Base3\Base3WordPress\Adapter\WordPressSession;

function checkWpSession(bool $ok, string $message): void {
	if (!$ok) throw new RuntimeException($message);
}
function failsWpSession(callable $work, string $message): void {
	try { $work(); } catch (RuntimeException) { return; }
	throw new LogicException($message);
}
function configureWpSession(string $path): void {
	ini_set('session.save_handler', 'files');
	ini_set('session.save_path', $path);
	ini_set('session.use_cookies', '0');
	ini_set('session.cache_limiter', '');
	ini_set('session.use_strict_mode', '1');
	ini_set('session.use_trans_sid', '0');
}

if (($argv[1] ?? '') === 'child') {
	configureWpSession($argv[2]);
	session_id($argv[3]);
	checkWpSession(session_start() && session_id() === $argv[3], 'Child could not open existing session.');
	if ($argv[4] === 'changed') {
		$_SESSION['_base3_auth_context'] = 'another-login';
		$_SESSION['_base3']['counter'] = 99;
	} else {
		$_SESSION['_base3']['counter']++;
	}
	checkWpSession(session_write_close(), 'Child save failed.');
	exit(0);
}

function parallelWpSession(string $dir, string $id, string $mode): void {
	$process = proc_open([PHP_BINARY, __FILE__, 'child', $dir, $id, $mode], [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
	checkWpSession(is_resource($process), 'Cannot start parallel session request.');
	$deadline = microtime(true) + 10;
	do {
		$status = proc_get_status($process);
		if (!$status['running']) break;
		usleep(50000);
	} while (microtime(true) < $deadline);
	if ($status['running']) proc_terminate($process, 9);
	$errors = stream_get_contents($pipes[2]);
	foreach ($pipes as $pipe) fclose($pipe);
	proc_close($process);
	checkWpSession(!$status['running'] && $status['exitcode'] === 0, 'Parallel request failed or remained blocked: ' . $errors);
}

$modules = dirname(__DIR__, 3);
require_once $modules . '/CoreFoundation/src/Session/Api/ISession.php';
require_once $modules . '/CoreFoundation/src/Session/AbstractSession.php';
require_once $modules . '/Base3WordPress/src/Adapter/WordPressSession.php';

// Only WordPress-owned host functions are substituted. PHP's actual file
// handler, locking, strict mode and BASE3 session implementation are used.
$GLOBALS['wp_test_user'] = 42;
$GLOBALS['wp_test_token'] = 'test-login-token';
$GLOBALS['wp_test_token_valid'] = true;
$GLOBALS['wp_test_cached_valid'] = true;
$GLOBALS['wp_test_cache_deletes'] = 0;
function get_current_user_id(): int { return $GLOBALS['wp_test_user']; }
function wp_get_session_token(): string { return $GLOBALS['wp_test_token']; }
function wp_salt(string $scheme): string { return 'isolated-test-salt-' . $scheme; }
function is_ssl(): bool { return false; }
function wp_cache_delete(int $userId, string $group): bool {
	checkWpSession($userId === get_current_user_id() && $group === 'user_meta', 'Wrong native cache key.');
	$GLOBALS['wp_test_cache_deletes']++;
	$GLOBALS['wp_test_cached_valid'] = $GLOBALS['wp_test_token_valid'];
	return true;
}
final class WP_Session_Tokens {
	public static function get_instance(int $userId): self {
		checkWpSession($userId === get_current_user_id(), 'Wrong native token owner.');
		return new self();
	}
	public function verify(string $token): bool {
		return $token === wp_get_session_token() && $GLOBALS['wp_test_cached_valid'];
	}
}

function newWpTestSession(): WordPressSession {
	checkWpSession(session_status() === PHP_SESSION_NONE, 'Previous native session still active.');
	session_id('');
	checkWpSession(session_start(), 'Could not open initial native session.');
	$_SESSION['unrelated_plugin'] = 'keep';
	$initialId = session_id();
	$session = new WordPressSession();
	checkWpSession($session->start(), 'Could not adopt active session.');
	checkWpSession($session->getId() !== $initialId, 'Authenticated initial session ID was not rotated.');
	$session->set('counter', 1);
	return $session;
}

$dir = sys_get_temp_dir() . '/base3-wp-session-' . bin2hex(random_bytes(12));
checkWpSession(mkdir($dir, 0700), 'Cannot create private test session directory.');
try {
	configureWpSession($dir);
	$unstarted = new WordPressSession();
	checkWpSession(!$unstarted->start() && $unstarted->release() && $unstarted->getId() === '', 'CLI created an unsolicited native session.');

	$GLOBALS['wp_test_user'] = 0;
	session_id('');
	checkWpSession(session_start(), 'Could not open anonymous native session.');
	$anonymousId = session_id();
	$anonymous = new WordPressSession();
	checkWpSession($anonymous->start() && $anonymous->getId() === $anonymousId, 'Anonymous adoption changed session ID.');
	$anonymous->set('anonymous_value', 1);
	checkWpSession($anonymous->release() && $anonymous->get('anonymous_value') === 1 && !$anonymous->started(), 'Anonymous resume failed.');
	checkWpSession($anonymous->start() && $anonymous->destroy(), 'Anonymous destruction failed.');
	$GLOBALS['wp_test_user'] = 42;

	// Initial login binding and normal lazy access survive a change of identity.
	$session = newWpTestSession();
	$oldId = $session->getId();
	$GLOBALS['wp_test_user'] = 43;
	checkWpSession($session->getId() !== $oldId, 'Changed initial WordPress identity did not rotate ID.');
	checkWpSession(!$session->has('counter'), 'Old login inherited BASE3 state.');
	checkWpSession($_SESSION['unrelated_plugin'] === 'keep', 'Unrelated plugin value was removed during rotation.');
	checkWpSession($session->destroy(), 'Destroy failed.');
	checkWpSession(!$session->started() && $session->getId() === '', 'Destroyed session was still established.');
	$GLOBALS['wp_test_user'] = 42;

	// Same cached WordPress user and cookie, but native token was revoked.
	$session = newWpTestSession();
	checkWpSession($session->release(), 'Release before revocation failed.');
	$GLOBALS['wp_test_token_valid'] = false;
	$GLOBALS['wp_test_cached_valid'] = true;
	$cacheDeletes = $GLOBALS['wp_test_cache_deletes'];
	$called = false;
	failsWpSession(function() use ($session, &$called): void {
		$session->withSession(function() use (&$called): void { $called = true; });
	}, 'Revoked native token accepted.');
	checkWpSession(!$called && !$session->started() && $session->getId() === '', 'Revoked token executed callback.');
	checkWpSession($GLOBALS['wp_test_cache_deletes'] > $cacheDeletes, 'Stale user metadata was not invalidated.');
	checkWpSession(!$session->start(), 'Rejected session was replaced.');
	$GLOBALS['wp_test_token_valid'] = true;
	$GLOBALS['wp_test_cached_valid'] = true;

	// If another request replaced the persisted binding, never rotate/recreate
	// the old login, even though its request still remembers the same WP user.
	$session = newWpTestSession();
	$id = $session->getId();
	checkWpSession($session->release(), 'Release before changed identity failed.');
	parallelWpSession($dir, $id, 'changed');
	$called = false;
	failsWpSession(function() use ($session, &$called): void {
		$session->withSession(function() use (&$called): void { $called = true; });
	}, 'Changed persisted identity accepted.');
	checkWpSession(!$called && $session->getId() === '', 'Changed identity executed callback.');
	session_id($id);
	checkWpSession(session_start() && $_SESSION['_base3']['counter'] === 99, 'Rejected resume modified newer state.');
	session_abort();

	// Removed native session must not be recreated by a resumed request.
	$session = newWpTestSession();
	$id = $session->getId();
	checkWpSession($session->release(), 'Release before deletion failed.');
	checkWpSession(unlink($dir . '/sess_' . $id), 'Could not simulate native deletion.');
	checkWpSession(!$session->start() && $session->getId() === '', 'Deleted PHP session resumed.');
	checkWpSession(!file_exists($dir . '/sess_' . $id), 'Deleted PHP session was recreated.');

	// Last case starts actual output before reopening the same session.
	$session = newWpTestSession();
	$id = $session->getId();
	checkWpSession($session->release(), 'Initial release failed.');
	checkWpSession(!$session->started() && $session->getId() === $id, 'Released identity changed.');
	echo "Initial WordPress session saved; response output started.\n";
	flush();
	parallelWpSession($dir, $id, 'increment');
	checkWpSession($session->get('counter') === 2 && !$session->started(), 'Lazy read did not load fresh state or release lock.');
	$session->withSession(function() use ($session): void {
		checkWpSession($session->started(), 'Scope did not acquire native session.');
		failsWpSession(fn() => $session->release(), 'Release inside a session scope was allowed.');
		failsWpSession(fn() => $session->destroy(), 'Destroy inside a session scope was allowed.');
		$session->withSession(function() use ($session): void {
			$session->set('counter', 3);
		});
		checkWpSession($session->started(), 'Nested scope released outer lock.');
	});
	checkWpSession(!$session->started(), 'Scope left lock held.');
	try {
		$session->withSession(function() use ($session): void {
			$session->set('counter', 4);
			throw new LogicException('Expected callback failure.');
		});
		throw new RuntimeException('Callback exception swallowed.');
	} catch (LogicException $error) {
		checkWpSession($error->getMessage() === 'Expected callback failure.', 'Wrong callback error.');
	}
	checkWpSession(!$session->started(), 'Callback failure left lock held.');
	parallelWpSession($dir, $id, 'increment');
	checkWpSession($session->get('counter') === 5 && !$session->started(), 'Updates lost.');
	$session->set('extra', 'value');
	checkWpSession(!$session->started() && $session->has('extra'), 'Post-release write or read left session active.');
	$session->remove('extra');
	checkWpSession(!$session->has('extra') && !$session->started(), 'Post-release remove failed.');
	checkWpSession($session->getId() === $id, 'Original ID did not survive scopes.');
	echo "WordPress session lifecycle OK\n";
} finally {
	if (session_status() === PHP_SESSION_ACTIVE) session_abort();
	foreach (glob($dir . '/sess_*') ?: [] as $file) unlink($file);
	rmdir($dir);
}
