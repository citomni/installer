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

namespace CitOmni\Installer\Tests;

/*
 * Run every suite of this package with the runner of citomni/testing, which CITOMNI_TEST_VENDOR
 * holds. The suites themselves load no other package, so each of them also runs without it.
 *
 * Usage:
 *   php tests/run.php
 *   php tests/lifecycle/run.php    (one suite alone)
 */

$runner = \getenv('CITOMNI_TEST_VENDOR') . '/citomni/testing/src/Runner.php';

if (!\is_file($runner)) {
	\fwrite(\STDERR, "FAIL tests/run.php - Needs citomni/testing. Set CITOMNI_TEST_VENDOR to a directory that holds the packages as <vendor>/<name>, citomni/testing included, such as an app's vendor/.\n");
	\fwrite(\STDOUT, "0 passed, 1 failed, 0 skipped\n");
	exit(1);
}

require $runner;

exit(\CitOmni\Testing\Runner::package(\dirname(__DIR__)));
