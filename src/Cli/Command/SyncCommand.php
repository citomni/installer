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

namespace CitOmni\Installer\Cli\Command;

/**
 * SyncCommand: CLI adapter that brings scaffold files to the current rendering.
 *
 * Adds two things to the shared write flow: An optional positional target that limits the run to
 * one file, and the upkeep of the installer block in .gitignore when no target is given.
 * BuildScaffoldPlan decides what happens to each file; options, locking and output belong to
 * AbstractWriteCommand.
 */
final class SyncCommand extends AbstractWriteCommand {

	/**
	 * Name the command for BuildScaffoldPlan and the output.
	 *
	 * @return string
	 */
	protected function commandName(): string {
		return 'sync';
	}


	/**
	 * Accept one positional target.
	 *
	 * @return bool
	 */
	protected function acceptsPositionalTarget(): bool {
		return true;
	}


	/**
	 * Maintain the installer block in .gitignore.
	 *
	 * @return bool
	 */
	protected function maintainsGitignore(): bool {
		return true;
	}
}
