<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_gpu, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_gpu
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 */

namespace Somethingwithproof\Gpu;

/**
 * Resolves plugin_realms IDs for stateless permission checks outside page auth,
 * such as MCP ability and REST API authorization.
 */
final class RealmRepository {
	/**
	 * Construct a new RealmRepository instance.
	 *
	 * @param \PDO|false $connection
	 */
	public function __construct(private readonly \PDO|false $connection) {
	}

	/**
	 * Check whether the given Cacti user exists and is enabled.
	 *
	 * Cacti's is_realm_allowed($realm, $userId) checks realm grants without
	 * checking user_auth.enabled when $userId is passed explicitly.
	 *
	 * @param int $userId Cacti user_auth.id
	 *
	 * @return bool
	 */
	public function isUserEnabled(int $userId): bool {
		if ($userId < 1) {
			return false;
		}

		$enabled = db_fetch_cell_prepared(
			'SELECT enabled FROM user_auth WHERE id = ?',
			[$userId],
			'',
			true,
			$this->connection,
		);

		return is_string($enabled) && strtolower(trim($enabled)) === 'on';
	}

	/**
	 * Return Cacti realm IDs (plugin_realms.id + 100) granting View or higher
	 * access to GPU monitoring.
	 *
	 * @return list<int>
	 */
	public function viewRealmIds(): array {
		$ids = [];

		foreach (Row::rows(db_fetch_assoc_prepared("SELECT id FROM plugin_realms WHERE plugin = 'gpu' ORDER BY id", [], true, $this->connection)) as $row) {
			$id = Row::int($row, 'id', 0, 1);

			if ($id > 0) {
				$ids[] = $id + 100;
			}
		}

		return $ids;
	}
}
