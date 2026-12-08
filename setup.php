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

/*
 * Cacti includes this file on every request, on whatever PHP version the site
 * runs. It must parse on PHP 8.0 (CI lints it there), and nothing under lib/
 * is loaded until gpu_boot() has confirmed PHP 8.2 or later (ADR 0006).
 * Every hook and lifecycle function therefore starts with that check, so an
 * unsupported runtime gets a refusal instead of a parse error that would take
 * down the whole Cacti UI.
 */

/**
 * Gpu php supported.
 *
 * @return bool
 */
function gpu_php_supported(): bool {
	return version_compare(PHP_VERSION, '8.2.0', '>=');
}

/**
 * Gpu boot.
 *
 * @return bool
 */
function gpu_boot(): bool {
	if (!gpu_php_supported()) {
		return false;
	}

	require_once(__DIR__ . '/include/autoload.php');

	return true;
}

/**
 * Refuse with a message naming the required version (REQ-COMPAT-002).
 *
 * Used by the lifecycle functions only. Hook shims return silently instead,
 * because they run on every page and a refused plugin must not flood the log.
 * @return bool
 */
function gpu_refuse_unsupported(): bool {
	if (gpu_php_supported()) {
		return false;
	}

	$message = __('The GPU plugin requires PHP %s or later. This server runs PHP %s, so the plugin was not installed or enabled.', '8.2.0', PHP_VERSION, 'gpu');

	cacti_log('ERROR: ' . $message, false, 'GPU');

	if (PHP_SAPI === 'cli') {
		fwrite(STDERR, $message . PHP_EOL);
	} elseif (function_exists('raise_message')) {
		raise_message('gpu_php', $message, MESSAGE_LEVEL_ERROR);
	}

	return true;
}

/**
 * @return array<string, string>
 */
function plugin_gpu_version(): array {
	$info = parse_ini_file(__DIR__ . '/INFO', true);

	if (!is_array($info) || !isset($info['info']) || !is_array($info['info'])) {
		return array();
	}

	$version = array();

	foreach ($info['info'] as $key => $value) {
		$version[(string) $key] = is_scalar($value) ? (string) $value : '';
	}

	return $version;
}

/**
 * Plugin gpu install.
 */
function plugin_gpu_install(): void {
	if (gpu_refuse_unsupported()) {
		return;
	}

	plugin_gpu_upgrade(true);
}

/**
 * Plugin gpu check config.
 *
 * @return bool
 */
function plugin_gpu_check_config(): bool {
	if (gpu_refuse_unsupported()) {
		return false;
	}

	return plugin_gpu_upgrade(true);
}

/**
 * Common start after include/auth.php establishes the user. Recheck the
 * realm here because cookie and Basic login restore the user after the
 * alternate-realms hook. Disabled plugins and unsupported runtimes refuse.
 * @return bool
 */
function gpu_page_start(): bool {
	if (gpu_boot() && api_plugin_is_enabled('gpu')) {
		if (gpu_page_allowed()) {
			return true;
		}
		http_response_code(403);

		return false;
	}

	top_header();

	html_start_box(__('GPU', 'gpu'), '100%', '', '3', 'center', '');

	print '<tr><td>' . html_escape(gpu_php_supported() ? __('The GPU plugin is not enabled.', 'gpu') : __('The GPU plugin requires PHP %s or later.', '8.2.0', 'gpu')) . '</td></tr>';

	html_end_box();

	bottom_footer();

	return false;
}

/**
 * State-changing actions are accepted only as POST, where csrf-magic checks
 * the token (REQ-UI-004). A GET that names one is sent back to the page
 * without effect.
 *
 * @param list<string> $actions
 * @param string $page
 */
function gpu_require_post(string $page, array $actions): void {
	$action = (string) get_nfilter_request_var('action');

	if (in_array($action, $actions, true) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
		header('Location: ' . $page);
		exit;
	}
}

/**
 * Gpu settings.
 *
 * @return \Somethingwithproof\Gpu\Settings
 */
function gpu_settings(): \Somethingwithproof\Gpu\Settings {
	return (new \Somethingwithproof\Gpu\SettingsRepository(false))->load();
}

/**
 * Gpu nodes.
 *
 * @return \Somethingwithproof\Gpu\NodeRepository
 */
function gpu_nodes(): \Somethingwithproof\Gpu\NodeRepository {
	return new \Somethingwithproof\Gpu\NodeRepository(false, new \Somethingwithproof\Gpu\SystemClock());
}

/**
 * Gpu gpus.
 *
 * @return \Somethingwithproof\Gpu\GpuRepository
 */
function gpu_gpus(): \Somethingwithproof\Gpu\GpuRepository {
	return new \Somethingwithproof\Gpu\GpuRepository(false);
}

/**
 * Gpu poller.
 *
 * @return \Somethingwithproof\Gpu\Poller
 */
function gpu_poller(): \Somethingwithproof\Gpu\Poller {
	$clock       = new \Somethingwithproof\Gpu\SystemClock();
	$gpus        = gpu_gpus();
	$collections = new \Somethingwithproof\Gpu\CollectionRepository(false);
	$retries     = (int) read_config_option('snmp_retries');

	$collector = new \Somethingwithproof\Gpu\Collector(
		new \Somethingwithproof\Gpu\SnmpExtendReader(max(0, $retries)),
		new \Somethingwithproof\Gpu\NvidiaSmiParser(),
		new \Somethingwithproof\Gpu\Inventory($gpus, new \Somethingwithproof\Gpu\IdentityReconciler(), $clock),
		$gpus,
		new \Somethingwithproof\Gpu\ObservationRepository(false),
		$collections,
		new \Somethingwithproof\Gpu\ReindexRepository(false),
		new \Somethingwithproof\Gpu\LockRepository(false),
		$clock,
	);

	return new \Somethingwithproof\Gpu\Poller(gpu_nodes(), $collections, $collector, gpu_provisioner(), new \Somethingwithproof\Gpu\ReindexRepository(false), $clock);
}

/**
 * The provisioner, with the core libraries its API calls need loaded.
 * @return \Somethingwithproof\Gpu\Provisioner
 */
function gpu_provisioner(): \Somethingwithproof\Gpu\Provisioner {
	global $config;

	foreach (array('api_device', 'data_query', 'template', 'api_graph', 'api_data_source', 'utility', 'poller', 'variables', 'functions') as $library) {
		include_once($config['library_path'] . '/' . $library . '.php');
	}

	return new \Somethingwithproof\Gpu\Provisioner(new \Somethingwithproof\Gpu\CactiObjectRepository(false), new \Somethingwithproof\Gpu\CacheRepository(false), new \Somethingwithproof\Gpu\ReindexRepository(false), new \Somethingwithproof\Gpu\SystemClock());
}

/**
 * Gpu templates.
 *
 * @return \Somethingwithproof\Gpu\TemplateInstaller
 */
function gpu_templates(): \Somethingwithproof\Gpu\TemplateInstaller {
	global $config;

	// What core's cli/import_template.php loads for an import: the import
	// itself replicates and repairs through poller.php and utility.php.
	include_once($config['library_path'] . '/import.php');
	include_once($config['library_path'] . '/poller.php');
	include_once($config['library_path'] . '/utility.php');

	return new \Somethingwithproof\Gpu\TemplateInstaller(new \Somethingwithproof\Gpu\CactiObjectRepository(false), new \Somethingwithproof\Gpu\LockRepository(false), __DIR__, rtrim((string) $config['base_path'], '/'));
}

/**
 * Gpu script server.
 *
 * @return \Somethingwithproof\Gpu\ScriptServer
 */
function gpu_script_server(): \Somethingwithproof\Gpu\ScriptServer {
	return new \Somethingwithproof\Gpu\ScriptServer(new \Somethingwithproof\Gpu\CacheRepository(false), new \Somethingwithproof\Gpu\SystemClock(), gpu_settings()->staleAfter);
}

/**
 * Bring the schema, hooks, realms, and shipped templates up to the code's version.
 *
 * Cacti 1.2.31 never calls this itself; check_config and the config_arrays
 * hook do. Fresh installs take the same path as upgrades. The version stored
 * in plugin_config changes only after every migration has succeeded, so an
 * interrupted run is finished by the next one (REQ-LIFE-002).
 *
 * $grant gives newly registered realms to the current user. Only install and
 * check_config pass it: both run from the Plugins page, which needs plugin
 * management. A repair triggered from config_arrays can run for anyone who
 * opens a plugin page, so it must never grant anything.
 * @param bool $grant
 * @return bool
 */
function plugin_gpu_upgrade(bool $grant = false): bool {
	if (!gpu_boot()) {
		return false;
	}

	$info   = plugin_gpu_version();
	$schema = new \Somethingwithproof\Gpu\Schema(false);

	$metadataComplete = ($info['version'] ?? '') !== '' && ($info['author'] ?? '') !== '' && ($info['homepage'] ?? '') !== '';

	if ($metadataComplete && $schema->isCurrent() && $schema->recordedPluginVersion() === $info['version'] && $schema->hooksRegistered() && gpu_templates()->installed()) {
		return true;
	}

	if (!$schema->migrate()) {
		return false;
	}

	$schema->trackTables();

	gpu_setup_hooks($grant);

	// The version is recorded only once the templates are in place, so a
	// failed import is retried by the next repair.
	if (!gpu_templates()->install()) {
		return false;
	}

	// Keep the recorded metadata intact so a repaired INFO file can finish the upgrade.
	if (!$metadataComplete) {
		return false;
	}

	$schema->recordPluginVersion($info['version'], $info['author'], $info['homepage']);

	return true;
}

/**
 * Register hooks and realms.
 *
 * Kept procedural and named *_setup_* because api_plugin_register_hook() and
 * api_plugin_register_realm() refuse callers whose function name does not
 * contain install, upgrade, or setup.
 * @param bool $grant
 */
function gpu_setup_hooks(bool $grant = false): void {
	global $config;

	// Registering a hook replicates plugin config, which needs core lib/poller.php.
	if (!function_exists('replicate_out')) {
		include_once($config['library_path'] . '/poller.php');
	}

	// A hook repaired while the plugin is enabled must be active, or core
	// never calls it; on install and while disabled, core decides.
	$enabled = (new \Somethingwithproof\Gpu\Schema(false))->pluginEnabled();

	foreach (\Somethingwithproof\Gpu\Schema::HOOKS as $hook => $function) {
		api_plugin_register_hook('gpu', $hook, $function, 'setup.php', $enabled);
	}

	foreach (\Somethingwithproof\Gpu\Pages::realms() as $realm) {
		api_plugin_register_realm('gpu', implode(',', $realm['files']), $realm['name'], $grant && $realm['files'] !== \Somethingwithproof\Gpu\Pages::OPERATOR);
	}
}

/**
 * Abort an uninstall that was told to keep the tables but could not untrack
 * them. Core drops every tracked table once plugin_gpu_uninstall() returns
 * and ignores its result, so only stopping the request keeps the tables; the
 * plugin then stays installed and the uninstall can be retried. PHP 8.0
 * syntax, because the unbooted path uses it too.
 * @throws RuntimeException
 */
function gpu_uninstall_stop(): void {
	cacti_log('ERROR: Uninstall stopped: the plugin tables could not be untracked, so Cacti would have dropped the tables it was told to keep', false, 'GPU');

	throw new RuntimeException('The GPU plugin uninstall was stopped to keep its tables. See the Cacti log.');
}

/**
 * Uninstall never touches a Cacti device, data source, graph, or RRD file,
 * and never contacts a GPU node (REQ-LIFE-004, REQ-LIFE-005). Core drops the
 * tracked plugin tables afterwards unless the administrator left "Keep
 * Plugin Tables on Uninstall" checked, which is the default.
 */
function plugin_gpu_uninstall(): void {
	if (!gpu_boot()) {
		include_once(__DIR__ . '/include/unbooted-uninstall.php');
		gpu_uninstall_unbooted();

		return;
	}

	$schema = new \Somethingwithproof\Gpu\Schema(false);

	if (gpu_settings()->keepTablesOnUninstall) {
		if (!$schema->untrackTables()) {
			gpu_uninstall_stop();
		}

		\Somethingwithproof\Gpu\Log::info('Uninstall kept the plugin tables as configured');
	} else {
		$schema->forgetVersion();
	}

	// REQ-LIFE-004: removing the plugin's own templates and data query XML
	// is a separate choice, off by default. It never removes a device, data
	// source, graph, or RRD file.
	if (gpu_settings()->removeObjectsOnUninstall) {
		$report = gpu_templates()->remove(new \Somethingwithproof\Gpu\CactiTemplateRepository(false));

		\Somethingwithproof\Gpu\Log::info(sprintf('Uninstall removed %d of the plugin\'s Cacti objects; kept because still in use or changed: %s', count($report['removed']), $report['kept'] === [] ? 'none' : implode(', ', $report['kept'])));
	}
}

/**
 * Create a Cacti device for a node that has none, through Cacti's own
 * api_device_save() with the site's device defaults (ADR 0010). Returns the
 * new device id, or 0.
 * @param string $description
 * @param string $hostname
 * @param int $template
 * @return int
 */
function gpu_create_device(string $description, string $hostname, int $template): int {
	global $config;

	include_once($config['library_path'] . '/api_device.php');

	$availability = (int) read_config_option('availability_method');
	$max_oids     = (int) read_config_option('max_get_size');
	$threads      = (int) read_config_option('device_threads');

	$id = api_device_save(0, $template, $description, $hostname,
		read_config_option('snmp_community'), read_config_option('snmp_version'),
		read_config_option('snmp_username'), read_config_option('snmp_password'),
		read_config_option('snmp_port'), read_config_option('snmp_timeout'), '',
		$availability > 0 ? $availability : 1, read_config_option('ping_method'), read_config_option('ping_port'),
		read_config_option('ping_timeout'), read_config_option('ping_retries'), '',
		read_config_option('snmp_auth_protocol'), read_config_option('snmp_priv_passphrase'), read_config_option('snmp_priv_protocol'), '', '',
		$max_oids > 0 ? $max_oids : 10, $threads > 0 ? $threads : 1, 1, max(0, (int) read_config_option('default_site')));

	return is_numeric($id) ? (int) $id : 0;
}

/**
 * Remove a device through Cacti's API, which also calls the device_remove
 * hooks.
 * @param int $id
 * @return bool
 */
function gpu_remove_device(int $id): bool {
	global $config;

	include_once($config['library_path'] . '/api_device.php');

	api_device_remove($id);

	return (new \Somethingwithproof\Gpu\CactiObjectRepository(false))->deviceRemoved($id);
}

/**
 * Whether Maint holds a device in maintenance, or null when Maint is not
 * enabled. It asks Maint's own check, guarded, because core has no caller
 * of the is_device_in_maintenance hook (PLAN, Measurement state).
 * @param int $host_id
 * @return ?bool
 */
function gpu_in_maintenance(int $host_id): ?bool {
	global $config;

	if (!api_plugin_is_enabled('maint') || !is_file($config['base_path'] . '/plugins/maint/functions.php')) {
		return null;
	}

	include_once($config['base_path'] . '/plugins/maint/functions.php');

	return function_exists('plugin_maint_check_cacti_host') ? (bool) plugin_maint_check_cacti_host($host_id) : null;
}

/**
 * poller_bottom hook: start the collector in the background once the
 * poller cycle has finished. The collector reads the GPU nodes; the poller
 * itself and the script server input never do (REQ-SS-001).
 */
function gpu_poller_bottom(): void {
	global $config;

	if (!gpu_boot()) {
		return;
	}

	if (!function_exists('exec_background')) {
		include_once($config['library_path'] . '/poller.php');
	}

	// exec_background() silently does nothing for a binary that does not
	// exist, so a bare 'php' fallback would never start the collector.
	$php = trim((string) read_config_option('path_php_binary'));

	if ($php === '' || !is_file($php) || !is_executable($php)) {
		cacti_log('ERROR: The GPU collector was not started because the PHP binary path setting is empty or not an executable file', false, 'GPU');

		return;
	}

	// The one argument is escaped, so no part of it is parsed by a shell.
	$args = '-q ' . cacti_escapeshellarg(__DIR__ . '/poller_gpu.php');

	exec_background($php, $args);
}

/**
 * Gpu casc.
 *
 * @return \Somethingwithproof\Gpu\CascProvider
 */
function gpu_casc(): \Somethingwithproof\Gpu\CascProvider {
	$clock    = new \Somethingwithproof\Gpu\SystemClock();
	$interval = max(60, (int) read_config_option('poller_interval'));

	return new \Somethingwithproof\Gpu\CascProvider(
		new \Somethingwithproof\Gpu\SettingsRepository(false),
		new \Somethingwithproof\Gpu\NodeRepository(false, $clock),
		new \Somethingwithproof\Gpu\GpuRepository(false),
		new \Somethingwithproof\Gpu\CollectionRepository(false),
		new \Somethingwithproof\Gpu\ObservationRepository(false),
		$clock,
		$interval,
	);
}

/**
 * Check whether the given Cacti user is enabled and holds a GPU View (or
 * higher) realm. Uses user-scoped realm lookup so stateless token and CLI
 * callers succeed without an active PHP web session.
 *
 * @param int $userId
 * @return bool
 */
function gpu_user_view_allowed(int $userId): bool {
	if ($userId < 1 || !function_exists('is_realm_allowed')) {
		return false;
	}

	$repo = new \Somethingwithproof\Gpu\RealmRepository(false);

	if ((int) read_config_option('auth_method') !== 0 && !$repo->isUserEnabled($userId)) {
		return false;
	}

	foreach ($repo->viewRealmIds() as $realmId) {
		if (is_realm_allowed($realmId, $userId)) {
			return true;
		}
	}

	return false;
}

/**
 * Gpu ecosystem.
 *
 * @return \Somethingwithproof\Gpu\EcosystemIntegration
 */
function gpu_ecosystem(): \Somethingwithproof\Gpu\EcosystemIntegration {
	$clock    = new \Somethingwithproof\Gpu\SystemClock();
	$interval = max(60, (int) read_config_option('poller_interval'));

	return new \Somethingwithproof\Gpu\EcosystemIntegration(
		new \Somethingwithproof\Gpu\Schema(false),
		new \Somethingwithproof\Gpu\SettingsRepository(false),
		new \Somethingwithproof\Gpu\NodeRepository(false, $clock),
		new \Somethingwithproof\Gpu\GpuRepository(false),
		new \Somethingwithproof\Gpu\CollectionRepository(false),
		new \Somethingwithproof\Gpu\ObservationRepository(false),
		$clock,
		function (int $userId): bool {
			return gpu_user_view_allowed($userId);
		},
		function (int $userId, int $hostId): bool {
			return $userId > 0 && $hostId > 0 && function_exists('is_device_allowed') && is_device_allowed($hostId, $userId);
		},
		$interval,
	);
}

/**
 * replicate_out hook: push plugin configuration tables scoped to the target
 * remote data collector (REQ-REM-002). Aborts if any source read fails so a
 * database error never truncates remote configuration. Preserves GPU and
 * retired records discovered only on the remote collector by using
 * non-truncating replacement for plugin_gpu_gpu and plugin_gpu_retired.
 *
 * @param mixed $data
 * @return mixed
 */
function gpu_replicate_out($data) {
	if (!gpu_boot() || !is_array($data)) {
		return $data;
	}

	$pollerId = isset($data['remote_poller_id']) && is_numeric($data['remote_poller_id']) ? (int) $data['remote_poller_id'] : 0;
	$rcnnId   = $data['rcnn_id'] ?? false;

	if ($pollerId < 1 || !is_object($rcnnId) || !function_exists('replicate_out_table')) {
		return $data;
	}

	$repo   = new \Somethingwithproof\Gpu\ReplicationRepository(false);
	$tables = $repo->tablesForPoller($pollerId);

	if ($tables === null) {
		cacti_log(sprintf('ERROR: Remote poller %d replication aborted because plugin tables could not be read', $pollerId), false, 'GPU');

		return $data;
	}

	foreach ($tables as $table => $rows) {
		if ($table === 'plugin_gpu_node') {
			replicate_out_table($rcnnId, $rows, $table, $pollerId, true);
		} elseif ($rows !== array() || (function_exists('db_table_exists') && !db_table_exists($table, false, $rcnnId))) {
			// Core's replicate_out_table() truncates even when $truncate is false if $rows is empty,
			// so only push non-empty GPU/retired sets or initialize a missing remote table.
			replicate_out_table($rcnnId, $rows, $table, $pollerId, false);
		}
	}

	return $data;
}

/**
 * remote_agent hook: serve read-only inventory and health actions on a remote
 * data collector (REQ-AGENT-001, REQ-AGENT-002). Accepts Cacti's scalar action
 * string, emits JSON and returns true when handled, and passes unrecognized
 * actions through unchanged.
 *
 * @param mixed $data
 * @return mixed
 */
function gpu_remote_agent($data) {
	if (!gpu_boot()) {
		return $data;
	}

	if (is_string($data)) {
		$result = gpu_ecosystem()->handleRemoteAgent($data);

		if ($result !== null) {
			if (!headers_sent()) {
				header('Content-Type: application/json; charset=UTF-8');
			}

			$json = json_encode($result, JSON_UNESCAPED_SLASHES);

			if (is_string($json)) {
				print $json;
			}

			return true;
		}

		return $data;
	}

	if (is_array($data)) {
		$action = isset($data['action']) && is_string($data['action']) ? $data['action'] : '';
		$result = gpu_ecosystem()->handleRemoteAgent($action);

		if ($result !== null) {
			$data['result'] = $result;
		}
	}

	return $data;
}

/**
 * abilities_register hook: expose read-only GPU abilities gated by GPU View realm.
 *
 * @param mixed $registrar
 * @return mixed
 */
function gpu_abilities_register($registrar) {
	if (!gpu_boot()) {
		return $registrar;
	}

	return gpu_ecosystem()->registerAbilities($registrar);
}

/**
 * doctor_register_checks hook: return evaluated GPU diagnostic checks for Cacti Doctor.
 *
 * @param mixed $context
 * @return list<array<string, mixed>>
 */
function gpu_doctor_register_checks($context = array()) {
	if (!gpu_boot()) {
		return array();
	}

	return gpu_ecosystem()->doctorChecks();
}

/**
 * doctor_register_debug_info hook: return read-only GPU diagnostic summary
 * fields for Cacti Doctor as a plain list without cross-plugin imports.
 *
 * @param mixed $context
 * @return list<array<string, mixed>>
 */
function gpu_doctor_register_debug_info($context = array()) {
	if (!gpu_boot()) {
		return array();
	}

	$version = plugin_gpu_version();

	return gpu_ecosystem()->doctorDebugInfo($version['version'] ?? '');
}

/**
 * api_register_resources hook: register read-only GPU REST API resources as
 * plain arrays without cross-plugin PHP imports.
 *
 * @param mixed $resources existing API resource descriptors
 *
 * @return list<mixed>
 */
function gpu_api_register_resources($resources = array()) {
	if (!gpu_boot()) {
		return is_array($resources) ? array_values($resources) : array();
	}

	$registered = gpu_ecosystem()->apiResources();

	if (is_array($resources) && $resources !== array()) {
		return array_values(array_merge(array_values($resources), $registered));
	}

	return $registered;
}

/**
 * casc_register_providers hook: register the GPU CasC provider.
 *
 * @param mixed $providers
 * @return mixed
 */
function gpu_casc_register_providers($providers = null) {
	if (!gpu_boot()) {
		return $providers;
	}

	$descriptor = gpu_ecosystem()->cascDescriptor();

	if (is_object($providers) && method_exists($providers, 'register')) {
		$providers->register($descriptor);

		return $providers;
	}

	return $descriptor;
}

/**
 * device_remove hook: Cacti is deleting these devices. Their nodes are
 * disabled and keep their GPU records (ADR 0010).
 *
 * @param mixed $device_ids
 * @return mixed
 */
function gpu_device_remove($device_ids) {
	if (!gpu_boot() || !is_array($device_ids)) {
		return $device_ids;
	}

	$ids = array();

	foreach ($device_ids as $id) {
		if (is_numeric($id) && (int) $id > 0) {
			$ids[] = (int) $id;
		}
	}

	$disabled = gpu_nodes()->disableForHosts($ids);

	if ($disabled > 0) {
		\Somethingwithproof\Gpu\Log::info(sprintf('%d GPU nodes disabled because their Cacti devices were deleted', $disabled));
	}

	return $device_ids;
}

/**
 * api_device_new hook: a device was saved. If it is a GPU node, make sure
 * a device template change did not detach the GPU data query or change its
 * reindex method (ADR 0010).
 *
 * @param mixed $save
 * @return mixed
 */
function gpu_api_device_new($save) {
	if (!gpu_boot() || !is_array($save) || !isset($save['id']) || !is_numeric($save['id'])) {
		return $save;
	}

	$node = gpu_nodes()->findByHost((int) $save['id']);

	if ($node !== null) {
		gpu_provisioner()->attach($node);
	}

	return $save;
}

/**
 * Gpu config arrays.
 */
function gpu_config_arrays(): void {
	global $menu;

	if (!gpu_boot()) {
		return;
	}

	foreach (\Somethingwithproof\Gpu\Pages::menu() as $file => $title) {
		$menu[__('Management')]['plugins/gpu/' . $file] = $title;
	}

	// Cacti has not checked the session yet; a repair that keeps failing
	// must not rerun, and log, on every anonymous request. A guest visit to
	// graph_view.php leaves the guest ID in the session, so exclude it.
	$sessionUser = $_SESSION['sess_user_id'] ?? 0;

	if (
		is_numeric($sessionUser) && (int) $sessionUser > 0
		&& in_array(get_current_page(), \Somethingwithproof\Gpu\Pages::upgradeTriggers(), true)
		&& (int) $sessionUser !== (int) get_guest_account()
	) {
		plugin_gpu_upgrade();
	}
}

/**
 * Gpu config settings.
 */
function gpu_config_settings(): void {
	global $tabs, $settings;

	if (PHP_SAPI !== 'cli' && !api_plugin_user_realm_auth('gpu_nodes.php')) {
		return;
	}

	if (!gpu_boot()) {
		return;
	}

	$tabs['gpu']     = __('GPU', 'gpu');
	$settings['gpu'] = \Somethingwithproof\Gpu\Settings::form();
}

/**
 * @param array<string, mixed> $nav
 * @return array<string, mixed>
 */
function gpu_draw_navigation_text($nav) {
	global $current_user;

	if (!gpu_boot()) {
		return $nav;
	}

	// Refresh settings after core restores cookie or Basic authentication.
	if (get_current_page() === 'settings.php' && (PHP_SAPI === 'cli' || ($current_user['enabled'] ?? '') === 'on')) {
		gpu_config_settings();
	}

	return array_merge($nav, \Somethingwithproof\Gpu\Pages::navigation());
}

/** Resolve role inheritance against Cacti's current user and group grants. */
function gpu_auth_alternate_realms(): void {
	global $user_auth_realm_filenames;

	static $deferred = array();

	foreach ($deferred as $file => $realm) {
		$user_auth_realm_filenames[$file] = $realm;
	}
	$deferred = array();

	if (!api_plugin_is_enabled('gpu')) {
		return;
	}

	if (empty($_SESSION['sess_user_id'])) {
		// Core restores cookie and Basic authentication after this hook. Only
		// these entrypoints defer the realm check to their post-auth guard.
		$page = get_current_page();

		if (in_array($page, array('gpu_inventory.php', 'gpu_health.php', 'gpu_operator.php'), true) && isset($user_auth_realm_filenames[$page])) {
			$deferred[$page]                  = $user_auth_realm_filenames[$page];
			$user_auth_realm_filenames[$page] = -1;
		}

		return;
	}
	$operator = 'gpu_operator.php';
	$admin = 'gpu_nodes.php';
	$files = array('gpu_inventory.php', 'gpu_health.php');
	$realm = $user_auth_realm_filenames[$admin] ?? 0;
	if ($realm > 0 && is_realm_allowed($realm)) {
		$files[] = $operator;
	} else {
		$realm = $user_auth_realm_filenames[$operator] ?? 0;
		if ($realm <= 0 || !is_realm_allowed($realm)) {
			return;
		}
	}
	foreach ($files as $file) {
		$user_auth_realm_filenames[$file] = $realm;
	}
}

/**
 * Recheck the authenticated user before a plugin page reads data or acts.
 *
 * @return bool
 */
function gpu_page_allowed(): bool {
	global $current_user;

	gpu_auth_alternate_realms();
	$userId    = $current_user['id'] ?? null;
	$sessionId = $_SESSION['sess_user_id'] ?? null;

	return (is_int($userId) || (is_string($userId) && ctype_digit($userId)))
		&& (is_int($sessionId) || (is_string($sessionId) && ctype_digit($sessionId)))
		&& (int) $userId > 0 && (int) $userId === (int) $sessionId
		&& api_plugin_is_enabled('gpu')
		&& ($current_user['enabled'] ?? '') === 'on'
		&& api_plugin_user_realm_auth(get_current_page());
}
