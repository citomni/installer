<?php
declare(strict_types=1);
/*
 * This file is part of the CitOmni framework.
 * Low overhead, high performance, ready for anything.
 *
 * For more information, visit https://github.com/citomni
 *
 * Copyright (c) 2012-present Lars Grove Mortensen
 * SPDX-License-Identifier: MIT
 *
 * For full copyright, trademark, and license information,
 * please see the LICENSE file distributed with this source code.
 */

namespace CitOmni\Installer\Tests\Lifecycle;

use CitOmni\Installer\Cli\InstallerCli;
use CitOmni\Installer\Enum\Environment;
use CitOmni\Installer\Exception\InstallerException;
use CitOmni\Installer\Operation\ApplyEnvironmentMaterialization;
use CitOmni\Installer\Operation\ApplyScaffoldPlan;
use CitOmni\Installer\Operation\AuditAppSkeletonMigration;
use CitOmni\Installer\Operation\BuildMigrationDiagnostics;
use CitOmni\Installer\Operation\BuildScaffoldPlan;
use CitOmni\Installer\State\ScaffoldState;
use CitOmni\Installer\Support\AtomicFileWriter;
use CitOmni\Installer\Support\ComposerPackageDiscovery;
use CitOmni\Installer\Support\ComposerRunner;
use CitOmni\Installer\Support\InstallerConfig;
use CitOmni\Installer\Support\InstallerLock;
use CitOmni\Installer\Support\MigrationReportWriter;
use CitOmni\Installer\Support\PathGuard;
use CitOmni\Installer\Support\PlaceholderResolver;
use CitOmni\Installer\Support\ScaffoldManifestLocator;
use CitOmni\Installer\Support\ScaffoldRenderer;
use CitOmni\Installer\Util\GitignoreBlock;
use CitOmni\Installer\Util\Path;

/*
 * Standalone suite for the installer's command lifecycle.
 *
 * Every check builds disposable applications under one run directory and drives the
 * real InstallerCli in a fresh child process (this script with --child), or the real
 * operations in this process. A Composer substitute on PATH makes Composer failures
 * deterministic. The run directory is removed afterwards; nothing else is touched.
 *
 * Usage:
 *   php tests/lifecycle/run.php
 *   php tests/lifecycle/run.php --composer=/path/to/composer.phar
 *
 * The real Composer check runs only with --composer.
 */

if (\PHP_SAPI !== 'cli') {
	throw new \RuntimeException('CLI only.');
}

// Test-local autoloading exercises this checkout without installing or booting an app.
\spl_autoload_register(static function (string $class): void {
	$prefix = 'CitOmni\\Installer\\';
	if (\str_starts_with($class, $prefix)) {
		require __DIR__ . '/../../src/' . \str_replace('\\', '/', \substr($class, \strlen($prefix))) . '.php';
	}
});

// Child mode: the real CLI dispatcher in a fresh process, as bin/citomni-installer runs it.
if (($argv[1] ?? '') === '--child') {
	exit((new InstallerCli($argv[2]))->run(\array_merge(['citomni-installer'], \array_slice($argv, 3))));
}
if (\PHP_VERSION_ID < 80500) {
	\fwrite(\STDERR, "PHP 8.5 or newer is required.\n");
	exit(1);
}

// Fail fast on every diagnostic; leave diagnostics silenced with @ to PHP. The installer
// relies on @ for expected filesystem failures, and so do the capability probes below.
\set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline): bool {
	if ((\error_reporting() & $errno) === 0) {
		return false;
	}
	throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
});


/**
 * A failed expectation, reported as FAIL with its message.
 */
final class CheckFailed extends \RuntimeException {
}


/**
 * A check this platform or run cannot perform, reported as SKIP with its reason.
 */
final class CheckSkipped extends \RuntimeException {
}


/** End the current check as skipped. */
function skip(string $reason): never {
	throw new CheckSkipped($reason);
}

/** Collapse line breaks, so a FAIL message stays on one line. */
function oneLine(string $text): string {
	return \trim((string)\preg_replace('/\s*\R\s*/', ' | ', $text));
}


/** Fail independently of PHP's zend.assertions setting. */
function check(bool $condition, string $message): void {
	if (!$condition) {
		throw new CheckFailed($message);
	}
}

/** Check a public failure contract without matching implementation details. */
function expectFailure(callable $run, string $message): void {
	try {
		$run();
	} catch (InstallerException) {
		return;
	}
	throw new CheckFailed($message);
}

/** Write test fixtures with their required parent directories. */
function put(string $path, string $bytes): void {
	if (!is_dir(dirname($path))) {
		mkdir(dirname($path), 0775, true);
	}
	check(file_put_contents($path, $bytes) === strlen($bytes), 'Fixture write failed.');
}

/** Remove only this test run's owned tree; never follow directory symlinks. */
function removeTree(string $path): void {
	if (is_link($path)) {
		// Windows removes a link to a directory with rmdir(), any other link with unlink().
		if (!@rmdir($path)) {
			unlink($path);
		}
		return;
	}
	if (!is_dir($path)) {
		if (file_exists($path)) {
			@chmod($path, 0600);
			unlink($path);
		}
		return;
	}
	foreach (scandir($path) as $name) {
		if ($name !== '.' && $name !== '..') {
			removeTree($path . '/' . $name);
		}
	}
	rmdir($path);
}

/**
 * The PHP binary with this process's php.ini, so children run with the suite's settings.
 *
 * @return list<string>
 */
function php(): array {
	static $command = null;
	return $command ??= match (true) {
		\php_ini_loaded_file() !== false   => [\PHP_BINARY, '-c', \php_ini_loaded_file()],
		\php_ini_scanned_files() !== false => [\PHP_BINARY],
		default                            => [\PHP_BINARY, '-n'],
	};
}

/** Run a child with file-backed output so Windows pipe buffering cannot stall tests. */
function child(array $command, string $cwd): array {
	$out = tempnam(sys_get_temp_dir(), 'citomni_test_');
	$err = tempnam(sys_get_temp_dir(), 'citomni_test_');
	try {
		$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
		$process = proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, $cwd);
		check(is_resource($process), 'Child process failed to start.');
		$exit = proc_close($process);
		return [$exit, file_get_contents($out), file_get_contents($err)];
	} finally {
		unlink($out);
		unlink($err);
	}
}

/** Invoke the actual CLI dispatcher in a fresh process with fake Composer on PATH. */
function command(string $app, array $args, bool $json = true): array {
	if ($json) {
		$args[] = '--format=json';
	}
	[$exit, $out, $err] = child(array_merge(php(), [__FILE__, '--child', $app], $args), $app);
	$payload = $json ? json_decode($out, true) : null;
	if ($json) {
		check(is_array($payload), 'Expected JSON response. Output was ' . $out . $err);
	}
	return [$exit, $payload, $out . $err];
}

/** Add an installed Composer package with a schema 2 scaffold manifest. */
function package(string $app, string $name, array $files, array $stubs, ?array $gitignore = null): void {
	$root = $app . '/vendor/' . $name;
	foreach ($stubs as $path => $bytes) {
		put($root . '/' . $path, $bytes);
	}
	manifest($app, $name, $files, $gitignore);
	$path = $app . '/vendor/composer/installed.json';
	$data = is_file($path) ? json_decode(file_get_contents($path), true) : ['packages' => []];
	$data['packages'][] = ['name' => $name, 'version' => '1.0.0', 'install-path' => '../' . $name];
	put($path, json_encode($data));
}

/** Write (or rewrite) one installed package's schema 2 manifest. */
function manifest(string $app, string $name, array $files, ?array $gitignore = null): void {
	$manifest = ['package' => $name, 'version' => 2, 'files' => $files];
	if ($gitignore !== null) {
		$manifest['gitignore'] = $gitignore;
	}
	put($app . '/vendor/' . $name . '/install/manifest.php', '<?php return ' . var_export($manifest, true) . ';');
}

/** Make an isolated app containing both scaffold policies and environment-aware files. */
function fixture(string $base, string $name): string {
	$app = $base . '/apps/' . $name;
	put($app . '/composer.json', json_encode(['name' => 'test/app', 'config' => ['classmap-authoritative' => false]]));
	package($app, 'test/core', [
		['target' => 'public/environment.txt', 'type' => 'text', 'policy' => 'managed', 'environments' => [
			'dev' => ['source' => 'install/dev.stub'],
			'stage' => ['source' => 'install/stage.stub'],
			'prod' => ['source' => 'install/prod.stub'],
		]],
		['target' => 'bin/tool', 'source' => 'install/tool.stub', 'type' => 'entrypoint', 'policy' => 'managed'],
		['target' => 'config/app.php', 'source' => 'install/config.stub', 'type' => 'config', 'policy' => 'create-only'],
	], [
		'install/dev.stub' => "dev\n",
		'install/stage.stub' => "stage\n",
		'install/prod.stub' => "prod\n",
		'install/tool.stub' => "tool version 1\n",
		'install/config.stub' => "<?php return ['name' => '{{APP_NAME}}'];\n",
	]);
	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture']];");
	return $app;
}

/** Build a plan through real package discovery and the actual engine. */
function engine(string $app, string $verb, array $values = [], array $options = []): array {
	$guard = new PathGuard($app);
	$state = ScaffoldState::forAppRoot($app);
	$renderer = new ScaffoldRenderer();
	$locator = ScaffoldManifestLocator::forAppRoot($app);
	$manifests = $locator->selectEnvironment($locator->discover(), $state->environment() ?? Environment::DEV, $verb === 'environment');
	$placeholders = array_fill_keys(array_keys($manifests), $values + ['APP_NAME' => 'fixture']);
	$plan = (new BuildScaffoldPlan($guard, $renderer, $state))->build($verb, $manifests, $placeholders, $options);
	return [$plan, new ApplyScaffoldPlan($guard, $renderer, $state), $state];
}

/** Install a fixture and return its validated state. */
function installed(string $app): ScaffoldState {
	[$exit, , $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0, 'Fixture install failed. ' . $output);
	return ScaffoldState::forAppRoot($app);
}

/** Look up a target result without depending on package ordering. */
function resultFile(array $result, string $target): array {
	foreach ($result['packages'] as $pkg) {
		foreach ($pkg['files'] as $file) {
			if ($file['target'] === $target) {
				return $file;
			}
		}
	}
	throw new CheckFailed('Result did not contain target ' . $target);
}

// Every fixture lives below this run directory, which is removed after the run.
$base = sys_get_temp_dir() . '/citomni_installer_lifecycle_' . bin2hex(random_bytes(8));
mkdir($base);
$savedEnvironment = [];
foreach (['PATH', 'COMPOSER', 'COMPOSER_VENDOR_DIR'] as $key) {
	$savedEnvironment[$key] = getenv($key);
}
$fake = <<<'FAKE'
<?php
$root = getcwd();
$verb = $argv[1] ?? '';
if (is_file($root . '/check-lock')) {
	$handle = fopen($root . '/var/state/citomni/installer.lock', 'c+b');
	if (flock($handle, LOCK_EX | LOCK_NB)) {
		fwrite(STDERR, 'Installer lock was not held during Composer.');
		exit(30);
	}
	fclose($handle);
}
if ($verb === '--version') {
	echo 'Composer fixture';
	exit(is_file($root . '/fail-version') ? 20 : 0);
}
if ($verb === 'config' && ($argv[2] ?? '') === 'vendor-dir') {
	$config = json_decode(file_get_contents($root . '/composer.json'), true);
	$path = getenv('COMPOSER_VENDOR_DIR') ?: ($config['config']['vendor-dir'] ?? ($root . '/vendor'));
	echo realpath($path) ?: $path;
	exit(0);
}
if ($verb === 'config' && ($argv[2] ?? '') === 'classmap-authoritative') {
	if (is_file($root . '/fail-config')) {
		fwrite(STDERR, 'Controlled Composer config failure.');
		exit(21);
	}
	$config = json_decode(file_get_contents($root . '/composer.json'), true);
	$config['config']['classmap-authoritative'] = $argv[3] === 'true';
	file_put_contents($root . '/composer.json', json_encode($config));
	exit(0);
}
if ($verb === 'dump-autoload') {
	if (!in_array('--no-scripts', $argv, true)) {
		fwrite(STDERR, 'Root scripts were not disabled.');
		exit(22);
	}
	if (is_file($root . '/fail-dump')) {
		fwrite(STDERR, 'Controlled Composer dump failure.');
		exit(23);
	}
	file_put_contents($root . '/vendor/autoload.php', '<?php // Fixture autoload output.');
	exit(0);
}
fwrite(STDERR, 'Unexpected Composer command.');
exit(24);
FAKE;
put($base . '/fake-bin/composer.phar', $fake);
put($base . '/fake-bin/composer', '#!' . PHP_BINARY . "\n" . $fake);
chmod($base . '/fake-bin/composer', 0755);
putenv('PATH=' . $base . '/fake-bin' . PATH_SEPARATOR . ($savedEnvironment['PATH'] ?: ''));
putenv('COMPOSER');
putenv('COMPOSER_VENDOR_DIR');
$tests = [];

$tests['initial install recovers after Composer failures without force'] = static function () use ($base): void {
	foreach (['config', 'dump'] as $failure) {
		$app = fixture($base, 'recover-' . $failure);
		put($app . '/fail-' . $failure, '1');
		[$exit] = command($app, ['install', '--environment=dev']);
		check($exit !== 0, 'Controlled Composer failure must fail install.');
		check(!ScaffoldState::forAppRoot($app)->exists(), 'Failed initial install committed state.');
		$managed = file_get_contents($app . '/bin/tool');
		$owned = file_get_contents($app . '/config/app.php');
		unlink($app . '/fail-' . $failure);
		$state = installed($app);
		check(file_get_contents($app . '/bin/tool') === $managed, 'Recovery rewrote managed bytes.');
		check(file_get_contents($app . '/config/app.php') === $owned, 'Recovery rewrote create-only bytes.');
		check(isset($state->readPackages()['test/core']['files']['config/app.php']), 'Exact create-only recovery lost repair state.');
		unlink($app . '/config/app.php');
		[$exit] = command($app, ['repair']);
		check($exit === 0 && file_get_contents($app . '/config/app.php') === $owned, 'Recovered create-only file could not be repaired.');
	}
};
$tests['existing create-only edits survive recovery and unresolved tokens'] = static function () use ($base): void {
	$app = fixture($base, 'owned-edits');
	put($app . '/fail-dump', '1');
	command($app, ['install', '--environment=dev']);
	put($app . '/config/app.php', '<?php return ["local" => true];');
	unlink($app . '/config/citomni_installer.php');
	unlink($app . '/fail-dump');
	[$exit, , $out] = command($app, ['install', '--environment=dev']);
	check($exit === 0, 'Existing app-owned config should not require rendering inputs. ' . $out);
	check(file_get_contents($app . '/config/app.php') === '<?php return ["local" => true];', 'Create-only edit was overwritten.');
};
$tests['conflicting ordinary managed file is not adopted'] = static function () use ($base): void {
	$app = fixture($base, 'unknown-edits');
	put($app . '/bin/tool', 'local file');
	[$exit] = command($app, ['install', '--environment=dev']);
	check($exit === 4 && file_get_contents($app . '/bin/tool') === 'local file', 'Conflicting file was adopted or overwritten.');
	check(!ScaffoldState::forAppRoot($app)->exists(), 'Conflict committed initial state.');
};
$tests['environment target contract exposes only environment materialization ownership'] = static function () use ($base): void {
	$app = fixture($base, 'environment-targets');
	package($app, 'test/other', [
		['target' => 'config/environment-switch.php', 'type' => 'config', 'policy' => 'managed', 'environments' => [
			'dev' => ['source' => 'install/dev.stub'],
			'stage' => ['source' => 'install/stage.stub'],
			'prod' => ['source' => 'install/prod.stub'],
		]],
		['target' => 'config/ordinary.php', 'source' => 'install/ordinary.stub', 'type' => 'config', 'policy' => 'managed'],
	], [
		'install/dev.stub' => "dev\n",
		'install/stage.stub' => "stage\n",
		'install/prod.stub' => "prod\n",
		'install/ordinary.stub' => "ordinary\n",
	]);

	$locator = ScaffoldManifestLocator::forAppRoot($app);
	$targets = $locator->environmentTargets($locator->discover());

	check($targets === [
		['package' => 'test/other', 'target' => 'config/environment-switch.php'],
		['package' => 'test/core', 'target' => 'public/environment.txt'],
	], 'Environment target contract was incomplete, included source-only files, or was not deterministic.');
};
$tests['global target collisions fail even behind a package filter'] = static function () use ($base): void {
	$app = fixture($base, 'collision');
	package($app, 'test/other', [['target' => 'bin/tool', 'source' => 'install/other.stub', 'type' => 'text', 'policy' => 'create-only']], ['install/other.stub' => 'other']);
	$locator = ScaffoldManifestLocator::forAppRoot($app);
	expectFailure(fn() => $locator->discover(), 'Cross-package collision was accepted.');
	expectFailure(fn() => $locator->discoverPackage('test/core'), 'Package filter hid a collision.');
	[$exit] = command($app, ['install', '--environment=dev']);
	check($exit !== 0 && !is_file($app . '/bin/tool'), 'Collision wrote a target.');
};
$tests['file/directory overlaps between packages fail before apply'] = static function () use ($base): void {
	$app = fixture($base, 'parent-collision');
	package($app, 'test/other', [['target' => 'bin', 'source' => 'install/other.stub', 'type' => 'text', 'policy' => 'managed']], ['install/other.stub' => 'other']);
	expectFailure(fn() => ScaffoldManifestLocator::forAppRoot($app)->discover(), 'File/directory collision was accepted.');
};
$tests['target aliases through a symlinked directory fail before apply'] = static function () use ($base): void {
	$app = fixture($base, 'alias-collision');
	mkdir($app . '/bin');
	if (!@symlink($app . '/bin', $app . '/alias')) {
		skip('symlink creation is unavailable');
	}
	package($app, 'test/other', [['target' => 'alias/tool', 'source' => 'install/other.stub', 'type' => 'text', 'policy' => 'managed']], ['install/other.stub' => 'other']);
	expectFailure(fn() => ScaffoldManifestLocator::forAppRoot($app)->discover(), 'Symlink alias collision was accepted.');
};
$tests['installer metadata is reserved without excluding other app state'] = static function () use ($base): void {
	foreach ([ScaffoldState::RELATIVE_PATH, InstallerLock::RELATIVE_PATH, 'var/backups/citomni-installer/file', 'var/state'] as $index => $target) {
		$app = fixture($base, 'reserved-' . $index);
		package($app, 'test/other', [['target' => $target, 'source' => 'install/other.stub', 'type' => 'text', 'policy' => 'managed']], ['install/other.stub' => 'other']);
		expectFailure(fn() => ScaffoldManifestLocator::forAppRoot($app)->discover(), 'Installer metadata was accepted as scaffold.');
	}
	$app = fixture($base, 'unreserved');
	package($app, 'test/other', [['target' => 'var/state/citomni/other.php', 'source' => 'install/other.stub', 'type' => 'text', 'policy' => 'managed']], ['install/other.stub' => 'other']);
	check(count(ScaffoldManifestLocator::forAppRoot($app)->discover()) === 2, 'Unrelated application state was reserved.');
};
$tests['installer metadata stays reserved behind a symlinked alias'] = static function () use ($base): void {
	$app = fixture($base, 'reserved-alias');
	mkdir($app . '/var/state/citomni', 0775, true);
	if (!@symlink($app . '/var/state/citomni', $app . '/state-alias')) {
		skip('symlink creation is unavailable');
	}
	package($app, 'test/alias', [['target' => 'state-alias/installer.lock', 'source' => 'install/other.stub', 'type' => 'text', 'policy' => 'managed']], ['install/other.stub' => 'other']);
	expectFailure(fn() => ScaffoldManifestLocator::forAppRoot($app)->discover(), 'Metadata alias was accepted as scaffold.');
};
$tests['target containment protects vendor and folds case only when asked'] = static function () use ($base): void {
	check(Path::isInside('C:/App/vendor', 'c:/APP/VENDOR/pkg/file', true), 'Windows path case was not folded.');
	check(!Path::isInside('C:/App/vendor', 'C:/App/vendor-other', true), 'Path boundary was lost.');
	check(!Path::isInside('/app/vendor', '/app/VENDOR/pkg', false), 'Case-sensitive path identity was lost.');
	$app = fixture($base, 'vendor-guard');
	$guard = new PathGuard($app);
	expectFailure(fn() => $guard->resolveTarget('vendor/test/core/file'), 'Vendor target was accepted.');
	check(is_file($guard->resolveSource($app . '/vendor/test/core', 'install/tool.stub')), 'Vendor source was rejected.');
};
$tests['a symlinked alias of vendor is rejected as a target'] = static function () use ($base): void {
	$app = fixture($base, 'vendor-alias');
	if (!@symlink($app . '/vendor/test', $app . '/vendor-alias')) {
		skip('symlink creation is unavailable');
	}
	$guard = new PathGuard($app);
	expectFailure(fn() => $guard->resolveTarget('vendor-alias/core/file'), 'Vendor alias target was accepted.');
};
$tests['targets differing only in case collide on Windows'] = static function () use ($base): void {
	if (PHP_OS_FAMILY !== 'Windows') {
		skip('Windows only');
	}
	$app = fixture($base, 'case-collision');
	package($app, 'test/other', [['target' => 'BIN/TOOL', 'source' => 'install/other.stub', 'type' => 'text', 'policy' => 'managed']], ['install/other.stub' => 'other']);
	expectFailure(fn() => ScaffoldManifestLocator::forAppRoot($app)->discover(), 'Windows case alias collision was accepted.');
};
$tests['stale update and stale creation preserve intervening changes'] = static function () use ($base): void {
	$app = fixture($base, 'stale');
	installed($app);
	put($app . '/vendor/test/core/install/tool.stub', "tool version 2\n");
	[$plan, $apply] = engine($app, 'sync');
	put($app . '/bin/tool', 'editor change');
	$result = $apply->apply($plan);
	check(resultFile($result, 'bin/tool')['applied'] === 'conflict', 'Stale update did not conflict.');
	check(file_get_contents($app . '/bin/tool') === 'editor change', 'Stale update lost editor changes.');
	unlink($app . '/config/app.php');
	[$plan, $apply] = engine($app, 'repair');
	put($app . '/config/app.php', 'new app-owned file');
	$result = $apply->apply($plan);
	check(resultFile($result, 'config/app.php')['applied'] === 'conflict', 'Stale create did not conflict.');
	check(file_get_contents($app . '/config/app.php') === 'new app-owned file', 'Stale create overwrote a new file.');
};
$tests['unchanged environment targets are rechecked after planning'] = static function () use ($base): void {
	$app = fixture($base, 'stale-none');
	installed($app);
	[$plan, $apply] = engine($app, 'environment');
	put($app . '/public/environment.txt', 'editor change');
	$result = $apply->apply($plan, ['persist_state' => false]);
	check(!$result['ok'], 'Environment no-op accepted a changed target.');
};
$tests['equal bytes refresh source and placeholders for later repair'] = static function () use ($base): void {
	$app = fixture($base, 'same-bytes');
	put($app . '/vendor/test/core/install/dev.stub', 'example.test');
	put($app . '/vendor/test/core/install/prod.stub', '{{PROD_ROOT_HOST}}');
	installed($app);
	[$exit, $result, $out] = command($app, ['environment', 'prod', '--placeholder=PROD_ROOT_URL=https://example.test']);
	check($exit === 0, 'Same-byte switch failed. ' . $out);
	check(resultFile($result, 'public/environment.txt')['applied'] === 'registered', 'Same-byte switch failed to refresh state.');
	check($result['backup_dir'] === null, 'Same-byte switch created a backup.');
	unlink($app . '/public/environment.txt');
	[$exit, , $out] = command($app, ['repair']);
	check($exit === 0 && file_get_contents($app . '/public/environment.txt') === 'example.test', 'Repair lost prod rendering inputs. ' . $out);
};
$tests['root URL placeholders reject trailing slashes'] = static function () use ($base): void {
	$app = fixture($base, 'root-url-trailing-slash');

	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['PROD_ROOT_URL' => 'https://www.example.test/']];");
	try {
		(new PlaceholderResolver($app))->resolve();
		throw new CheckFailed('Trailing slash in PROD_ROOT_URL was accepted.');
	} catch (InstallerException $e) {
		check(
			$e->getMessage() === 'Placeholder {{PROD_ROOT_URL}} in installer config must not end with "/". Remove the trailing slash and retry.',
			'PROD_ROOT_URL trailing-slash error was not precise.'
		);
	}

	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['STAGE_ROOT_URL' => 'https://stage.example.test/']];");
	try {
		(new PlaceholderResolver($app))->resolve();
		throw new CheckFailed('Trailing slash in STAGE_ROOT_URL was accepted.');
	} catch (InstallerException $e) {
		check(
			$e->getMessage() === 'Placeholder {{STAGE_ROOT_URL}} in installer config must not end with "/". Remove the trailing slash and retry.',
			'STAGE_ROOT_URL trailing-slash error was not precise.'
		);
	}

	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['PROD_ROOT_URL' => 'https://www.example.test', 'STAGE_ROOT_URL' => 'https://stage.example.test']];");
	try {
		(new PlaceholderResolver($app))->resolve(['PROD_ROOT_URL' => 'https://override.example.test/']);
		throw new CheckFailed('Trailing slash in CLI PROD_ROOT_URL override was accepted.');
	} catch (InstallerException $e) {
		check(
			$e->getMessage() === 'Placeholder {{PROD_ROOT_URL}} in CLI overrides must not end with "/". Remove the trailing slash and retry.',
			'CLI root URL trailing-slash error was not precise.'
		);
	}

	$resolved = (new PlaceholderResolver($app))->resolve();
	check(($resolved['PROD_ROOT_URL'] ?? null) === 'https://www.example.test', 'Canonical PROD_ROOT_URL was not preserved.');
	check(($resolved['PROD_ROOT_HOST'] ?? null) === 'www.example.test', 'PROD_ROOT_HOST derivation changed.');
	check(($resolved['STAGE_ROOT_URL'] ?? null) === 'https://stage.example.test', 'Canonical STAGE_ROOT_URL was not preserved.');
	check(($resolved['STAGE_ROOT_HOST'] ?? null) === 'stage.example.test', 'STAGE_ROOT_HOST derivation changed.');
};
$tests['package scope cannot establish a global initial environment'] = static function () use ($base): void {
	$app = fixture($base, 'initial-scope');
	[$exit] = command($app, ['install', '--environment=dev', '--package=test/core']);
	check($exit === 2 && !ScaffoldState::forAppRoot($app)->exists(), 'Scoped initial install committed global state.');
	installed($app);
	[$exit] = command($app, ['install', '--environment=dev', '--package=test/core']);
	check($exit === 0, 'Scoped install after initial materialization should remain supported.');
};
$tests['rapid repeated overwrites preserve independent backups'] = static function () use ($base): void {
	$app = fixture($base, 'backups');
	installed($app);
	$dirs = [];
	foreach (['first edit', 'second edit'] as $bytes) {
		put($app . '/bin/tool', $bytes);
		[$plan, $apply] = engine($app, 'sync', [], ['force' => true, 'target' => 'bin/tool']);
		$result = $apply->apply($plan);
		check($result['ok'], 'Forced overwrite failed.');
		$dirs[] = $result['backup_dir'];
		check(file_get_contents($result['backup_dir'] . '/bin/tool') === $bytes, 'Backup lost overwritten bytes.');
	}
	check($dirs[0] !== $dirs[1], 'Two apply calls reused a backup directory.');
	check(file_get_contents($dirs[0] . '/bin/tool') === 'first edit', 'Later backup replaced an earlier backup.');
};
$tests['Composer project and vendor overrides fail before scaffold writes'] = static function () use ($base): void {
	$app = fixture($base, 'composer-context');
	put($app . '/alternate.json', '{}');
	mkdir($app . '/other-vendor');
	foreach (['COMPOSER' => $app . '/alternate.json', 'COMPOSER_VENDOR_DIR' => $app . '/other-vendor'] as $key => $value) {
		putenv($key . '=' . $value);
		try {
			[$exit] = command($app, ['install', '--environment=dev']);
			check($exit !== 0 && !is_file($app . '/bin/tool'), 'Composer override wrote scaffold.');
			check(!ScaffoldState::forAppRoot($app)->exists(), 'Composer override committed state.');
		} finally {
			putenv($key);
		}
	}
};
$tests['missing Composer fails without materializing files or state'] = static function () use ($base): void {
	$app = fixture($base, 'composer-unavailable');
	put($app . '/fail-version', '1');
	[$exit] = command($app, ['install', '--environment=dev']);
	check($exit !== 0 && !is_file($app . '/bin/tool') && !ScaffoldState::forAppRoot($app)->exists(), 'Missing Composer materialized the app.');
};
$tests['app lock excludes another writer and is held throughout Composer'] = static function () use ($base): void {
	$app = fixture($base, 'lock');
	$lock = new InstallerLock(new PathGuard($app));
	$lock->acquire();
	try {
		[$exit] = command($app, ['install', '--environment=dev']);
		check($exit === 4 && !is_file($app . '/bin/tool'), 'Competing writer was not excluded.');
	} finally {
		$lock->release();
	}
	put($app . '/check-lock', '1');
	installed($app);
	check(is_file($app . '/' . InstallerLock::RELATIVE_PATH), 'Lock file was removed, permitting split locks.');
};
$tests['dry run writes neither scaffold state nor lock and prints Composer plan'] = static function () use ($base): void {
	$app = fixture($base, 'dry-run');
	$composer = file_get_contents($app . '/composer.json');
	[$exit, , $output] = command($app, ['install', '--environment=dev', '--dry-run'], false);
	check($exit === 0 && str_contains($output, 'classmap-authoritative=false') && str_contains($output, 'dump-autoload --no-scripts'), 'Text dry-run omitted Composer plan.');
	check(!is_file($app . '/bin/tool') && !is_dir($app . '/var'), 'Dry-run created scaffold, state or lock metadata.');
	check(file_get_contents($app . '/composer.json') === $composer, 'Dry-run changed composer.json.');
};
$tests['switching dev, stage, prod and back keeps state, Composer posture, status and backups in step'] = static function () use ($base): void {
	$app = fixture($base, 'environment-cycle');
	// One environment source with a placeholder, so a switch must render, not copy.
	put($app . '/vendor/test/core/install/prod.stub', "prod {{APP_NAME}}\n");
	$rendered = ['dev' => "dev\n", 'stage' => "stage\n", 'prod' => "prod fixture\n"];
	$state = installed($app);
	$target = $app . '/public/environment.txt';
	$authoritative = static fn(): mixed => json_decode(file_get_contents($app . '/composer.json'), true)['config']['classmap-authoritative'] ?? null;

	$previous = 'dev';
	foreach (['stage', 'prod', 'dev'] as $next) {
		$posture = Environment::from($next)->classmapAuthoritative();

		// A dry run plans the switch and changes nothing.
		$before = [file_get_contents($state->path()), file_get_contents($app . '/composer.json'), file_get_contents($target)];
		[$exit, $dry, $output] = command($app, ['environment', $next, '--dry-run']);
		check($exit === 0 && ($dry['dry_run'] ?? null) === true && ($dry['environment'] ?? null) === $next, "Dry-run switch to {$next} failed. " . $output);
		check(resultFile($dry, 'public/environment.txt')['action'] === 'update', "Dry-run switch to {$next} planned no update of the environment target.");
		check(($dry['composer']['classmap_authoritative'] ?? null) === $posture && ($dry['composer']['applied'] ?? null) === false, "Dry-run switch to {$next} planned the wrong Composer posture.");
		check([file_get_contents($state->path()), file_get_contents($app . '/composer.json'), file_get_contents($target)] === $before, "Dry-run switch to {$next} changed state, composer.json or a target.");
		check(!is_dir((string)($dry['backup_dir'] ?? '')), "Dry-run switch to {$next} created its planned backup directory.");

		[$exit, $result, $output] = command($app, ['environment', $next]);
		check($exit === 0, "Switch to {$next} failed. " . $output);
		check($state->environment() === Environment::from($next), "Switch to {$next} recorded the wrong environment.");
		check($authoritative() === $posture, "Switch to {$next} left the wrong classmap-authoritative posture.");
		check(file_get_contents($target) === $rendered[$next], "Switch to {$next} did not render the {$next} source.");
		check(is_string($result['backup_dir'] ?? null) && file_get_contents($result['backup_dir'] . '/public/environment.txt') === $rendered[$previous], "The backup of the switch to {$next} lacks the {$previous} bytes.");

		[$exit, , $output] = command($app, ['status']);
		check($exit === 0, "Status after the switch to {$next} is not clean. " . $output);
		$previous = $next;
	}
};
$tests['failed environment switch retains old state and is recoverable'] = static function () use ($base): void {
	$app = fixture($base, 'switch-recovery');
	$state = installed($app);
	$before = file_get_contents($state->path());
	put($app . '/fail-dump', '1');
	[$exit] = command($app, ['environment', 'prod']);
	check($exit !== 0 && file_get_contents($state->path()) === $before, 'Failed switch committed state or baselines.');
	check(file_get_contents($app . '/public/environment.txt') === "prod\n", 'Fixture failed before the intended Composer stage.');
	unlink($app . '/fail-dump');
	[$exit, $result] = command($app, ['environment', 'prod']);
	check($exit === 0 && $state->environment() === Environment::PROD, 'Environment retry failed.');
	check($result['backup_dir'] === null, 'Retry backed up already-correct files.');
};
$tests['bin/citomni-installer runs from the application root through a Composer proxy'] = static function () use ($base): void {
	$app = fixture($base, 'bin-proxy');
	$src = (string)realpath(__DIR__ . '/../../src');
	$bin = (string)realpath(__DIR__ . '/../../bin/citomni-installer');

	// The autoloader the proxy announces: this checkout's sources, as Composer would map them.
	put($app . '/vendor/installer-autoload.php', "<?php\n(static function (string \$src): void {\n" . <<<'PHP'
	spl_autoload_register(static function (string $class) use ($src): void {
		$prefix = 'CitOmni\\Installer\\';
		if (str_starts_with($class, $prefix)) {
			require $src . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		}
	});
PHP . "\n})(" . var_export($src, true) . ");\n");
	// The PHP proxy Composer 2 writes to vendor/bin; vendor\bin\*.bat runs the same file.
	put($app . '/vendor/bin/citomni-installer', "<?php\n\$GLOBALS['_composer_bin_dir'] = __DIR__;\n\$GLOBALS['_composer_autoload_path'] = __DIR__ . '/../installer-autoload.php';\nreturn include " . var_export($bin, true) . ";\n");

	[$exit, $out, $err] = child([...php(), $app . '/vendor/bin/citomni-installer', 'install', '--environment=dev', '--format=json'], $app);
	$result = json_decode($out, true);
	check($exit === 0 && ($result['ok'] ?? null) === true, 'The bin script did not install through the proxy. ' . $out . $err);
	check(is_file($app . '/bin/tool') && ScaffoldState::forAppRoot($app)->environment() === Environment::DEV, 'The bin script did not materialize the application it was run from.');

	[$exit, , $err] = child([...php(), $app . '/vendor/bin/citomni-installer', 'status'], $app . '/config');
	check($exit === 6 && str_contains($err, 'Not a project root'), 'The bin script accepted a working directory without composer.json. ' . $err);
};
$tests['unsafe state paths fail and doctor reports write-access failure'] = static function () use ($base): void {
	$app = fixture($base, 'state-symlink');
	mkdir($app . '/var', 0775, true);
	$outside = $base . '/external-state';
	mkdir($outside);
	if (!@symlink($outside, $app . '/var/state')) {
		skip('symlink creation is unavailable');
	}
	expectFailure(fn() => ScaffoldState::forAppRoot($app)->writePackagesAndEnvironment([], Environment::DEV), 'State escaped application root.');
	[$exit, $result] = command($app, ['doctor']);
	check($exit !== 0, 'Doctor accepted an unsafe state path.');
	$checks = array_column($result['checks'], null, 'name');
	check($checks['write_access']['status'] === 'fail', 'Doctor silently skipped unsafe write access.');
	check(scandir($outside) === ['.', '..'], 'Unsafe state write reached the external directory.');
};
$tests['atomic replacement preserves restrictive and executable Unix modes'] = static function () use ($base): void {
	if (PHP_OS_FAMILY === 'Windows') {
		skip('Unix permission bits do not apply on Windows');
	}
	foreach ([0600, 0755] as $mode) {
		$path = $base . '/mode-' . $mode;
		put($path, 'before');
		chmod($path, $mode);
		AtomicFileWriter::write($path, 'after');
		clearstatcache(true, $path);
		check((fileperms($path) & 0777) === $mode && file_get_contents($path) === 'after', 'Atomic replacement changed file permissions.');
	}
};
$tests['foreign Composer InstalledVersions cannot redirect discovery'] = static function () use ($base): void {
	$app = fixture($base, 'discovery');
	$foreign = $base . '/foreign-package';
	mkdir($foreign);
	$code = '<?php namespace Composer; class InstalledVersions { public static function isInstalled($n) { return true; } public static function getInstallPath($n) { return ' . var_export($foreign, true) . '; } public static function getPrettyVersion($n) { return "foreign"; } }';
	put($base . '/foreign-versions.php', $code);
	require $base . '/foreign-versions.php';
	$data = ComposerPackageDiscovery::forAppRoot($app)->installedPackages()['test/core'];
	check($data['root'] === realpath($app . '/vendor/test/core') && $data['version'] === '1.0.0', 'Discovery mixed foreign autoload metadata into app packages.');
};
$tests['apply IO failures map to exit 6 and unknown status packages fail'] = static function () use ($base): void {
	$app = fixture($base, 'io-exit');
	installed($app);
	put($app . '/bin/tool', 'local edit');
	mkdir($app . '/bin/tool.new');
	[$exit, $result] = command($app, ['sync', 'bin/tool']);
	check($exit === 6 && resultFile($result, 'bin/tool')['error_type'] === 'io', 'Filesystem failure lost its IO exit code.');
	[$exit] = command($app, ['status', '--package=test/missing']);
	check($exit !== 0, 'Unknown status package falsely succeeded.');
};
$tests['migrate rebuilds legacy materialization from current manifests'] = static function () use ($base): void {
	$app = fixture($base, 'migrate-legacy');
	put($app . '/public/environment.txt', "legacy dev\n");
	put($app . '/bin/tool', "legacy tool\n");
	$customConfig = "<?php return ['name' => 'local custom'];\n";
	put($app . '/config/app.php', $customConfig);
	$legacyState = [
		'format_version' => 1,
		'generated_by' => 'citomni/installer',
		'generated_at' => '2026-01-01T00:00:00+00:00',
		'packages' => ['obsolete/package' => ['files' => ['obsolete.txt' => ['policy' => 'managed']]]],
	];
	$statePath = $app . '/' . ScaffoldState::RELATIVE_PATH;
	put($statePath, '<?php return ' . var_export($legacyState, true) . ';');
	$legacyStateBytes = file_get_contents($statePath);

	[$exit, $result, $output] = command($app, ['migrate', '--environment=dev']);
	check($exit === 0, 'Create-only app differences must be advisory during migrate. ' . $output);
	check(file_get_contents($app . '/public/environment.txt') === "dev\n", 'Migration did not refresh the environment-aware target.');
	check(file_get_contents($app . '/bin/tool') === "tool version 1\n", 'Migration did not refresh an ordinary managed target.');
	check(file_get_contents($app . '/config/app.php') === $customConfig, 'Migration overwrote an existing create-only target.');
	check(is_file($app . '/config/app.php.new'), 'Migration did not write the create-only review sidecar.');
	check(file_get_contents($app . '/config/app.php.new') === "<?php return ['name' => 'fixture'];\n", 'Migration sidecar does not contain the current rendered scaffold.');
	check(($result['state_written'] ?? false) === true, 'Advisory create-only review prevented v2 state commit.');
	check(($result['composer']['applied'] ?? false) === true, 'Advisory create-only review prevented Composer posture.');
	check(($result['migration']['blocking_manual_review'] ?? ['unexpected']) === [], 'Create-only review was incorrectly classified as blocking.');
	$advisory = $result['migration']['advisory_manual_review'] ?? [];
	check(count($advisory) === 1 && ($advisory[0]['target'] ?? null) === 'config/app.php', 'Create-only review was not classified as advisory.');

	$backupDir = (string)$result['backup_dir'];
	$stateBackup = $backupDir . '/' . ScaffoldState::RELATIVE_PATH;
	check(is_file($stateBackup), 'Migration did not back up legacy state.');
	check(file_get_contents($stateBackup) === $legacyStateBytes, 'Legacy state backup bytes differ from the original.');
	check(is_file($backupDir . '/public/environment.txt'), 'Migration did not back up the replaced environment target.');
	check(is_file($backupDir . '/bin/tool'), 'Migration did not back up the replaced managed target.');

	$state = ScaffoldState::forAppRoot($app);
	check($state->environment() === Environment::DEV, 'Migration did not commit v2 dev state.');
	$validated = $state->read();
	check(($validated['format_version'] ?? null) === ScaffoldState::FORMAT_VERSION, 'Migration did not write the current state format.');
	check(!isset($validated['packages']['obsolete/package']), 'Migration copied obsolete legacy package state into v2.');
};

$tests['migrate dry-run is read-only and interrupted migration can resume without state'] = static function () use ($base): void {
	$app = fixture($base, 'migrate-dry-run');
	put($app . '/public/environment.txt', "legacy dev\n");
	put($app . '/bin/tool', "legacy tool\n");
	$statePath = $app . '/' . ScaffoldState::RELATIVE_PATH;
	put($statePath, "<?php return ['format_version' => 1, 'generated_by' => 'citomni/installer', 'packages' => []];");
	$beforeState = file_get_contents($statePath);
	$beforeComposer = file_get_contents($app . '/composer.json');

	[$exit, $result, $output] = command($app, ['migrate', '--environment=dev', '--dry-run']);
	check($exit === 0, 'Migration dry-run failed. ' . $output);
	check(file_get_contents($statePath) === $beforeState, 'Migration dry-run changed legacy state.');
	check(file_get_contents($app . '/public/environment.txt') === "legacy dev\n", 'Migration dry-run changed scaffold.');
	check(file_get_contents($app . '/composer.json') === $beforeComposer, 'Migration dry-run changed Composer posture.');
	check(!is_dir((string)$result['backup_dir']), 'Migration dry-run created the planned backup directory.');

	unlink($statePath);
	[$exit, , $output] = command($app, ['migrate', '--environment=dev']);
	check($exit === 0, 'Migration could not resume after legacy state was already removed. ' . $output);
	check(ScaffoldState::forAppRoot($app)->environment() === Environment::DEV, 'Resumed migration did not commit current state.');
};

$tests['migrate reconciles an already current v2 application and defaults to dev'] = static function () use ($base): void {
	$app = fixture($base, 'migrate-current');
	installed($app);

	[$exit, $result, $output] = command($app, ['migrate']);
	check($exit === 0, 'Current v2 migration reconciliation failed. ' . $output);
	check(($result['environment'] ?? null) === 'dev', 'Migrate without --environment did not default to dev.');
	check(($result['migration']['mode'] ?? null) === 'reconcile_v2', 'Current v2 migrate did not enter reconciliation mode.');
	check(ScaffoldState::forAppRoot($app)->environment() === Environment::DEV, 'Current v2 reconciliation lost the recorded environment.');
	check(resultFile($result, 'config/app.php')['applied'] === 'skipped', 'Reconciliation recorded a clean create-only target again although its record was current.');

	put($app . '/bin/tool', "local managed edit\n");
	put($app . '/bin/tool.new', "stale generated sidecar\n");
	[$exit, $result, $output] = command($app, ['migrate']);
	check($exit === 4, 'Locally modified managed v2 target did not require manual review. ' . $output);
	check(file_get_contents($app . '/bin/tool') === "local managed edit\n", 'V2 migrate overwrote a locally modified managed target.');
	check(file_get_contents($app . '/bin/tool.new') === "tool version 1\n", 'V2 migrate did not overwrite the stale managed .new sidecar with current desired bytes.');
};

$tests['blocked v2 migrate can adopt managed bytes already advanced by the previous attempt'] = static function () use ($base): void {
	$app = fixture($base, 'migrate-forward-recovery');
	installed($app);
	put($app . '/vendor/test/core/install/tool.stub', "tool version 2\n");
	put($app . '/public/environment.txt', "local managed edit\n");

	[$exit, $result, $output] = command($app, ['migrate']);
	check($exit === 4, 'Expected locally modified managed target to block state commit. ' . $output);
	check(file_get_contents($app . '/bin/tool') === "tool version 2\n", 'First blocked migrate did not advance the clean managed target.');
	check(file_get_contents($app . '/public/environment.txt') === "local managed edit\n", 'Blocked migrate overwrote the locally modified managed target.');
	check(!($result['state_written'] ?? true), 'Blocked migrate unexpectedly committed v2 state.');

	[$exit, $result, $output] = command($app, ['migrate']);
	check($exit === 4, 'Second migrate should still report the unresolved managed local difference. ' . $output);
	$tool = resultFile($result, 'bin/tool');
	check(($tool['applied'] ?? null) === 'registered', 'Second migrate misclassified already-current managed bytes as a local edit.');
	check(($tool['reason'] ?? null) === 'adopt_current_migration_baseline', 'Second migrate did not use forward-recovery baseline adoption.');
};

$tests['migrate default dev safely switches a current v2 prod environment'] = static function () use ($base): void {
	$app = fixture($base, 'migrate-default-dev');
	installed($app);
	[$exit, , $output] = command($app, ['environment', 'prod']);
	check($exit === 0, 'Fixture could not switch to prod before default-dev migrate. ' . $output);
	check(ScaffoldState::forAppRoot($app)->environment() === Environment::PROD, 'Fixture did not enter prod.');

	[$exit, $result, $output] = command($app, ['migrate']);
	check($exit === 0, 'Migrate without environment did not safely switch current v2 prod to dev. ' . $output);
	check(($result['environment'] ?? null) === 'dev', 'Default migrate environment was not dev.');
	check(ScaffoldState::forAppRoot($app)->environment() === Environment::DEV, 'Default migrate did not persist dev environment.');
	check(file_get_contents($app . '/public/environment.txt') === "dev\n", 'Default migrate did not materialize dev environment bytes.');
	$environmentFile = resultFile($result, 'public/environment.txt');
	check(isset($environmentFile['backup_path']), 'Default prod-to-dev reconciliation did not back up the environment-aware target.');
};

$tests['migrate PHP lint failures are reported and return manual-action exit'] = static function () use ($base): void {
	$app = fixture($base, 'migrate-lint');
	installed($app);
	put($app . '/src/Bad.php', "<?php\nreturn [;\n");

	[$exit, $result, $output] = command($app, ['migrate']);
	check($exit === 4, 'PHP lint failure did not produce manual-action exit. ' . $output);
	$lint = $result['migration']['php_lint'] ?? null;
	check(is_array($lint) && ($lint['failed'] ?? 0) === 1, 'Migration did not report the PHP lint failure.');
	$paths = array_column($lint['files'] ?? [], 'path');
	check(in_array('src/Bad.php', $paths, true), 'Migration PHP lint omitted the invalid app source.');
	$reportPath = (string)($result['migration_report'] ?? '');
	check(is_file($reportPath), 'Migration with lint failure did not write its report.');
	$report = file_get_contents($reportPath);
	check(str_contains($report, '## PHP lint') && str_contains($report, 'src/Bad.php'), 'Migration report omitted PHP lint output.');
};

$tests['app-skeleton audit ignores line endings and one final newline but reports content drift'] = static function () use ($base): void {
	$app = $base . '/apps/app-skeleton-text-compare';
	mkdir($app, 0775, true);
	put($app . '/.gitignore', "vendor\r\nvar/cache");

	$audit = new AuditAppSkeletonMigration(new PathGuard($app));
	$reference = [
		'sha' => str_repeat('a', 40),
		'files' => [
			'.gitignore' => [
				'url' => 'https://example.invalid/.gitignore',
				'bytes' => "vendor\nvar/cache\n",
			],
		],
	];

	$result = $audit->apply($reference, false);
	check(($result['files'][0]['status'] ?? null) === 'identical', 'Line-ending/final-newline-only app-skeleton difference was not ignored.');
	check(($result['manual_review'] ?? ['unexpected']) === [], 'Line-ending/final-newline-only app-skeleton difference became advisory.');
	check(!is_file($app . '/.gitignore.new'), 'Line-ending/final-newline-only app-skeleton difference wrote a sidecar.');

	put($app . '/.gitignore', "vendor\r\nvar/logs\r\n");
	$result = $audit->apply($reference, false);
	check(($result['files'][0]['status'] ?? null) === 'different', 'Real app-skeleton content drift was ignored.');
	check(count($result['manual_review'] ?? []) === 1, 'Real app-skeleton content drift was not advisory.');
	check(file_get_contents($app . '/.gitignore.new') === "vendor\nvar/cache\n", 'App-skeleton content drift sidecar does not contain current reference bytes.');
};

$tests['migrate lists percent-style source files when missing placeholders stop early'] = static function () use ($base): void {
	$app = fixture($base, 'migrate-source-warning-early');
	installed($app);
	put(
		$app . '/vendor/test/core/install/config.stub',
		"<?php\n// %LEGACY_TOKEN%\nreturn ['name' => '{{MISSING_NAME}}'];\n"
	);

	[$exit, $result] = command($app, ['migrate']);
	check($exit === 1, 'Missing placeholder did not stop migration before apply.');
	$error = (string)($result['error'] ?? '');
	check(str_contains($error, 'MISSING_NAME'), 'Early migration error omitted the missing placeholder.');
	check(str_contains($error, 'test/core — install/config.stub → config/app.php'), 'Early migration error omitted the percent-style source and target.');
};

$tests['migrate reports percent-style tokens in current scaffold sources without blocking'] = static function () use ($base): void {
	$app = fixture($base, 'migrate-source-warning');
	installed($app);
	put(
		$app . '/vendor/test/core/install/config.stub',
		"<?php\n// %LEGACY_TOKEN%\nreturn ['name' => '{{APP_NAME}}'];\n"
	);

	[$exit, $result, $output] = command($app, ['migrate']);
	check($exit === 0, 'Advisory percent-style source token changed migrate exit behavior. ' . $output);
	$warnings = $result['migration']['scaffold_source_warnings'] ?? null;
	check(is_array($warnings) && ($warnings['file_count'] ?? 0) === 1, 'Migration did not report the current scaffold source warning.');
	check(($warnings['token_count'] ?? 0) === 1, 'Migration source warning token count is wrong.');
	check(($warnings['files'][0]['tokens'][0] ?? null) === '%LEGACY_TOKEN%', 'Migration source warning omitted the percent-style token.');
	$reportPath = (string)($result['migration_report'] ?? '');
	check(is_file($reportPath), 'Migration source warning did not produce its report.');
	$report = file_get_contents($reportPath);
	check(str_contains($report, '## Current scaffold source warnings') && str_contains($report, '%LEGACY_TOKEN%'), 'Migration report omitted the source warning details.');
};

$tests['migrate lists retired scaffold files that still exist without blocking or touching them'] = static function () use ($base): void {
	$app = fixture($base, 'migrate-retired');
	installed($app);
	// The package stops declaring its managed entry point and its create-only config.
	manifest($app, 'test/core', [
		['target' => 'public/environment.txt', 'type' => 'text', 'policy' => 'managed', 'environments' => [
			'dev' => ['source' => 'install/dev.stub'],
			'stage' => ['source' => 'install/stage.stub'],
			'prod' => ['source' => 'install/prod.stub'],
		]],
	]);

	[$exit, $result, $output] = command($app, ['migrate']);
	check($exit === 0, 'Retired scaffold files changed migrate exit behavior. ' . $output);
	$retired = array_column($result['migration']['retired_scaffold_files'] ?? [], 'status', 'target');
	check($retired === ['bin/tool' => 'unmodified', 'config/app.php' => 'app_owned'], 'Migrate did not list the retired files with their status: ' . json_encode($retired));
	$report = file_get_contents((string)($result['migration_report'] ?? ''));
	$section = strpos($report, '### Retired scaffold files');
	check(
		$section !== false && $section > strpos($report, '### Advisory create-only scaffold files') && $section < strpos($report, '### PHP lint failures'),
		'Migration report does not list retired files right after the create-only review.'
	);
	check(str_contains($report, '- `test/core: bin/tool` — unmodified'), 'Migration report omitted the retired managed file.');

	put($app . '/bin/tool', "local edit\n");
	unlink($app . '/config/app.php');
	[$exit, $result, $output] = command($app, ['migrate']);
	check($exit === 0, 'A locally modified retired file changed migrate exit behavior. ' . $output);
	$retired = array_column($result['migration']['retired_scaffold_files'] ?? [], 'status', 'target');
	check($retired === ['bin/tool' => 'local_modified'], 'Migrate did not keep listing the remaining retired file: ' . json_encode($retired));
	check(file_get_contents($app . '/bin/tool') === "local edit\n", 'Migrate changed a retired file.');
};

$tests['migration report sorts create-only review by app path and uses readable unique names'] = static function () use ($base): void {
	$app = $base . '/apps/migration-report-order';
	mkdir($app, 0775, true);

	$result = [
		'environment' => 'dev',
		'ok' => true,
		'state_written' => true,
		'packages' => [],
		'migration' => [
			'mode' => 'rebuild_legacy',
			'blocking_manual_review' => [],
			'advisory_manual_review' => [
				['package' => 'citomni/http', 'target' => 'templates/public/helloworld.html', 'reason' => 'migration_content_difference'],
				['package' => 'citomni/kernel', 'target' => 'config/providers.php', 'reason' => 'migration_php_code_difference'],
				['package' => 'citomni/http', 'target' => 'src/Http/Controller/AppController.php', 'reason' => 'migration_php_code_difference'],
				['package' => 'citomni/http', 'target' => 'config/citomni_http_cfg.php', 'reason' => 'migration_php_code_difference'],
				['package' => 'citomni/cli', 'target' => 'config/citomni_cli_cfg.php', 'reason' => 'migration_php_code_difference'],
			],
			'app_skeleton' => ['available' => false, 'manual_review' => [], 'error' => 'fixture'],
			'installer_config' => [],
			'php_lint' => [],
			'scaffold_source_warnings' => ['file_count' => 0, 'files' => []],
			'scaffold_diffs' => [],
		],
	];

	$writer = new MigrationReportWriter(new PathGuard($app));
	$firstPath = $writer->write($result);
	$secondPath = $writer->write($result);
	check($firstPath !== $secondPath, 'Migration report naming reused an existing path.');
	check(
		preg_match('/^citomni-installer-migration-\\d{8}T\\d{4}Z(?:-\\d+)?\\.md$/', basename($firstPath)) === 1,
		'Migration report filename is not human-readable.'
	);
	check(
		preg_match('/^citomni-installer-migration-\\d{8}T\\d{4}Z(?:-\\d+)?\\.md$/', basename($secondPath)) === 1,
		'Second migration report filename is not human-readable.'
	);

	$report = file_get_contents($firstPath);
	$ordered = [
		'`citomni/cli: config/citomni_cli_cfg.php`',
		'`citomni/http: config/citomni_http_cfg.php`',
		'`citomni/kernel: config/providers.php`',
		'`citomni/http: src/Http/Controller/AppController.php`',
		'`citomni/http: templates/public/helloworld.html`',
	];
	$previous = -1;
	foreach ($ordered as $line) {
		$position = strpos($report, $line);
		check($position !== false, 'Migration report omitted expected advisory item: ' . $line);
		check($position > $previous, 'Migration report advisory items are not sorted by app target path.');
		$previous = $position;
	}
};


$tests['migration diagnostics omit secret and sensitive config diffs while keeping safe diffs'] = static function () use ($base): void {
	$app = $base . '/apps/secret-diff-redaction';
	$pkg = $base . '/secret-diff-package';
	mkdir($app . '/var/secrets', 0775, true);
	mkdir($app . '/config', 0775, true);
	mkdir($pkg, 0775, true);

	$secretValue = 'LOCAL_SUPER_SECRET_123';
	$configSecretValue = 'LOCAL_SMTP_PASSWORD_456';
	put($app . '/var/secrets/app.secret.dev.php', "<?php return ['secret' => '{$secretValue}'];\n");
	put($pkg . '/secret.stub', "<?php return ['secret' => 'REPLACE_ME'];\n");
	put($app . '/var/secrets/example.php.tpl', "<?php return ['example' => 'LOCAL_TEMPLATE'];\n");
	put($pkg . '/template.stub', "<?php return ['example' => 'CURRENT_TEMPLATE'];\n");
	put($app . '/config/mail.php', "<?php return ['smtp' => ['smtp_password' => '{$configSecretValue}']];\n");
	put($pkg . '/mail.stub', "<?php return ['smtp' => ['smtp_password' => 'CURRENT_PLACEHOLDER']];\n");
	put($app . '/config/safe.php', "<?php\n// password is documentation only\nreturn ['label' => 'password', 'mode' => 'LOCAL'];\n");
	put($pkg . '/safe.stub', "<?php return ['label' => 'password', 'mode' => 'CURRENT'];\n");

	$plan = [
		'packages' => [[
			'name' => 'test/secrets',
			'files' => [
				[
					'target' => 'var/secrets/app.secret.dev.php',
					'action' => 'write_new',
					'reason' => 'migration_php_code_difference',
					'_apply' => [
						'target_abs' => $app . '/var/secrets/app.secret.dev.php',
						'source_abs' => $pkg . '/secret.stub',
						'placeholders' => [],
					],
				],
				[
					'target' => 'var/secrets/example.php.tpl',
					'action' => 'update',
					'reason' => 'migration_template_refresh',
					'_apply' => [
						'target_abs' => $app . '/var/secrets/example.php.tpl',
						'source_abs' => $pkg . '/template.stub',
						'placeholders' => [],
					],
				],
				[
					'target' => 'config/mail.php',
					'action' => 'write_new',
					'reason' => 'migration_php_code_difference',
					'_apply' => [
						'target_abs' => $app . '/config/mail.php',
						'source_abs' => $pkg . '/mail.stub',
						'placeholders' => [],
					],
				],
				[
					'target' => 'config/safe.php',
					'action' => 'write_new',
					'reason' => 'migration_php_code_difference',
					'_apply' => [
						'target_abs' => $app . '/config/safe.php',
						'source_abs' => $pkg . '/safe.stub',
						'placeholders' => [],
					],
				],
			],
		]],
	];

	$diagnostics = new BuildMigrationDiagnostics(new PathGuard($app), new ScaffoldRenderer(), new PlaceholderResolver($app));
	$details = $diagnostics->inspectPlan($plan)['scaffold_diffs'];
	$secret = $details[0];
	$template = $details[1];
	$configSecret = $details[2];
	$safeConfig = $details[3];
	check(($secret['diff_omitted_reason'] ?? null) === 'sensitive_target', 'Sensitive secret target was not marked as redacted.');
	check(!isset($secret['diff']), 'Sensitive secret target still contains diff content.');
	check(($configSecret['diff_omitted_reason'] ?? null) === 'sensitive_config_key', 'Sensitive config key was not marked as redacted.');
	check(!isset($configSecret['diff']), 'Sensitive config target still contains diff content.');
	$encodedDetails = json_encode($details);
	check(!str_contains($encodedDetails, $secretValue), 'Sensitive local secret leaked into migration diagnostics JSON.');
	check(!str_contains($encodedDetails, $configSecretValue), 'Sensitive config value leaked into migration diagnostics JSON.');
	check(str_contains((string)($template['diff'] ?? ''), 'LOCAL_TEMPLATE'), 'Secret template target unexpectedly lost its review diff.');
	check(str_contains((string)($safeConfig['diff'] ?? ''), "'mode' => 'LOCAL'"), 'Config comment/value containing a sensitive word incorrectly suppressed the diff.');

	$result = [
		'environment' => 'dev',
		'ok' => false,
		'state_written' => false,
		'packages' => [[
			'name' => 'test/secrets',
			'files' => [
				[
					'target' => 'var/secrets/app.secret.dev.php',
					'applied' => 'wrote_new',
					'reason' => 'migration_php_code_difference',
					'new_path' => $app . '/var/secrets/app.secret.dev.php.new',
				],
				[
					'target' => 'config/mail.php',
					'applied' => 'wrote_new',
					'reason' => 'migration_php_code_difference',
					'new_path' => $app . '/config/mail.php.new',
				],
			],
		]],
		'migration' => [
			'mode' => 'rebuild_legacy',
			'blocking_manual_review' => [],
			'app_skeleton' => ['available' => false, 'manual_review' => [], 'error' => 'fixture'],
			'installer_config' => [],
			'php_lint' => [],
			'scaffold_source_warnings' => ['file_count' => 0, 'files' => []],
			'scaffold_diffs' => [$secret, $configSecret],
		],
	];
	$reportPath = (new MigrationReportWriter(new PathGuard($app)))->write($result);
	$report = file_get_contents($reportPath);
	check(str_contains($report, 'Diff: omitted because the target is sensitive'), 'Migration report omitted the sensitive-target notice.');
	check(str_contains($report, 'Diff: omitted because the config target contains a potentially sensitive key'), 'Migration report omitted the sensitive-config notice.');
	check(!str_contains($report, $secretValue), 'Migration report leaked the local secret value.');
	check(!str_contains($report, $configSecretValue), 'Migration report leaked the sensitive config value.');
};

$tests['state format and environment-switch boundaries remain strict'] = static function () use ($base): void {
	$app = fixture($base, 'boundaries');
	$state = installed($app);
	$before = file_get_contents($state->path());
	[$exit] = command($app, ['install', '--environment=prod', '--force=yes']);
	check($exit === 4 && file_get_contents($state->path()) === $before, 'Install became an environment-switch interface.');
	[$exit] = command($app, ['sync', '--environment=prod']);
	check($exit === 2, 'Sync accepted an explicit environment.');
	put($state->path(), "<?php return ['format_version' => 1, 'packages' => []];");
	[$exit] = command($app, ['environment', 'prod']);
	check($exit === 5, 'Legacy state was migrated or accepted.');
};

$tests['install leaves a clean drifted environment baseline to sync'] = static function () use ($base): void {
	$app = fixture($base, 'environment-drift');
	installed($app);
	put($app . '/vendor/test/core/install/dev.stub', "dev version 2\n");

	[$exit, $result, $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0, 'Install treated a clean drifted baseline of the same environment as a conflict. ' . $output);
	$target = resultFile($result, 'public/environment.txt');
	check($target['status'] === 'update_available' && $target['applied'] === 'skipped', 'Install did not leave the drifted environment target to sync.');
	check(file_get_contents($app . '/public/environment.txt') === "dev\n", 'Install rewrote a clean drifted environment target.');

	[$exit] = command($app, ['status']);
	check($exit === 3, 'Status did not report the drifted environment target as an update.');
	[$exit, , $output] = command($app, ['sync']);
	check($exit === 0 && file_get_contents($app . '/public/environment.txt') === "dev version 2\n", 'Sync did not update the drifted environment target. ' . $output);
};

$tests['a sync conflict ends when the managed file holds the current rendering'] = static function () use ($base): void {
	$app = fixture($base, 'sync-conflict-end');
	installed($app);
	put($app . '/vendor/test/core/install/tool.stub', "tool version 2\n");
	put($app . '/bin/tool', "local edit\n");

	foreach (['first', 'second'] as $run) {
		[$exit, $result, $output] = command($app, ['sync']);
		check($exit === 4 && resultFile($result, 'bin/tool')['applied'] === 'wrote_new', "The {$run} sync of an edited file reported no conflict. " . $output);
		check(\file_get_contents($app . '/bin/tool') === "local edit\n", 'Sync overwrote a local edit.');
	}

	// The developer settles the conflict with the generated file.
	\rename($app . '/bin/tool.new', $app . '/bin/tool');
	[$exit, $result, $output] = command($app, ['sync']);
	check($exit === 0 && resultFile($result, 'bin/tool')['applied'] === 'registered' && $result['state_written'] === true, 'Sync did not record the settled file. ' . $output);
	check(!\file_exists($app . '/bin/tool.new'), 'Sync wrote .new for a file that holds the current rendering.');

	[$exit, $result, $output] = command($app, ['sync']);
	check($exit === 0 && resultFile($result, 'bin/tool')['applied'] === 'skipped' && $result['state_written'] === false, 'The next sync still had something to do. ' . $output);
	[$exit, , $output] = command($app, ['status']);
	check($exit === 0, 'Status still reported the settled conflict. ' . $output);
};

$tests['install names every blocking target before writing'] = static function () use ($base): void {
	$app = fixture($base, 'environment-conflict');
	put($app . '/public/environment.txt', "stale dev\n");
	put($app . '/bin/tool', "local tool\n");

	[$exit, $result] = command($app, ['install', '--environment=dev']);
	$error = (string)($result['error'] ?? '');
	check($exit === 4, 'An unrecognized environment-aware target did not conflict.');
	check(str_contains($error, '- test/core public/environment.txt: unknown_existing'), 'Conflict message did not name the environment-aware target. ' . $error);
	check(str_contains($error, '- test/core bin/tool: unknown_existing'), 'Conflict message omitted an ordinary blocking target. ' . $error);
	check(str_contains($error, 'cannot be told apart'), 'Conflict message did not explain unknown_existing.');
	$files = $result['packages'][0]['files'] ?? [];
	check(array_column($files, 'target') === ['public/environment.txt', 'bin/tool'], 'JSON did not list exactly the blocking targets.');
	check(array_unique(array_column($files, 'action')) === ['conflict'], 'JSON blocking targets lost their conflict action.');
	check(!is_file($app . '/config/app.php') && !ScaffoldState::forAppRoot($app)->exists(), 'A blocked install wrote scaffold or state.');

	[$exit, , $output] = command($app, ['install', '--environment=dev'], false);
	check($exit === 4 && str_contains($output, 'public/environment.txt: unknown_existing'), 'Text output omitted the blocking target.');
};

$tests['install reports a local edit of an environment-aware target'] = static function () use ($base): void {
	$app = fixture($base, 'environment-local-edit');
	installed($app);
	put($app . '/public/environment.txt', "edited\n");

	[$exit, $result] = command($app, ['install', '--environment=dev']);
	$error = (string)($result['error'] ?? '');
	check($exit === 4 && str_contains($error, 'public/environment.txt: local_modified'), 'Local edit was not reported as local_modified. ' . $error);
	check(!str_contains($error, 'different_environment'), 'Local edit was still reported as another environment.');
	check(file_get_contents($app . '/public/environment.txt') === "edited\n", 'Blocked install overwrote a local edit.');
};

$tests['gitignore block follows every installed manifest'] = static function () use ($base): void {
	$app = fixture($base, 'gitignore-block');
	$runtime = ['/var/cache/*', '/var/backups/*', '/var/backups/flags/*', '!/var/cache/.gitkeep', '!/var/backups/flags/', '!/var/backups/flags/.gitkeep'];
	package($app, 'test/runtime', [], [], $runtime);
	$appRules = "# Application rules\n/node_modules/";
	put($app . '/.gitignore', $appRules);

	[$exit, $result, $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0, 'Install with a .gitignore failed. ' . $output);
	check(($result['gitignore']['applied'] ?? null) === 'updated' && ($result['gitignore']['reason'] ?? null) === 'block_missing', 'Install did not insert the block.');
	check(($result['gitignore']['newly_ignored'] ?? null) === ['bin/tool', 'public/environment.txt'], 'Newly ignored managed targets were not reported.');

	$bytes = file_get_contents($app . '/.gitignore');
	check(str_starts_with($bytes, GitignoreBlock::BEGIN . "\n"), 'The block was not inserted at the top.');
	check(str_ends_with($bytes, GitignoreBlock::END . "\n\n" . $appRules), 'Application rules after the block changed.');
	$order = ['/var/backups/*', '/var/backups/flags/*', '/var/cache/*', '!/var/backups/flags/', '!/var/backups/flags/.gitkeep', '!/var/cache/.gitkeep', '/bin/tool', '/public/environment.txt'];
	$previous = -1;
	foreach ($order as $line) {
		$position = strpos($bytes, "\n" . $line . "\n");
		check($position !== false && $position > $previous, 'Block line missing or out of order: ' . $line);
		$previous = $position;
	}
	check(!str_contains($bytes, '/config/app.php'), 'A create-only target was ignored.');

	[$exit, $status] = command($app, ['status']);
	check($exit === 0 && ($status['gitignore']['status'] ?? null) === 'up_to_date', 'Status did not accept the fresh block.');
	foreach ([['sync', '--package=test/core'], ['install', '--environment=dev', '--package=test/core']] as $scoped) {
		[$exit, $result] = command($app, $scoped);
		check($exit === 0 && ($result['gitignore']['applied'] ?? null) === 'skipped', 'A package-scoped run changed the block: ' . implode(' ', $scoped));
		check(file_get_contents($app . '/.gitignore') === $bytes, 'A package-scoped run dropped rules of other packages.');
	}

	manifest($app, 'test/runtime', [], [...['/var/logs/*'], ...$runtime]);
	[$exit, $status] = command($app, ['status', '--package=test/core']);
	check($exit === 3 && ($status['gitignore']['reason'] ?? null) === 'block_drift', 'Status did not report a stale block.');
	[$exit, $result] = command($app, ['sync', 'bin/tool']);
	check($exit === 0 && array_key_exists('gitignore', $result) && $result['gitignore'] === null, 'A single-target sync planned the block.');
	[$exit, $result] = command($app, ['sync', '--dry-run']);
	check($exit === 0 && ($result['gitignore']['applied'] ?? null) === 'updated' && file_get_contents($app . '/.gitignore') === $bytes, 'Dry-run sync wrote the block.');
	[$exit, $result] = command($app, ['sync']);
	$updated = file_get_contents($app . '/.gitignore');
	check($exit === 0 && str_contains($updated, "\n/var/logs/*\n") && ($result['gitignore']['newly_ignored'] ?? null) === [], 'Sync did not refresh the block.');
	check(str_ends_with($updated, $appRules), 'Sync changed application rules.');

	put($app . '/.gitignore', str_replace("\n/var/logs/*\n", "\n/var/logs/*\n/local-edit\n", $updated));
	[$exit, $result] = command($app, ['sync']);
	check($exit === 0 && file_get_contents($app . '/.gitignore') === $updated, 'Sync did not restore an edited block.');

	put($app . '/.gitignore', $appRules);
	[$exit, $result, $output] = command($app, ['migrate']);
	check(($result['gitignore']['applied'] ?? null) === 'updated' && file_get_contents($app . '/.gitignore') === $updated, 'Migrate did not restore the block. ' . $output);
};

$tests['gitignore block keeps CRLF and follows other tool blocks'] = static function () use ($base): void {
	$app = fixture($base, 'gitignore-crlf');
	$devkit = "###> citomni/devkit ###\r\n/_*/\r\n###< citomni/devkit ###\r\n";
	put($app . '/.gitignore', $devkit . "\r\n# Application rules\r\n/node_modules/\r\n");

	[$exit, , $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0, 'Install with a CRLF .gitignore failed. ' . $output);
	$bytes = file_get_contents($app . '/.gitignore');
	check(substr_count($bytes, "\n") === substr_count($bytes, "\r\n"), 'The block did not keep CRLF line endings.');
	check(str_starts_with($bytes, $devkit . "\r\n" . GitignoreBlock::BEGIN . "\r\n"), 'The block was not placed after the leading tool block.');
	check(str_ends_with($bytes, GitignoreBlock::END . "\r\n\r\n# Application rules\r\n/node_modules/\r\n"), 'Application rules lost their position after the block.');
	check(GitignoreBlock::remove($bytes) === $devkit . "\r\n# Application rules\r\n/node_modules/\r\n", 'Removing the block did not restore the original bytes.');
};

$tests['gitignore block helper round-trips and escapes literals'] = static function (): void {
	$body = GitignoreBlock::body(['/var/cache/*', '/var/cache/*'], ['!/var/cache/.gitkeep'], ['odd[1]*?.txt', 'trail  ']);
	check(in_array('/odd\\[1]\\*\\?.txt', $body, true) && in_array('/trail\\ \\ ', $body, true), 'Managed targets were not escaped as literals.');
	check(count(array_keys($body, '/var/cache/*', true)) === 1, 'Duplicate rules were not removed.');
	check(GitignoreBlock::body([], [], []) === [], 'An empty rule set produced a block.');

	foreach (['', "/vendor/", "\n# app\n", "\xEF\xBB\xBF# app\n", "###> other/tool ###\n/x/\n###< other/tool ###\n# app\n"] as $original) {
		$withBlock = GitignoreBlock::apply($original, $body);
		check(GitignoreBlock::extract($withBlock) === $body, 'Extracted block differs from the applied body.');
		check(GitignoreBlock::apply($withBlock, $body) === $withBlock, 'Applying the same block twice changed the file.');
		check(GitignoreBlock::remove($withBlock) === $original, 'Removing the block did not restore: ' . json_encode($original));
		check(GitignoreBlock::apply($withBlock, []) === $original, 'An empty body did not remove the block: ' . json_encode($original));
	}
	check(str_starts_with(GitignoreBlock::apply("\xEF\xBB\xBF# app\n", $body), "\xEF\xBB\xBF" . GitignoreBlock::BEGIN), 'The UTF-8 BOM did not stay first.');

	foreach ([GitignoreBlock::BEGIN . "\n", GitignoreBlock::END . "\n" . GitignoreBlock::BEGIN . "\n", GitignoreBlock::BEGIN . "\n" . GitignoreBlock::BEGIN . "\n" . GitignoreBlock::END . "\n"] as $malformed) {
		expectFailure(fn() => GitignoreBlock::apply($malformed, $body), 'Malformed block markers were accepted.');
	}
};

$tests['gitignore manifest rules and reserved targets are validated'] = static function () use ($base): void {
	$invalid = [
		'not a list' => ['rule' => '/var/cache/*'],
		'empty' => [''],
		'control' => ["/var/cache/*\n"],
		'whitespace' => [' /var/cache/*'],
		'backslash' => ['var\\cache\\*'],
		'comment' => ['# runtime'],
		'ignore after exception' => ['!/var/cache/.gitkeep', '/var/cache/*'],
		'wildcard exception' => ['/var/secrets/*', '!/var/secrets/*.tpl'],
		'unanchored exception' => ['/var/cache/*', '!var/cache/.gitkeep'],
		'unnormalized exception' => ['/var/cache/*', '!/var//cache/.gitkeep'],
		'directory exception alone' => ['/var/backups/*', '!/var/backups/flags/'],
		'directory exception without slash' => ['/var/backups/*', '/var/backups/flags/*', '!/var/backups/flags', '!/var/backups/flags/.gitkeep'],
		'exception under ignored directory' => ['/data/', '!/data/keep.txt'],
		'traversal' => ['/var/../secrets/*'],
		'no path' => ['/'],
	];
	foreach ($invalid as $name => $rules) {
		$app = fixture($base, 'gitignore-invalid-' . str_replace(' ', '-', $name));
		package($app, 'test/runtime', [], [], $rules);
		expectFailure(fn() => ScaffoldManifestLocator::forAppRoot($app)->discover(), 'Invalid gitignore rule was accepted: ' . $name);
	}

	$app = fixture($base, 'gitignore-valid');
	package($app, 'test/runtime', [], [], ['/var/cache/*', '*.log', '/var/backups/flags/**', '!/var/cache/.gitkeep', '!/var/backups/flags/']);
	$locator = ScaffoldManifestLocator::forAppRoot($app);
	$rules = $locator->gitignoreRules($locator->discover());
	check($rules['exceptions'] === ['!/var/cache/.gitkeep', '!/var/backups/flags/'], 'Valid exceptions were not collected.');
	check($rules['targets'] === ['public/environment.txt', 'bin/tool'], 'Managed targets were not collected or create-only targets leaked in.');

	$crossPackage = [
		'exception beneath another package\'s ignored directory' => [['/data'], ['!/data/keep.txt']],
		'directory kept without slash against a directory rule' => [['/var/secrets/'], ['!/var/secrets']],
		'directory kept without slash against a content rule' => [['/var/secrets/*'], ['!/var/secrets']],
		'directory kept without slash against a kept file' => [['/var/secrets/*', '!/var/secrets/keep.tpl'], ['!/var/secrets']],
		'file kept against the identical ignore rule' => [['/var/secrets'], ['!/var/secrets']],
	];
	foreach ($crossPackage as $name => [$runtime, $keeper]) {
		$app = fixture($base, 'gitignore-cross-' . substr(md5($name), 0, 8));
		package($app, 'test/runtime', [], [], $runtime);
		package($app, 'test/keeper', [], [], $keeper);
		expectFailure(fn() => ScaffoldManifestLocator::forAppRoot($app)->discover(), 'Unsafe cross-package exception was accepted: ' . $name);
	}

	$app = fixture($base, 'gitignore-cross-directory-form');
	package($app, 'test/runtime', [], [], ['/var/secrets/', '/var/cache/*', '!/var/cache/.gitkeep']);
	package($app, 'test/keeper', [], [], ['/var/secrets/*', '!/var/secrets/', '!/var/secrets/keep.tpl', '!/var/cache/keeper.tpl']);
	$locator = ScaffoldManifestLocator::forAppRoot($app);
	$rules = $locator->gitignoreRules($locator->discover());
	check(in_array('!/var/secrets/keep.tpl', $rules['exceptions'], true), 'A kept directory in directory form with its own content rule was rejected.');

	$app = fixture($base, 'gitignore-reserved');
	package($app, 'test/other', [['target' => '.gitignore', 'source' => 'install/other.stub', 'type' => 'text', 'policy' => 'managed']], ['install/other.stub' => 'other']);
	expectFailure(fn() => ScaffoldManifestLocator::forAppRoot($app)->discover(), 'A package claimed .gitignore as a scaffold target.');
	$app = fixture($base, 'gitignore-control-target');
	package($app, 'test/other', [['target' => "bin/to\nol", 'source' => 'install/other.stub', 'type' => 'text', 'policy' => 'managed']], ['install/other.stub' => 'other']);
	expectFailure(fn() => ScaffoldManifestLocator::forAppRoot($app)->discover(), 'A target with a control character was accepted.');
};

$tests['malformed gitignore markers stop install and migrate before writing'] = static function () use ($base): void {
	$app = fixture($base, 'gitignore-malformed');
	$malformed = GitignoreBlock::BEGIN . "\n/x\n" . GitignoreBlock::BEGIN . "\n" . GitignoreBlock::END . "\n";
	put($app . '/.gitignore', $malformed);

	[$exit, $status] = command($app, ['status', '--environment=dev']);
	check($exit === 4 && ($status['gitignore']['status'] ?? null) === 'malformed', 'Status did not report malformed markers as a conflict.');
	[$exit, $result] = command($app, ['install', '--environment=dev']);
	check($exit === 4 && ($result['gitignore']['status'] ?? null) === 'malformed' && ($result['gitignore']['action'] ?? null) === 'conflict', 'Install accepted malformed markers.');
	check(str_starts_with((string)($result['error'] ?? ''), 'Install stopped before writing: '), 'Install did not explain the malformed markers.');
	check(!is_file($app . '/bin/tool') && !ScaffoldState::forAppRoot($app)->exists(), 'Install wrote scaffold or state despite malformed markers.');
	check(file_get_contents($app . '/.gitignore') === $malformed, 'Malformed markers were rewritten.');

	put($app . '/.gitignore', "# Application rules\n");
	[$exit, , $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0, 'Install did not recover after the markers were repaired. ' . $output);

	put($app . '/.gitignore', GitignoreBlock::END . "\n" . file_get_contents($app . '/.gitignore'));
	[$exit, $result] = command($app, ['migrate', '--environment=prod']);
	check($exit === 4 && ($result['gitignore']['status'] ?? null) === 'malformed', 'Migrate accepted malformed markers.');
	check(file_get_contents($app . '/public/environment.txt') === "dev\n", 'Migrate switched files despite malformed markers.');
	check(ScaffoldState::forAppRoot($app)->environment() === Environment::DEV, 'Migrate changed the recorded environment despite malformed markers.');
};

$tests['near-miss gitignore markers are recognized or rejected, never duplicated'] = static function () use ($base): void {
	$app = fixture($base, 'gitignore-near-miss');
	installed($app);
	put($app . '/.gitignore', GitignoreBlock::BEGIN . " \t\n/stale\n" . GitignoreBlock::END . "  \n\n# Application rules\n");
	[$exit, $result] = command($app, ['sync']);
	$bytes = file_get_contents($app . '/.gitignore');
	check($exit === 0 && ($result['gitignore']['reason'] ?? null) === 'block_drift', 'Markers with trailing whitespace were not recognized.');
	check(substr_count($bytes, GitignoreBlock::BEGIN) === 1 && !str_contains($bytes, '/stale'), 'A second block was inserted next to the old one.');
	check(str_ends_with($bytes, GitignoreBlock::END . "\n\n# Application rules\n"), 'The rewritten markers kept trailing whitespace or moved app rules.');

	put($app . '/.gitignore', GitignoreBlock::BEGIN . " extra\n" . GitignoreBlock::END . "\n");
	[$exit, $status] = command($app, ['status']);
	check($exit === 4 && ($status['gitignore']['status'] ?? null) === 'malformed', 'A garbled marker line was not reported as malformed.');

	$otherTool = "###> citomni/installer-extras ###\n/x/\n###< citomni/installer-extras ###\n";
	put($app . '/.gitignore', $otherTool);
	[$exit] = command($app, ['sync']);
	check($exit === 0 && str_starts_with(file_get_contents($app . '/.gitignore'), $otherTool . GitignoreBlock::BEGIN), 'A similarly named tool block was mistaken for the installer block.');
};

$tests['unsupported gitignore files never break commands'] = static function () use ($base): void {
	$app = fixture($base, 'gitignore-unsupported');
	$outside = $base . '/shared-gitignore';
	put($outside, "/shared/\n");
	if (!@symlink($outside, $app . '/.gitignore')) {
		skip('symlink creation is unavailable');
	}

	[$exit, $result, $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0 && ($result['gitignore']['status'] ?? null) === 'unsupported' && ($result['gitignore']['reason'] ?? null) === 'gitignore_symlink', 'A .gitignore outside the application broke install. ' . $output);
	foreach ([['status'], ['doctor'], ['repair'], ['sync'], ['environment', 'prod'], ['environment', 'dev']] as $args) {
		[$exit, , $output] = command($app, $args);
		check($exit === 0, 'A .gitignore outside the application broke ' . implode(' ', $args) . '. ' . $output);
	}
	check(file_get_contents($outside) === "/shared/\n", 'The installer wrote through a symlink leaving the application.');

	// Windows creates a link only to an existing target, so remove the target afterwards.
	unlink($app . '/.gitignore');
	put($base . '/missing-gitignore', "/gone/\n");
	symlink($base . '/missing-gitignore', $app . '/.gitignore');
	unlink($base . '/missing-gitignore');
	[$exit, $status] = command($app, ['status']);
	check($exit === 0 && ($status['gitignore']['status'] ?? null) === 'unsupported', 'A dangling .gitignore symlink broke status.');
	unlink($app . '/.gitignore');
	put($app . '/config/gitignore', "# Application rules\n");
	// Windows checks a relative target against the current directory, not the link's.
	$cwd = (string)getcwd();
	chdir($app);
	try {
		symlink('config/gitignore', '.gitignore');
	} finally {
		chdir($cwd);
	}
	[$exit, $status] = command($app, ['status']);
	check($exit === 0 && ($status['gitignore']['reason'] ?? null) === 'gitignore_symlink', 'A symlinked .gitignore inside the application was not reported as unsupported.');
	[$exit, $result] = command($app, ['sync']);
	check($exit === 0 && ($result['gitignore']['applied'] ?? null) === 'skipped', 'Sync planned a block behind a symlinked .gitignore.');
	check(file_get_contents($app . '/config/gitignore') === "# Application rules\n", 'Sync wrote a block that Git would never read.');

	unlink($app . '/.gitignore');
	mkdir($app . '/.gitignore');
	[$exit, $status] = command($app, ['status']);
	check($exit === 0 && ($status['gitignore']['reason'] ?? null) === 'gitignore_not_regular_file', 'A .gitignore directory was not reported as unsupported.');
};

$tests['no scaffold manifests means no gitignore block'] = static function () use ($base): void {
	$app = $base . '/apps/gitignore-no-manifests';
	put($app . '/composer.json', json_encode(['name' => 'test/app', 'config' => ['classmap-authoritative' => false]]));
	put($app . '/vendor/composer/installed.json', json_encode(['packages' => []]));
	put($app . '/.gitignore', GitignoreBlock::BEGIN . "\n/orphan\n" . GitignoreBlock::END . "\n");
	[$exit, $status] = command($app, ['status']);
	check($exit === 0 && array_key_exists('gitignore', $status) && $status['gitignore'] === null, 'Status reported a block that no command can maintain.');
	[$exit, $result] = command($app, ['sync']);
	check($exit === 0 && array_key_exists('gitignore', $result) && $result['gitignore'] === null, 'The empty sync result lost its gitignore key.');
	[$exit, $result] = command($app, ['install']);
	check($exit === 2 && array_key_exists('gitignore', $result) && $result['gitignore'] === null, 'A usage failure lost its gitignore key.');
};

$tests['app-skeleton audit ignores the installer block and keeps it in the reference'] = static function () use ($base): void {
	$app = $base . '/apps/app-skeleton-installer-block';
	mkdir($app, 0775, true);
	$body = GitignoreBlock::body(['/var/cache/*'], [], ['public/index.php']);
	put($app . '/.gitignore', GitignoreBlock::apply("vendor\nvar/cache\n", $body));
	$audit = new AuditAppSkeletonMigration(new PathGuard($app));

	$identical = $audit->apply(['sha' => str_repeat('a', 40), 'files' => ['.gitignore' => ['url' => 'https://example.invalid/.gitignore', 'bytes' => "vendor\nvar/cache\n"]]], false);
	check(($identical['files'][0]['status'] ?? null) === 'identical' && !is_file($app . '/.gitignore.new'), 'The installer block counted as app-skeleton drift.');

	$different = $audit->apply(['sha' => str_repeat('a', 40), 'files' => ['.gitignore' => ['url' => 'https://example.invalid/.gitignore', 'bytes' => "vendor\nvar/logs\n"]]], false);
	check(($different['files'][0]['status'] ?? null) === 'different', 'Real app-skeleton drift was hidden.');
	check(!str_contains((string)$different['files'][0]['diff'], GitignoreBlock::BEGIN), 'The diff included the installer block.');
	check(file_get_contents($app . '/.gitignore.new') === GitignoreBlock::apply("vendor\nvar/logs\n", $body), 'The reference sidecar lost the installer block.');
};

$tests['a manifest with only gitignore rules adds its block without scaffold files or state'] = static function () use ($base): void {
	$app = fixture($base, 'gitignore-rules-only');
	package($app, 'test/runtime', [], [], ['/var/state/*', '!/var/state/.gitkeep']);
	put($app . '/.gitignore', "# Application rules\n");

	[$exit, $result, $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0 && ($result['gitignore']['applied'] ?? null) === 'updated', 'Install with a rules-only manifest failed. ' . $output);
	check(in_array(['name' => 'test/runtime', 'installed_version' => '1.0.0', 'files' => []], $result['packages'], true), 'The rules-only package was not reported without files.');
	check(!isset(ScaffoldState::forAppRoot($app)->readPackages()['test/runtime']), 'A package without scaffold files was recorded in state.');
	$bytes = file_get_contents($app . '/.gitignore');
	check(str_contains($bytes, "\n/var/state/*\n") && str_contains($bytes, "\n!/var/state/.gitkeep\n"), 'The rules-only manifest did not reach the block.');

	[$exit, $status] = command($app, ['status']);
	check($exit === 0 && ($status['gitignore']['status'] ?? null) === 'up_to_date', 'Status did not accept the block from a rules-only manifest.');
	[$exit, , $output] = command($app, ['status', '--package=test/runtime'], false);
	check($exit === 0 && str_contains($output, "\ntest/runtime\n") && str_contains($output, '.gitignore block: up_to_date'), 'Status text for a rules-only package is wrong. ' . $output);
	[$exit, $result] = command($app, ['sync', '--package=test/runtime']);
	check($exit === 0 && ($result['packages'] ?? null) === [['name' => 'test/runtime', 'installed_version' => '1.0.0', 'files' => []]], 'A scoped sync of a rules-only package reported files.');
	check(($result['gitignore']['applied'] ?? null) === 'skipped' && file_get_contents($app . '/.gitignore') === $bytes, 'A scoped sync of a rules-only package changed the block.');
};

$tests['the installer manifest is validated together with package rules'] = static function () use ($base): void {
	$manifest = require __DIR__ . '/../../install/manifest.php';
	check(($manifest['package'] ?? null) === 'citomni/installer' && ($manifest['files'] ?? null) === [], 'The installer manifest must declare runtime rules and no scaffold files.');

	$app = fixture($base, 'gitignore-installer-manifest');
	$path = $app . '/vendor/composer/installed.json';
	$data = json_decode(file_get_contents($path), true);
	$data['packages'][] = ['name' => 'citomni/installer', 'version' => '1.0.0', 'install-path' => realpath(__DIR__ . '/../..')];
	put($path, json_encode($data));
	package($app, 'test/web', [], [], ['/var/secrets/*', '/var/state/*', '!/var/secrets/.gitkeep', '!/var/secrets/web.secret.php.tpl', '!/var/state/.gitkeep']);

	$locator = ScaffoldManifestLocator::forAppRoot($app);
	$rules = $locator->gitignoreRules($locator->discover());
	$body = GitignoreBlock::body($rules['ignore'], $rules['exceptions'], $rules['targets']);
	$expected = ['/var/backups/*', '/var/logs/*', '/var/secrets/*', '/var/state/*', '!/var/backups/.gitkeep', '!/var/logs/.gitkeep', '!/var/secrets/.gitkeep', '!/var/secrets/web.secret.php.tpl', '!/var/state/.gitkeep'];
	check(array_values(array_filter($body, static fn(string $line): bool => str_starts_with($line, '/var/') || str_starts_with($line, '!/var/'))) === $expected, 'The installer rules did not merge with package rules: ' . implode(' ', $body));

	// Every package keeps its placeholders, so a shared runtime directory must never be ignored literally.
	package($app, 'test/literal', [], [], ['/var/state/']);
	expectFailure(fn() => ScaffoldManifestLocator::forAppRoot($app)->discover(), 'A literal ignore of a shared runtime directory was accepted next to kept placeholders.');
};

$tests['a missing gitignore is created in a Git checkout'] = static function () use ($base): void {
	$app = fixture($base, 'gitignore-checkout');
	mkdir($app . '/.git');
	$block = GitignoreBlock::apply('', GitignoreBlock::body([], [], ['bin/tool', 'public/environment.txt']));

	[$exit, $status] = command($app, ['status', '--environment=dev']);
	check($exit === 3 && ($status['gitignore']['status'] ?? null) === 'update_available' && ($status['gitignore']['reason'] ?? null) === 'gitignore_missing', 'Status did not report a .gitignore missing in a Git checkout.');
	check(($status['gitignore']['newly_ignored'] ?? null) === ['bin/tool', 'public/environment.txt'], 'Status did not list what a new .gitignore would ignore.');
	[$exit, $result] = command($app, ['install', '--environment=dev', '--dry-run']);
	check($exit === 0 && ($result['gitignore']['applied'] ?? null) === 'created' && !file_exists($app . '/.gitignore'), 'Dry-run install wrote a .gitignore.');

	[$exit, $result, $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0 && ($result['gitignore']['action'] ?? null) === 'create' && ($result['gitignore']['applied'] ?? null) === 'created', 'Install did not create the .gitignore. ' . $output);
	check(file_get_contents($app . '/.gitignore') === $block, 'The created .gitignore does not hold exactly the block.');
	[$exit, $status] = command($app, ['status']);
	check($exit === 0 && ($status['gitignore']['status'] ?? null) === 'up_to_date', 'Status did not accept the created .gitignore.');

	foreach ([['sync'], ['migrate']] as $args) {
		unlink($app . '/.gitignore');
		[$exit, $status] = command($app, ['status']);
		check($exit === 3 && ($status['gitignore']['reason'] ?? null) === 'gitignore_missing', 'Status did not report a deleted .gitignore as drift.');
		[, $result, $output] = command($app, $args);
		check(($result['gitignore']['applied'] ?? null) === 'created' && file_get_contents($app . '/.gitignore') === $block, implode(' ', $args) . ' did not recreate the .gitignore. ' . $output);
	}
	unlink($app . '/.gitignore');
	[$exit, $result] = command($app, ['sync', 'bin/tool']);
	check($exit === 0 && $result['gitignore'] === null && !file_exists($app . '/.gitignore'), 'A single-target sync created the .gitignore.');
	[$exit, $result] = command($app, ['repair']);
	check($exit === 0 && !file_exists($app . '/.gitignore'), 'Repair created the .gitignore.');

	// Linked worktrees and submodules use a .git file; a checkout may also start above the app root.
	$worktree = fixture($base, 'gitignore-worktree');
	put($worktree . '/.git', "gitdir: ../elsewhere/.git/worktrees/app\n");
	$nested = fixture($base, 'gitignore-parent-checkout/app');
	mkdir(dirname($nested) . '/.git');
	foreach ([$worktree, $nested] as $root) {
		[$exit, $result, $output] = command($root, ['install', '--environment=dev']);
		check($exit === 0 && ($result['gitignore']['applied'] ?? null) === 'created' && file_get_contents($root . '/.gitignore') === $block, 'Install did not create the .gitignore in ' . $root . '. ' . $output);
	}

	// An empty block never creates a file.
	$empty = $base . '/apps/gitignore-checkout-empty';
	put($empty . '/composer.json', json_encode(['name' => 'test/app', 'config' => ['classmap-authoritative' => false]]));
	package($empty, 'test/owned', [['target' => 'config/owned.php', 'source' => 'install/owned.stub', 'type' => 'config', 'policy' => 'create-only']], ['install/owned.stub' => "<?php return [];\n"]);
	mkdir($empty . '/.git');
	[$exit, $result, $output] = command($empty, ['install', '--environment=dev']);
	check($exit === 0 && ($result['gitignore']['status'] ?? null) === 'absent' && !file_exists($empty . '/.gitignore'), 'An empty block created a .gitignore. ' . $output);
};

$tests['a missing gitignore stays absent outside a Git checkout'] = static function () use ($base): void {
	$app = fixture($base, 'gitignore-no-checkout');
	for ($directory = (string)realpath($app); ; $directory = dirname($directory)) {
		if (file_exists($directory . '/.git')) {
			skip('the system temp directory lies inside a Git checkout');
		}
		if (dirname($directory) === $directory) {
			break;
		}
	}

	[$exit, $result, $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0 && ($result['gitignore']['status'] ?? null) === 'absent' && ($result['gitignore']['applied'] ?? null) === 'skipped', 'Install did not leave a missing .gitignore absent. ' . $output);
	[$exit, $status] = command($app, ['status']);
	check($exit === 0 && ($status['gitignore']['status'] ?? null) === 'absent' && ($status['gitignore']['reason'] ?? null) === 'gitignore_missing', 'Status reported a missing .gitignore outside a Git checkout as a finding.');
	[$exit] = command($app, ['sync']);
	check($exit === 0 && !file_exists($app . '/.gitignore'), 'Sync created a .gitignore outside a Git checkout.');
};

$tests['the installer block follows a leading app-skeleton block'] = static function () use ($base): void {
	$app = fixture($base, 'gitignore-three-tiers');
	package($app, 'test/runtime', [], [], ['/var/cache/*', '!/var/cache/.gitkeep']);
	$skeleton = "###> citomni/app-skeleton ###\n# Defaults from citomni/app-skeleton.\n/vendor/\n/var/cache/*\n!/var/cache/.gitkeep\n###< citomni/app-skeleton ###\n";
	$appRules = "# Application rules: everything below takes precedence over both blocks above.\n!/var/cache/fixture.json\n";
	put($app . '/.gitignore', $skeleton . "\n" . $appRules);

	[$exit, , $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0, 'Install with a skeleton block failed. ' . $output);
	$bytes = file_get_contents($app . '/.gitignore');
	$block = GitignoreBlock::apply('', GitignoreBlock::body(['/var/cache/*'], ['!/var/cache/.gitkeep'], ['bin/tool', 'public/environment.txt']));
	check($bytes === $skeleton . "\n" . $block . "\n" . $appRules, 'The block did not land between the skeleton block and the application rules.');

	[$exit, $result] = command($app, ['sync']);
	check($exit === 0 && ($result['gitignore']['applied'] ?? null) === 'skipped' && file_get_contents($app . '/.gitignore') === $bytes, 'A second run moved or rewrote the block.');
	check(GitignoreBlock::remove($bytes) === $skeleton . "\n" . $appRules, 'Removing the block did not restore the skeleton and application tiers.');
};


$tests['omitted create-only targets are never created, recorded or rewritten'] = static function () use ($base): void {
	$app = fixture($base, 'omit-create-only');
	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture'], 'omit' => ['./config/app.php', 'config/app.php']];");
	check((new InstallerConfig($app))->omitList() === ['config/app.php'], 'Omit entries were not normalized and deduplicated.');

	[$exit, $result, $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0, 'Install with an omitted target failed. ' . $output);
	$file = resultFile($result, 'config/app.php');
	check($file['status'] === 'omitted' && $file['reason'] === 'listed_in_omit' && $file['applied'] === 'skipped', 'Install did not report the omitted target.');
	check(!is_file($app . '/config/app.php'), 'Install created an omitted target.');
	check(!isset(ScaffoldState::forAppRoot($app)->readPackages()['test/core']['files']['config/app.php']), 'Install recorded an omitted target in state.');
	check(is_file($app . '/bin/tool'), 'Omitting one target suppressed the others.');

	[$exit, $result] = command($app, ['status']);
	check($exit === 0 && resultFile($result, 'config/app.php')['status'] === 'omitted', 'Status treated an omitted target as a finding.');

	foreach ([['sync'], ['repair'], ['sync', 'config/app.php']] as $args) {
		[$exit, , $output] = command($app, $args);
		check($exit === 0 && !is_file($app . '/config/app.php'), implode(' ', $args) . ' created an omitted target. ' . $output);
	}

	// A positional target scopes omitted entries like any other.
	[$exit, $result] = command($app, ['sync', 'config/app.php']);
	check($exit === 0 && resultFile($result, 'config/app.php')['status'] === 'omitted', 'A positional omitted target was not reported as omitted.');
	[$exit, $result] = command($app, ['sync', 'bin/tool']);
	$targets = [];
	foreach ($result['packages'] ?? [] as $pkg) {
		foreach ($pkg['files'] as $file) {
			$targets[] = $file['target'];
		}
	}
	check($exit === 0 && $targets === ['bin/tool'], 'Another positional target still listed the omitted target: ' . json_encode($targets));

	// An existing omitted file belongs to the application: neither force nor migrate touches it.
	$local = "<?php return ['local' => true];\n";
	put($app . '/config/app.php', $local);
	[$exit, , $output] = command($app, ['sync', '--force=yes']);
	check($exit === 0 && file_get_contents($app . '/config/app.php') === $local, 'Forced sync rewrote an omitted target. ' . $output);
	[$exit, $result, $output] = command($app, ['migrate']);
	check($exit === 0 && resultFile($result, 'config/app.php')['status'] === 'omitted', 'Migrate did not skip an omitted target. ' . $output);
	check(file_get_contents($app . '/config/app.php') === $local && !is_file($app . '/config/app.php.new'), 'Migrate rewrote or reviewed an omitted target.');

	// Dropping the entry restores ordinary create-only behavior.
	unlink($app . '/config/app.php');
	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture']];");
	[$exit, , $output] = command($app, ['sync']);
	check($exit === 0 && file_get_contents($app . '/config/app.php') === "<?php return ['name' => 'fixture'];\n", 'Removing the omit entry did not restore creation. ' . $output);
};
$tests['omit accepts only create-only targets and valid paths'] = static function () use ($base): void {
	$cases = [
		'managed target' => ["['bin/tool']", 'Only create-only targets can be omitted'],
		'environment-aware target' => ["['public/environment.txt']", 'Only create-only targets can be omitted'],
		'not a list' => ["'config/app.php'", 'omit entry must be a list'],
		'not a string' => ['[42]', 'expected an app-relative path, got int'],
		'traversal' => ["['../config/app.php']", 'Invalid omit entry'],
		'absolute path' => ["['/config/app.php']", 'Invalid omit entry'],
		'backslash' => ["['config\\\\app.php']", 'Invalid omit entry'],
	];

	$fresh = fixture($base, 'omit-invalid-fresh');
	put($fresh . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture'], 'omit' => ['bin/tool']];");
	[$exit, $result] = command($fresh, ['install', '--environment=dev']);
	check($exit === 1 && str_contains((string)($result['error'] ?? ''), 'which test/core manages'), 'Install accepted an omitted managed target.');
	check(!is_file($fresh . '/bin/tool') && !ScaffoldState::forAppRoot($fresh)->exists(), 'A rejected omit list still materialized scaffold or state.');

	$app = fixture($base, 'omit-invalid');
	installed($app);
	$tool = file_get_contents($app . '/bin/tool');
	foreach ($cases as $name => [$omit, $message]) {
		put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture'], 'omit' => {$omit}];");
		foreach ([['status'], ['sync'], ['repair'], ['migrate']] as $args) {
			[$exit, $result] = command($app, $args);
			check($exit === 1 && str_contains((string)($result['error'] ?? ''), $message), $args[0] . ' accepted an invalid omit list (' . $name . '): ' . json_encode($result));
		}
		[$exit, $result] = command($app, ['doctor']);
		$checks = array_column($result['checks'] ?? [], null, 'name');
		check($exit === 1 && ($checks['omitted_targets']['status'] ?? null) === 'fail', 'Doctor did not fail an invalid omit list (' . $name . ').');
	}
	check(file_get_contents($app . '/bin/tool') === $tool, 'A rejected omit list changed a managed file.');
};
$tests['unmatched omit entries have no effect and doctor warns about them'] = static function () use ($base): void {
	$app = fixture($base, 'omit-unmatched');
	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture'], 'omit' => ['config/gone.php', 'config/app.php']];");

	[$exit, , $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0 && !is_file($app . '/config/app.php'), 'An unmatched entry broke install or the matched omission. ' . $output);
	[$exit] = command($app, ['status']);
	check($exit === 0, 'Status treated an unmatched omit entry as a finding.');

	[$exit, $result] = command($app, ['doctor']);
	$checks = array_column($result['checks'] ?? [], null, 'name');
	$detail = (string)($checks['omitted_targets']['detail'] ?? '');
	check($exit === 0 && ($checks['omitted_targets']['status'] ?? null) === 'warn', 'Doctor did not warn about an unmatched omit entry.');
	check(str_contains($detail, 'Omitted: config/app.php.') && str_contains($detail, 'no effect: config/gone.php.'), 'Doctor did not name the omitted and unmatched entries: ' . $detail);
};
$tests['omitted stubs demand no placeholders from install or migrate'] = static function () use ($base): void {
	$extra = static function (string $app): void {
		package($app, 'test/extra', [
			['target' => 'config/extra.php', 'source' => 'install/extra.stub', 'type' => 'config', 'policy' => 'create-only'],
		], ['install/extra.stub' => "<?php return ['x' => '{{MISSING_NAME}}'];\n"]);
	};

	$app = fixture($base, 'omit-placeholders-install');
	$extra($app);
	[$exit] = command($app, ['install', '--environment=dev']);
	check($exit !== 0, 'Precondition: the unresolved token did not stop install.');
	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture'], 'omit' => ['config/extra.php']];");
	[$exit, , $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0 && !is_file($app . '/config/extra.php'), 'Install rendered an omitted stub. ' . $output);

	$app = fixture($base, 'omit-placeholders-migrate');
	$extra($app);
	[$exit, $result] = command($app, ['migrate']);
	check($exit === 1 && str_contains((string)($result['error'] ?? ''), 'MISSING_NAME'), 'Precondition: the unresolved token did not stop migrate.');
	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture'], 'omit' => ['config/extra.php']];");
	[$exit, $result, $output] = command($app, ['migrate']);
	check($exit === 0 && !is_file($app . '/config/extra.php'), 'Migrate still required the placeholder of an omitted stub. ' . $output);
	$requirements = (array)($result['migration']['installer_config']['requirements']['dev'] ?? []);
	check(!isset($requirements['MISSING_NAME']), 'Migration diagnostics counted the placeholders of an omitted stub.');
};

$tests['an omitted target stays absent when state records it'] = static function () use ($base): void {
	// Control: without omit, a recorded create-only target is recreated.
	$control = fixture($base, 'omit-recorded-control');
	installed($control);
	unlink($control . '/config/app.php');
	[$exit, , $output] = command($control, ['repair']);
	check($exit === 0 && is_file($control . '/config/app.php'), 'Precondition: repair did not recreate a recorded create-only target. ' . $output);

	$app = fixture($base, 'omit-recorded');
	installed($app);
	$record = ScaffoldState::forAppRoot($app)->readPackages()['test/core']['files']['config/app.php'] ?? null;
	check(is_array($record), 'Precondition: install did not record the create-only target.');
	unlink($app . '/config/app.php');
	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture'], 'omit' => ['config/app.php']];");

	foreach ([['repair'], ['sync'], ['sync', '--force=yes'], ['install', '--environment=dev']] as $args) {
		[$exit, , $output] = command($app, $args);
		check($exit === 0 && !is_file($app . '/config/app.php'), implode(' ', $args) . ' recreated an omitted target that state records. ' . $output);
	}
	check((ScaffoldState::forAppRoot($app)->readPackages()['test/core']['files']['config/app.php'] ?? null) === $record, 'The state record of an omitted target was refreshed or dropped.');
};
$tests['omit is resolved against every package, also behind --package'] = static function () use ($base): void {
	$app = fixture($base, 'omit-package-filter');
	package($app, 'test/extra', [
		['target' => 'config/extra.php', 'source' => 'install/extra.stub', 'type' => 'config', 'policy' => 'create-only'],
	], ['install/extra.stub' => "<?php return [];\n"]);
	installed($app);

	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture'], 'omit' => ['bin/tool']];");
	foreach ([['status'], ['sync'], ['repair'], ['install', '--environment=dev']] as $args) {
		$args[] = '--package=test/extra';
		[$exit, $result] = command($app, $args);
		check($exit === 1 && str_contains((string)($result['error'] ?? ''), 'which test/core manages'), implode(' ', $args) . ' accepted an omitted managed target of another package: ' . json_encode($result));
	}
	[$exit, $result] = command($app, ['doctor', '--package=test/extra']);
	$checks = array_column($result['checks'] ?? [], null, 'name');
	check($exit === 1 && ($checks['omitted_targets']['status'] ?? null) === 'fail', 'Doctor --package missed an omitted managed target of another package.');

	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture'], 'omit' => ['config/app.php']];");
	[$exit, $result] = command($app, ['doctor', '--package=test/extra']);
	$checks = array_column($result['checks'] ?? [], null, 'name');
	check($exit === 0 && ($checks['omitted_targets']['status'] ?? null) === 'ok' && ($checks['omitted_targets']['detail'] ?? null) === 'Omitted: config/app.php.', 'Doctor --package misreported the omitted target of another package: ' . json_encode($checks['omitted_targets'] ?? null));
};
$tests['migrate ignores percent-style tokens in omitted stubs'] = static function () use ($base): void {
	$app = fixture($base, 'omit-source-warning');
	installed($app);
	put($app . '/vendor/test/core/install/config.stub', "<?php\n// %LEGACY_TOKEN%\nreturn ['name' => '{{APP_NAME}}'];\n");
	[$exit, $result, $output] = command($app, ['migrate', '--dry-run']);
	check($exit === 0 && ($result['migration']['scaffold_source_warnings']['file_count'] ?? 0) === 1, 'Precondition: migrate did not warn about the token. ' . $output);

	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture'], 'omit' => ['config/app.php']];");
	[$exit, $result, $output] = command($app, ['migrate', '--dry-run']);
	check($exit === 0 && ($result['migration']['scaffold_source_warnings']['file_count'] ?? 0) === 0, 'Migrate warned about a token in an omitted stub. ' . $output);
};
$tests['omit keeps numeric-looking targets as strings'] = static function () use ($base): void {
	$app = fixture($base, 'omit-numeric');
	package($app, 'test/numeric', [
		['target' => '123', 'source' => 'install/numeric.stub', 'type' => 'text', 'policy' => 'create-only'],
	], ['install/numeric.stub' => "numeric\n"]);
	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture'], 'omit' => ['456', './123', '123']];");
	check((new InstallerConfig($app))->omitList() === ['123', '456'], 'Numeric-looking omit entries lost their string type.');
	$locator = ScaffoldManifestLocator::forAppRoot($app);
	check($locator->omissions($locator->discover()) === ['omitted' => ['123'], 'unmatched' => ['456']], 'Numeric-looking targets lost their string type in omissions().');

	[$exit, $result, $output] = command($app, ['install', '--environment=dev']);
	check($exit === 0 && !is_file($app . '/123') && resultFile($result, '123')['status'] === 'omitted', 'A numeric-looking omitted target was created. ' . $output);
};
$tests['omit folds case on Windows only'] = static function () use ($base): void {
	$app = fixture($base, 'omit-case');
	put($app . '/config/citomni_installer.php', "<?php return ['placeholders' => ['APP_NAME' => 'fixture'], 'omit' => ['CONFIG/App.php']];");
	$locator = ScaffoldManifestLocator::forAppRoot($app);
	$omissions = $locator->omissions($locator->discover());
	if (PHP_OS_FAMILY === 'Windows') {
		check($omissions === ['omitted' => ['config/app.php'], 'unmatched' => []], 'Windows did not fold the case of an omit entry.');
		[$exit, , $output] = command($app, ['install', '--environment=dev']);
		check($exit === 0 && !is_file($app . '/config/app.php'), 'Windows created a case-folded omitted target. ' . $output);
	} else {
		check($omissions === ['omitted' => [], 'unmatched' => ['CONFIG/App.php']], 'A case-sensitive platform folded the case of an omit entry.');
	}
};
$tests['the installer config is evaluated once per command'] = static function () use ($base): void {
	$app = fixture($base, 'omit-config-once');
	// A second evaluation would redeclare the function (fatal) and the constant (warning in the JSON).
	put($app . '/config/citomni_installer.php', "<?php\nfunction citomni_installer_test_name(): string { return 'fixture'; }\ndefine('CITOMNI_INSTALLER_TEST_OMIT', 'config/app.php');\nreturn ['placeholders' => ['APP_NAME' => citomni_installer_test_name()], 'omit' => [CITOMNI_INSTALLER_TEST_OMIT]];\n");
	foreach ([['install', '--environment=dev'], ['status'], ['sync'], ['repair'], ['doctor'], ['migrate']] as $args) {
		[$exit, , $output] = command($app, $args);
		check($exit === 0, implode(' ', $args) . ' failed on a config that must be evaluated once. ' . $output);
	}
	check(!is_file($app . '/config/app.php'), 'The omit list of a config with declarations had no effect.');
};
$tests['doctor reports a broken config once and checks omit without manifests'] = static function () use ($base): void {
	$app = fixture($base, 'omit-doctor');
	$doctor = static function () use ($app): array {
		[$exit, $result] = command($app, ['doctor']);
		return [$exit, array_column($result['checks'] ?? [], null, 'name')];
	};

	put($app . '/config/citomni_installer.php', "<?php return 'not an array';");
	[$exit, $checks] = $doctor();
	check($exit === 1 && ($checks['installer_config']['status'] ?? null) === 'fail' && ($checks['omitted_targets']['status'] ?? null) === 'skip', 'Doctor reported a broken config twice.');

	rename($app . '/vendor', $app . '/vendor-away');
	try {
		put($app . '/config/citomni_installer.php', "<?php return ['omit' => ['../config/app.php']];");
		[, $checks] = $doctor();
		check(($checks['omitted_targets']['status'] ?? null) === 'fail' && str_contains((string)($checks['omitted_targets']['detail'] ?? ''), 'Invalid omit entry'), 'Doctor skipped the shape of omit without manifests.');

		put($app . '/config/citomni_installer.php', "<?php return ['omit' => ['config/app.php']];");
		[, $checks] = $doctor();
		check(($checks['omitted_targets']['status'] ?? null) === 'skip', 'Doctor matched omit entries without manifests.');
	} finally {
		rename($app . '/vendor-away', $app . '/vendor');
	}
};

// Optional actual Composer verification, separate from deterministic failure injection.
$composerPath = null;
foreach (array_slice($argv, 1) as $argument) {
	if (!str_starts_with($argument, '--composer=')) {
		fwrite(STDERR, "Usage: php tests/lifecycle/run.php [--composer=/path/to/composer.phar]\n");
		removeTree($base);
		exit(2);
	}
	$composerPath = substr($argument, strlen('--composer='));
}
$tests['real Composer materializes dev/stage/prod/dev and skips root scripts'] = static function () use ($base, $composerPath): void {
	if ($composerPath === null) {
		skip('pass --composer=/path/to/composer.phar to run it');
	}
	$app = fixture($base, 'real composer');
	$config = [
		'name' => 'test/app',
		'version' => '1.0.0',
		'require' => ['php' => '>=8.5'],
		'autoload' => ['psr-4' => ['TestApp\\' => 'src/']],
		'config' => ['classmap-authoritative' => false, 'optimize-autoloader' => true],
		'scripts' => ['post-autoload-dump' => '@php scripts/on-dump.php'],
	];
	put($app . '/composer.json', json_encode($config));
	put($app . '/src/Known.php', '<?php namespace TestApp; final class Known {}');
	put($app . '/scripts/on-dump.php', '<?php file_put_contents(__DIR__ . "/../root-script-ran", "1");');
	$oldComposerHome = getenv('COMPOSER_HOME');
	$oldSuperuser = getenv('COMPOSER_ALLOW_SUPERUSER');
	$composerHome = $base . '/composer-home';
	mkdir($composerHome);
	putenv('COMPOSER_HOME=' . $composerHome);
	putenv('COMPOSER_ALLOW_SUPERUSER=1');
	try {
		$guard = new PathGuard($app);
		$state = ScaffoldState::forAppRoot($app);
		$renderer = new ScaffoldRenderer();
		$locator = ScaffoldManifestLocator::forAppRoot($app);
		$builder = new BuildScaffoldPlan($guard, $renderer, $state);
		$applier = new ApplyScaffoldPlan($guard, $renderer, $state);
		$materializer = new ApplyEnvironmentMaterialization($applier, new ComposerRunner($app, $composerPath), $state);
		$lock = new InstallerLock($guard);
		foreach ([Environment::DEV, Environment::STAGE, Environment::PROD, Environment::DEV] as $i => $environment) {
			$lock->acquire();
			try {
				$manifests = $locator->selectEnvironment($locator->discover(), $environment, $i !== 0);
				$values = array_fill_keys(array_keys($manifests), ['APP_NAME' => 'fixture']);
				$plan = $builder->build($i === 0 ? 'install' : 'environment', $manifests, $values, ['environment_materialization' => true]);
				$result = $materializer->apply($plan, $environment);
				check($result['ok'] && $state->environment() === $environment, 'Real Composer failed materialization.');
			} finally {
				$lock->release();
			}
			[$exit, $out, $err] = child([...php(), '-r', '$loader = require "vendor/autoload.php"; echo json_encode([$loader->isClassMapAuthoritative(), class_exists("TestApp\\\\Known")]);'], $app);
			check($exit === 0 && json_decode($out, true) === [$environment->classmapAuthoritative(), true], 'Actual generated autoloader posture or class loading is wrong. ' . $out . $err);
			check(!is_file($app . '/root-script-ran'), 'Composer executed a root lifecycle script.');
		}
	} finally {
		putenv($oldComposerHome === false ? 'COMPOSER_HOME' : 'COMPOSER_HOME=' . $oldComposerHome);
		putenv($oldSuperuser === false ? 'COMPOSER_ALLOW_SUPERUSER' : 'COMPOSER_ALLOW_SUPERUSER=' . $oldSuperuser);
	}
};


// ----------------------------------------------------------------
// Runner
// ----------------------------------------------------------------

$passed = 0;
$failed = 0;
$skipped = 0;
foreach ($tests as $name => $test) {
	try {
		$test();
		$passed++;
		\fwrite(\STDOUT, "PASS {$name}\n");
	} catch (CheckSkipped $e) {
		$skipped++;
		\fwrite(\STDOUT, "SKIP {$name}: {$e->getMessage()}\n");
	} catch (CheckFailed $e) {
		$failed++;
		\fwrite(\STDERR, "FAIL {$name} - " . oneLine($e->getMessage()) . "\n");
	} catch (\Throwable $e) {
		$failed++;
		\fwrite(\STDERR, "FAIL {$name} - " . $e::class . ': ' . oneLine($e->getMessage()) . "\n");
	}
}

foreach ($savedEnvironment as $key => $value) {
	putenv($value === false ? $key : $key . '=' . $value);
}

// A run directory that cannot be removed is a failure, but must not swallow the totals.
try {
	removeTree($base);
} catch (\Throwable $e) {
	$failed++;
	\fwrite(\STDERR, "FAIL removing the run directory {$base} - " . $e::class . ': ' . oneLine($e->getMessage()) . "\n");
}

\fwrite(\STDOUT, "{$passed} passed, {$failed} failed" . ($skipped > 0 ? ", {$skipped} skipped" : '') . "\n");
exit($failed === 0 ? 0 : 1);
