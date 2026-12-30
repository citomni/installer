# Environment materialization and failure recovery

This describes the explicit-environment implementation and its hardening changes.
Normal lifecycle commands use strict state format 2 without fallback. The repeatable
`migrate` command can rebuild known v1/no-state materialization or reconcile current
v2 state against today's package sources and migration references.

## Commands

Run commands from the application root after Composer has installed its packages:

```sh
vendor/bin/citomni-installer install --environment=dev
vendor/bin/citomni-installer migrate --dry-run
vendor/bin/citomni-installer migrate
vendor/bin/citomni-installer migrate --environment=stage
vendor/bin/citomni-installer environment stage --dry-run
vendor/bin/citomni-installer environment stage
vendor/bin/citomni-installer environment prod
vendor/bin/citomni-installer environment dev
```

The initial install must include all discovered scaffold packages. A package filter
cannot establish a global environment. Later installs may use `--package` with the
recorded environment. `install --force` cannot switch an existing environment.

Install adopts an existing environment-aware target only when its bytes equal the
requested rendering. A clean recorded baseline of the same environment that lags
behind its package (`update_available` or `placeholder_drift`) is left unchanged for
`sync`. Any other difference stops install before it writes anything, and the error
lists every blocking target with its status as the reason. `unknown_existing` means
there is no recorded baseline, so another environment, an older package revision and
a local edit cannot be told apart; `local_modified` means the file differs from its
recorded baseline. A build or checkout that commits package-managed targets meets
`unknown_existing` as soon as a package changes, which is why the installer keeps
those targets in its `.gitignore` block (see the README).


The `migrate` command is a repeatable migration/reconciliation path. When state is
missing or v1, legacy package/file baselines are ignored and current installed manifests
plus current placeholder resolution are authoritative. A known v1 state is backed up
and removed before current v2 state is committed. When state is already v2, its managed
baselines are retained so clean upstream drift can advance safely while local managed
edits receive `.new` instead of being overwritten. Create-only targets are re-evaluated
against current package sources on every run; genuine local code/content differences
remain local, receive a freshly overwritten `.new` reference, and are advisory rather than
blocking because create-only files are app-owned after creation. The environment defaults
to dev when omitted. Migration also reports `%UPPER_SNAKE_CASE%`-style tokens found in current package scaffold sources as advisory source-hygiene warnings, audits app-skeleton references while ignoring line-ending and one final-newline differences, and recursively runs `php -l` over app-owned `.php` and `.php.tpl` files for the report.

The `environment` command selects only environment-aware manifest entries. It
replaces differing bytes with the selected environment's rendering and backs up
existing targets before replacement. Ordinary source-only entries and `.gitignore`
are unaffected. Repair and sync use the recorded environment and reject `--environment`.

## Recovery after a failed command

Scaffold writes and Composer operations are not one transaction. If Composer fails,
files already written remain in place, and composer.json or generated autoload files
may also have changed. Environment state is committed only after all scaffold actions
and Composer steps succeed. There is no rollback command or automatic rollback.

Correct the reported cause and rerun the same command with the same environment and
placeholder values. A normal managed file without a committed baseline can be adopted
when its bytes exactly match the current rendering. A differing normal managed file
still conflicts unless a forced replacement is explicitly requested. A differing
environment-aware file stops install before any write, so deleting a stale
package-managed file and rerunning install recreates it from the installed package.

An existing create-only file can acquire a missing repair record when every required
token resolves and its bytes exactly match the rendering. Local edits and existing
create-only files whose tokens cannot be resolved are left untouched. No record is
invented for bytes that the installer cannot reproduce.

When two environment sources render identical bytes, state still records the current
source, type, policy, stub checksum, and placeholder snapshot. This allows a later
repair to use the correct inputs even when no target replacement was needed.

## Concurrent commands, paths, and backups

All real CLI write commands acquire the same nonblocking advisory lock before reading
state or manifests and hold it through confirmation, file writes, Composer, and state
persistence. A competing writer exits with code 4. The lock file is:

```text
var/state/citomni/installer.lock
```

The file is intentionally retained after release. Removing a live lock file would
allow different processes to lock different filesystem objects. A command rejected
during preflight can therefore leave its lock file and parent directories behind;
no scaffold or environment state is materialized by acquiring the lock. Dry runs do
not acquire the lock or write files.

The applier also verifies the target path, existence, and content observed during
planning before replacing/adopting a target. Environment no-ops receive the same
check. Changed targets produce conflicts. This protects against edits between plan
and apply, but is not an atomic compare-and-swap against unrelated programs: An
external editor can still race the final check. Direct engine callers must acquire
InstallerLock around discovery, planning, apply, and finalization themselves.

Discovery validates ownership across all manifests before applying any package or
environment filter. Duplicate resolved targets, file/directory overlaps, installer
metadata targets, and targets inside vendor are rejected. Checks include symlink
aliases and conservative ASCII case folding on Windows. Other application state
under var/state/citomni remains available to packages.

ScaffoldState resolves its fixed state path through PathGuard for reads and writes.
Unsafe state paths fail, and doctor reports unsafe write paths instead of silently
omitting them.

Each backup run uses a UTC timestamp with microseconds and a random suffix, then
reserves its directory with exclusive creation. Existing backup files are never
replaced. Use `backup_dir` in the command JSON result to identify that run's directory;
it may be empty if the command failed after reservation. Do not infer the directory
from modification times. Atomic replacements preserve existing Unix rwx permission
bits, including executable and restrictive modes; ownership, ACLs, and special mode
bits are not copied. New files retain the existing creation/umask behavior.

## Composer context and diagnostics

Materialization first verifies Composer availability, the selected project file,
and the effective vendor directory. COMPOSER must resolve to the application's
composer.json, and Composer's effective vendor-dir must resolve to its vendor tree.
Overrides that select other locations fail before scaffold writes.

Composer sets classmap-authoritative to false for dev and true for stage/prod, then
runs dump-autoload with --no-scripts and --no-interaction. Composer plugins are not
disabled for these materialization commands. Root package scripts are not run.
Dry-run text and JSON include the planned Composer setting.

Package discovery reads paths, versions, and extra metadata from the selected vendor
tree's installed.json. It does not consult process-global Composer InstalledVersions.

Per-file failures may include `error_type` (`io`, `conflict`, or `general`) in JSON.
Filesystem failures map to exit 6, conflicts and stale plans to 4, and general failures
to 1. Unknown status package filters fail rather than returning a successful empty
result. Unsafe recorded state uses exit 5; invalid command usage uses exit 2.

Constructor changes for direct callers: ScaffoldState now takes PathGuard;
AbstractWriteCommand and its concrete install/environment constructors also require
InstallerLock; ScaffoldManifestLocator also takes InstallerConfig, the source of the
application's omit list. Prefer ScaffoldState::forAppRoot(),
ScaffoldManifestLocator::forAppRoot() and InstallerCli for normal usage.

## Tests

The suites follow the [CitOmni testing guide](https://github.com/citomni/docs/blob/main/contribute/testing-guide.md):
each one is a standalone PHP script without a test framework. They require PHP 8.5 or
newer, autoload this checkout directly, and create disposable fixtures; no Composer
install is needed. `tests/run.php` runs them all with the runner of citomni/testing,
which it takes from the directory in `CITOMNI_TEST_VENDOR`, such as an app's `vendor/`,
and fails without it. One suite alone needs neither the runner nor the variable:

```sh
php tests/run.php
php tests/lifecycle/run.php
```

The lifecycle suite covers environment materialization end to end. Most of its cases
use a controlled Composer substitute to exercise failures deterministically, including
a dev, stage, prod, dev cycle that checks dry runs, the recorded environment, the
Composer posture, the rendered target, backups, and `status` after every switch. An
optional case uses an actual Composer PHAR, verifies the generated autoloader's
authoritative setting in a fresh PHP process for dev/stage/prod/dev, and checks that a
root post-autoload-dump script did not run:

```sh
php tests/lifecycle/run.php --composer=/absolute/path/to/composer.phar
```

The optional case isolates COMPOSER_HOME and runs only config and dump-autoload on
local fixtures; it does not resolve or download dependencies. The selected PHAR must
be runnable by the PHP binary executing the tests. Without `--composer`, and where the
platform lacks a capability (Windows-only checks, symlinks, Unix modes), checks are
reported as skipped; `tests/lifecycle/README.md` lists them with the expected totals.
