<?php declare(strict_types=1);

// Verify the WordPress bridge locates and loads the split BASE3 core.
if (PHP_SAPI !== 'cli') return;

$pluginRoot = dirname(__DIR__, 4);
$modulesRoot = $pluginRoot . '/modules';
$temporaryRoot = sys_get_temp_dir() . '/base3-wp-core-smoke-' . getmypid();
if (!mkdir($temporaryRoot, 0700)) throw new RuntimeException('Cannot create test data directory.');
define('WP_CONTENT_DIR', $temporaryRoot);

require_once $pluginRoot . '/includes/Runtime.php';

$runtime = new ReflectionClass(\Base3WordPressBridge\Runtime::class);
$runtime->getProperty('pluginFile')->setValue(null, $pluginRoot . '/base3-wordpress.php');

try {
	$runtime->getMethod('prepareEnvironment')->invoke(null);
	$modules = \Base3WordPressBridge\Runtime::catalog()->all();
	foreach (['Core', 'CoreFoundation', 'Base3WordPress', 'Base3WordPressLab'] as $name) {
		if (!isset($modules[$name])) throw new RuntimeException('Module missing: ' . $name);
	}
	if (isset($modules['Base3Framework'])) throw new RuntimeException('Obsolete framework module still registered.');
	foreach ([
		\Base3\CoreFoundation\Api\IModuleRegistry::class,
		\Base3\CoreFoundation\Api\IPlugin::class,
		\Base3\Core\ServiceLocator::class,
		\Base3\Base3WordPress\Base3WordPressPlugin::class,
		\Base3\Base3WordPressLab\Base3WordPressLabPlugin::class
	] as $name) {
		if (!class_exists($name) && !interface_exists($name)) throw new RuntimeException('Class missing: ' . $name);
	}
	echo 'WordPress split Core/CoreFoundation bootstrap OK.' . PHP_EOL;
} finally {
	foreach (['cnf', 'cache', 'tmp', 'userfiles'] as $name) {
		$path = $temporaryRoot . '/base3-private/' . $name;
		if (is_dir($path)) rmdir($path);
	}
	foreach (['.htaccess', 'index.php'] as $name) {
		$path = $temporaryRoot . '/base3-private/' . $name;
		if (is_file($path)) unlink($path);
	}
	rmdir($temporaryRoot . '/base3-private');
	rmdir($temporaryRoot);
}
