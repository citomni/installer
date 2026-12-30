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

namespace CitOmni\Installer\Cli;

use CitOmni\Installer\Cli\Command\DoctorCommand;
use CitOmni\Installer\Cli\Command\EnvironmentCommand;
use CitOmni\Installer\Cli\Command\StatusCommand;
use CitOmni\Installer\Cli\Command\InstallCommand;
use CitOmni\Installer\Cli\Command\MigrateCommand;
use CitOmni\Installer\Cli\Command\RepairCommand;
use CitOmni\Installer\Cli\Command\SyncCommand;
use CitOmni\Installer\Enum\ExitCode;
use CitOmni\Installer\Operation\ApplyScaffoldPlan;
use CitOmni\Installer\Operation\ApplyEnvironmentMaterialization;
use CitOmni\Installer\Operation\AuditAppSkeletonMigration;
use CitOmni\Installer\Operation\BuildMigrationDiagnostics;
use CitOmni\Installer\Operation\BuildScaffoldPlan;
use CitOmni\Installer\State\ScaffoldState;
use CitOmni\Installer\Support\AppSkeletonReferenceFetcher;
use CitOmni\Installer\Support\InstallerConfig;
use CitOmni\Installer\Support\PathGuard;
use CitOmni\Installer\Support\PlaceholderResolver;
use CitOmni\Installer\Support\ScaffoldManifestLocator;
use CitOmni\Installer\Support\ScaffoldRenderer;
use CitOmni\Installer\Support\ComposerRunner;
use CitOmni\Installer\Support\InstallerLock;
use CitOmni\Installer\Support\MigrationReportWriter;
use CitOmni\Installer\Support\PhpLintRunner;
use CitOmni\Installer\Exception\InstallerException;

/**
 * Minimal dispatcher for the installer commands (doctor, status, install, migrate, environment, repair, sync).
 *
 * Responsibilities:
 * - Route argv to a command, or print usage/help.
 * - Build the collaborators (PathGuard, locator, state, resolver, and for the
 *   write commands a plan builder + applier) once and inject them into the
 *   selected command.
 * - Provide a single shared option parser and JSON encoder so the commands stay
 *   "arg parsing + output ONLY".
 *
 * Notes:
 * - This class is intentionally not framework-aware: it does not boot CitOmni and
 *   has no service map. Collaborators are created with `new`/factory helpers.
 * - Command classes never write app files themselves. Injected Operations and focused
 *   Support writers own scaffold, migration-sidecar, report, and state mutations.
 */
final class InstallerCli {

	/** Commands handled by this layer. */
	private const COMMANDS = ['doctor', 'status', 'install', 'migrate', 'environment', 'repair', 'sync'];

	public function __construct(private readonly string $appRoot) {}


	// ----------------------------------------------------------------
	// Dispatch
	// ----------------------------------------------------------------

	/**
	 * Parse argv, route to a command, and return the process exit code.
	 *
	 * @param  array<int,string>  $argv  Raw argv (index 0 is the script name).
	 * @return int  Exit code per the installer contract (0,1,2,3,4,5,6).
	 */
	public function run(array $argv): int {
		$args = \array_values(\array_slice($argv, 1));

		// -- 1. No command, or top-level help -------------------------
		if ($args === [] || $args[0] === '--help' || $args[0] === '-h' || $args[0] === 'help') {
			\fwrite(\STDOUT, $this->topUsage());
			return ExitCode::OK->value;
		}

		$name = $args[0];
		if (\str_starts_with($name, '-')) {
			\fwrite(\STDERR, "Expected a command before options. Try 'citomni-installer --help'.\n");
			return ExitCode::USAGE_ERROR->value;
		}

		if (!\in_array($name, self::COMMANDS, true)) {
			\fwrite(\STDERR, "Unknown command '{$name}'. Expected one of: " . \implode(', ', self::COMMANDS) . ".\n");
			\fwrite(\STDERR, $this->topUsage());
			return ExitCode::USAGE_ERROR->value;
		}

		$cmdArgs = \array_values(\array_slice($args, 1));

		// -- 2. Command help needs no app environment -----------------
		if (\in_array('--help', $cmdArgs, true) || \in_array('-h', $cmdArgs, true)) {
			\fwrite(\STDOUT, $this->commandUsage($name));
			return ExitCode::OK->value;
		}

		// -- 3. Build read-only collaborators -------------------------
		try {
			$pathGuard   = new PathGuard($this->appRoot);
			$appRoot     = $pathGuard->appRoot();
			// One shared reader: config/citomni_installer.php is evaluated at most once per run.
			$config      = new InstallerConfig($appRoot);
			$resolver    = new PlaceholderResolver($appRoot, $config);
		} catch (InstallerException $e) {
			\fwrite(\STDERR, $e->getMessage() . "\n");
			return ExitCode::IO_ERROR->value;
		}

		$locator = ScaffoldManifestLocator::forAppRoot($appRoot, $config);
		$state   = ScaffoldState::forAppRoot($appRoot);

		// -- 4. Dispatch ----------------------------------------------
		try {
			switch ($name) {
				case 'doctor':
					$composer = new ComposerRunner($appRoot);
					return (new DoctorCommand($appRoot, $pathGuard, $locator, $state, $resolver, $config, $composer))->run($cmdArgs);

				case 'status':
					$builder = new BuildScaffoldPlan($pathGuard, new ScaffoldRenderer(), $state);
					return (new StatusCommand($appRoot, $locator, $builder, $resolver, $state))->run($cmdArgs);

				case 'install':
				case 'migrate':
				case 'environment':
				case 'repair':
				case 'sync':
					$lock = new InstallerLock($pathGuard);
					$renderer = new ScaffoldRenderer();
					$builder = new BuildScaffoldPlan($pathGuard, $renderer, $state);
					$applier = new ApplyScaffoldPlan($pathGuard, $renderer, $state);

					if ($name === 'install' || $name === 'migrate' || $name === 'environment') {
						$materializer = new ApplyEnvironmentMaterialization(
							$applier,
							new ComposerRunner($appRoot),
							$state
						);
					}

					$command = match ($name) {
						'install' => new InstallCommand($locator, $builder, $applier, $resolver, $state, $lock, $materializer),
						'migrate' => new MigrateCommand(
							$locator,
							$builder,
							$applier,
							$resolver,
							$state,
							$lock,
							$materializer,
							new BuildMigrationDiagnostics($pathGuard, $renderer, $resolver),
							new AppSkeletonReferenceFetcher(),
							new AuditAppSkeletonMigration($pathGuard),
							new MigrationReportWriter($pathGuard),
							new PhpLintRunner($pathGuard)
						),
						'environment' => new EnvironmentCommand($locator, $builder, $applier, $resolver, $state, $lock, $materializer),
						'repair' => new RepairCommand($locator, $builder, $applier, $resolver, $state, $lock),
						default => new SyncCommand($locator, $builder, $applier, $resolver, $state, $lock),
					};

					return $command->run($cmdArgs);
			}

		} catch (\Throwable $e) {
			// Boundary catch: known domain errors are handled inside the commands
			// and mapped to specific exit codes; anything else surfaces as a
			// generic failure here rather than a stack trace.
			\fwrite(\STDERR, 'Unexpected error: ' . $e->getMessage() . "\n");
			return ExitCode::GENERAL_ERROR->value;
		}

		return ExitCode::GENERAL_ERROR->value; // Unreachable: COMMANDS guard above is exhaustive.
	}







	// ----------------------------------------------------------------
	// Shared helpers (used by the commands)
	// ----------------------------------------------------------------

	/**
	 * Parse the common CLI grammar shared by all installer commands.
	 *
	 * Recognised: --package=<vendor/name>, --format=text|json,
	 * --placeholder=KEY=VALUE (repeatable), --force, --force=yes,
	 * --environment=<dev|stage|prod>, --dry-run, --help/-h.
	 * Positional arguments are rejected here; commands with positionals extract them first.
	 *
	 * @param  array<int,string>  $args  Arguments after the command name.
	 * @return array{ok:true,options:array{package:?string,environment:?string,format:string,placeholders:array<string,string>,force:bool,force_confirmed:bool,dry_run:bool,help:bool}}|array{ok:false,error:string}
	 */
	public static function parseCommonOptions(array $args): array {

		$options = [
			'package'         => null,
			'environment'     => null,
			'format'          => 'text',
			'placeholders'    => [],
			'force'           => false,
			'force_confirmed' => false,
			'dry_run'         => false,
			'help'            => false,
		];

		foreach ($args as $arg) {

			if ($arg === '--help' || $arg === '-h') {
				$options['help'] = true;
				continue;
			}

			if ($arg === '--force') {
				$options['force'] = true;
				$options['force_confirmed'] = false;
				continue;
			}
			if (\str_starts_with($arg, '--force=')) {
				$value = \substr($arg, 8);
				if ($value !== 'yes') {
					return self::usageError("Invalid value for --force: '{$value}' (expected 'yes').");
				}
				$options['force'] = true;
				$options['force_confirmed'] = true;
				continue;
			}

			if ($arg === '--dry-run') {
				$options['dry_run'] = true;
				continue;
			}

			if (\str_starts_with($arg, '--environment=')) {
				$value = \substr($arg, 14);
				if ($value === '') {
					return self::usageError('--environment requires a value.');
				}
				$options['environment'] = $value;
				continue;
			}

			if (\str_starts_with($arg, '--format=')) {
				$value = \substr($arg, 9);
				if ($value !== 'text' && $value !== 'json') {
					return self::usageError("Invalid value for --format: '{$value}' (expected 'text' or 'json').");
				}
				$options['format'] = $value;
				continue;
			}

			if (\str_starts_with($arg, '--package=')) {
				$value = \substr($arg, 10);
				if ($value === '' || \preg_match('#^[^/\s]+/[^/\s]+$#', $value) !== 1) {
					return self::usageError("Invalid value for --package: '{$value}' (expected 'vendor/name').");
				}
				$options['package'] = $value;
				continue;
			}

			if (\str_starts_with($arg, '--placeholder=')) {
				$pair = \substr($arg, 14);
				$eq   = \strpos($pair, '=');
				if ($eq === false || $eq === 0) {
					return self::usageError("Malformed --placeholder (expected KEY=VALUE): '{$pair}'.");
				}
				$key = \substr($pair, 0, $eq);
				$val = \substr($pair, $eq + 1);
				if (\preg_match('/^[A-Z][A-Z0-9_]*$/', $key) !== 1) {
					return self::usageError("Invalid placeholder key '{$key}' (expected [A-Z][A-Z0-9_]*).");
				}
				$options['placeholders'][$key] = $val;
				continue;
			}

			return self::usageError("Unknown or unexpected argument: '{$arg}'.");
		}

		return ['ok' => true, 'options' => $options];
	}

	/**
	 * Encode a payload as stable, human-diffable JSON for machine consumers.
	 *
	 * @param  array<string,mixed>  $data
	 * @return string  Pretty JSON without a trailing newline.
	 */
	public static function encodeJson(array $data): string {
		$json = \json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
		return $json === false
			? '{"ok":false,"exit_code":' . ExitCode::GENERAL_ERROR->value . ',"error":"json_encode_failed"}'
			: $json;
	}


	// ----------------------------------------------------------------
	// Internals
	// ----------------------------------------------------------------

	/** @return array{ok:false,error:string} */
	private static function usageError(string $message): array {
		return ['ok' => false, 'error' => $message];
	}

	private function topUsage(): string {
		return <<<TXT
citomni-installer — CitOmni scaffold installer and repair tool

Usage:
  citomni-installer <command> [options]

Commands:
  doctor    Validate environment, manifests, installer config and write access.
  status    Report scaffold state per package.
  install   Perform initial materialization for an explicit environment.
  migrate   Reconcile scaffold and migration references against current sources.
  environment  Switch environment-aware files and Composer posture.
  repair    Recreate missing files from recorded state.
  sync      Sync package-owned scaffold to the current baseline.

Global options:
  --package=<vendor/name>   Limit supported commands to a single package.
  --environment=<env>       Select dev|stage|prod where supported.
  --format=text|json        Output format (default: text).
  --placeholder=KEY=VALUE   Provide a placeholder value (repeatable; overrides config).
  --force                   Force overwrite, but ask before writing.
  --force=yes               Force overwrite without asking (backs up first).
  --dry-run                 Preview without writing (write commands).
  --help, -h                Show help.

Run 'citomni-installer <command> --help' for command-specific help.

TXT;
	}

	/**
	 * Return the help text of one command.
	 *
	 * @param  string  $name  Command name.
	 * @return string  The general help when no command has the name.
	 */
	private function commandUsage(string $name): string {
		return match ($name) {
			'doctor' => <<<TXT
citomni-installer doctor — read-only environment validation

Usage:
  citomni-installer doctor [--package=<vendor/name>] [--environment=<dev|stage|prod>] [--format=text|json]

Checks app-root, vendor/, Composer metadata, scaffold manifests, the installer
config (config/citomni_installer.php, including its omit list) and write access. If
a state file exists it is read to confirm its format_version is supported. Nothing
is created or written.

Exit codes:
  0  ok            1  manifest/config error
  5  unsafe state  6  IO/permission error      2  invalid usage

TXT,
			'status' => <<<TXT
citomni-installer status — read-only scaffold status

Usage:
  citomni-installer status [--package=<vendor/name>] [--environment=<dev|stage|prod>] [--format=text|json]
                           [--placeholder=KEY=VALUE ...]

Reports per file: missing, up_to_date, update_available (stub drift),
placeholder_drift, local_modified, unknown_existing, create_only_present, or
omitted (a create-only target listed under omit in config/citomni_installer.php).
Also compares the citomni/installer block in .gitignore with every installed
package: up_to_date, update_available (also a .gitignore missing in a Git
checkout), malformed, absent (no .gitignore outside a Git checkout), or
unsupported (for example a symlinked .gitignore, which Git does not read).

Placeholder values are resolved from config/citomni_installer.php and then
overridden by any --placeholder options. Drift detection renders managed stubs,
so a stub that contains a token with no resolved value is an error — provide it
via config or --placeholder.

Exit codes:
  0  up to date           3  updates available
  4  conflicts/local mod   1  error                  2  invalid usage

TXT,
			'install' => <<<TXT
citomni-installer install — first materialization for a package

Usage:
  citomni-installer install --environment=<dev|stage|prod> [--package=<vendor/name>] [--format=text|json]
                            [--placeholder=KEY=VALUE ...] [--force|--force=yes] [--dry-run]

Performs initial scaffold materialization for the selected environment, applies
CitOmni's Composer classmap-authoritative posture, dumps autoload with --no-scripts,
and commits v2 installer state only after all materialization succeeds. Existing
environment-aware files must already match the requested rendering; a clean recorded
baseline that only lags behind its package is left to sync. Any other difference
stops install before writing and names every blocking target. Use the environment
command to switch environments. --force applies only to ordinary scaffold conflicts
and never acts as an environment switch. Initial materialization requires all
packages; --package is available only after an environment is recorded. Install
also writes the citomni/installer block in .gitignore from every installed
package, creating a missing .gitignore in a Git checkout; malformed block markers
stop it before writing. Create-only targets listed under omit in
config/citomni_installer.php are never created. Use --dry-run to preview.

Exit codes:
  0  applied / nothing to do   4  conflicts (existing files in the way)
  6  IO/permission error       1  error                  2  invalid usage


TXT,
			'migrate' => <<<TXT
citomni-installer migrate — repeatable scaffold migration and reconciliation

Usage:
  citomni-installer migrate [--environment=<dev|stage|prod>] [--format=text|json]
                            [--placeholder=KEY=VALUE ...] [--dry-run]

The environment defaults to dev when omitted. Legacy v1/no-state applications rebuild
from current manifests. Current v2 applications may be migrated again and use their
recorded managed baselines to protect local edits while every target is re-evaluated
against current package sources. Create-only PHP code differences are preserved and
receive a freshly generated `<target>.new` on every real run as advisory review items;
they do not block Composer posture or v2 state completion. Existing generated sidecars
are overwritten deliberately. Existing `*.tpl` targets are authoritative
current templates. Create-only targets listed under omit in config/citomni_installer.php
are skipped. The command also audits installer placeholders, reports advisory
percent-style uppercase tokens found in current package scaffold sources, lists existing
files that v2 state records but no installed package declares any more (advisory; they
are never updated or deleted), compares root
references with one pinned current citomni/app-skeleton commit while ignoring line-ending
and one final-newline difference, recursively runs
`php -l` on app-owned `.php` and `.php.tpl` files, refreshes the citomni/installer
block in .gitignore (creating a missing .gitignore in a Git checkout), and writes a
Markdown report under var/logs/citomni-installer/migrations/ after real runs.

Exit codes:
  0  applied / advisory review   4  blocking managed review / lint failure / conflict
  5  unsafe state              6  IO/permission error
  1  error                     2  invalid usage

TXT,
			'environment' => <<<TXT
citomni-installer environment — switch the materialized application environment

Usage:
  citomni-installer environment <dev|stage|prod> [--format=text|json]
                                [--placeholder=KEY=VALUE ...] [--dry-run]

Switches only environment-aware scaffold targets. Desired environment bytes are
authoritative: differing existing files are backed up and atomically replaced.
Environment-agnostic scaffold and .gitignore are untouched. Composer
classmap-authoritative is then set for the target environment and dump-autoload
--no-scripts is run before one final state commit. --force and --package are
intentionally unsupported.

Exit codes:
  0  applied / nothing to do   1  error                  2  invalid usage
  5  unsafe state              6  IO/permission error

TXT,
			'repair' => <<<TXT
citomni-installer repair — recreate missing files from recorded state

Usage:
  citomni-installer repair [--package=<vendor/name>] [--format=text|json]
                           [--placeholder=KEY=VALUE ...] [--dry-run]

Recreates only files that are MISSING on disk, using the placeholders recorded in
the state file, then refreshes their baseline. Existing files and targets listed
under omit in config/citomni_installer.php are never touched, and --force has no
effect. Warns when the recorded stub differs from the current stub.
This is not a restore: it does not bring back historical bytes.

Exit codes:
  0  applied / nothing to do   6  IO/permission error
  1  error                     2  invalid usage

TXT,
			'sync' => <<<TXT
citomni-installer sync — controlled scaffold sync

Usage:
  citomni-installer sync [target] [--package=<vendor/name>] [--format=text|json]
                         [--placeholder=KEY=VALUE ...] [--force] [--dry-run]

Creates missing scaffold files, except create-only targets listed under omit in
config/citomni_installer.php, and moves managed files forward to the current
stub/placeholders, but only while the file on disk still matches its recorded
baseline. Locally modified files are never overwritten by default: a sibling
<target>.new is written instead. A managed file that already holds the current
rendering, for example because the .new replaced it, is only recorded as the new
baseline. With --force, a file that differs is backed up and replaced after
confirmation; use --force=yes to confirm without prompting. An optional positional
[target] limits the run to a single app-relative file. Without a target, sync also
refreshes the citomni/installer block in .gitignore from every installed package,
also with --package, and creates a missing .gitignore in a Git checkout. Use
--dry-run to preview.

Exit codes:
  0  up to date / applied      4  conflicts / .new written (manual action)
  6  IO/permission error       1  error                  2  invalid usage

TXT,
			default => $this->topUsage(),
		};
	}
}
