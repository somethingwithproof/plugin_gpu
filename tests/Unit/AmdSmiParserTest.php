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

use Somethingwithproof\Gpu\AdminState;
use Somethingwithproof\Gpu\AmdSmiParser;
use Somethingwithproof\Gpu\CollectionError;
use Somethingwithproof\Gpu\ExtendOutput;
use Somethingwithproof\Gpu\GpuReport;
use Somethingwithproof\Gpu\GpuSnapshot;
use Somethingwithproof\Gpu\IdentityReconciler;
use Somethingwithproof\Gpu\MetricModel;
use Somethingwithproof\Gpu\Node;
use Somethingwithproof\Gpu\Vendor;

const AMD_UUID_0 = '11111111-2222-3333-4444-555555555501';
const AMD_UUID_1 = '11111111-2222-3333-4444-555555555502';

it('normalizes AMD Instinct MI300 amd-smi JSON into MetricModel with separate throttle accumulators and partitions', function () {
	$listJson = json_encode([
		[
			'gpu'            => 0,
			'bdf'            => '0000:0c:00.0',
			'uuid'           => strtoupper(AMD_UUID_0),
			'kfd_id'         => 1001,
			'node_id'        => 2,
			'partition_id'   => 0,
			'market_name'    => 'AMD Instinct MI300X',
			'driver_version' => '6.8.5',
		],
	], JSON_THROW_ON_ERROR);

	$metricJson = json_encode([
		[
			'gpu'               => 0,
			'uuid'              => strtoupper(AMD_UUID_0),
			'bdf'               => '0000:0c:00.0',
			'compute_partition' => 'SPX',
			'memory_partition'  => 'NPS1',
			'usage'             => [
				'gfx_activity' => ['value' => 74, 'unit' => '%'],
				'umc_activity' => ['value' => 52, 'unit' => '%'],
			],
			'mem_usage' => [
				'total_vram' => ['value' => 196608, 'unit' => 'MiB'],
				'used_vram'  => ['value' => 32768, 'unit' => 'MiB'],
			],
			'power' => [
				'socket_power' => ['value' => 415.5, 'unit' => 'W'],
				'power_limit'  => ['value' => 750, 'unit' => 'W'],
			],
			'temperature' => [
				'edge'    => 'N/A',
				'hotspot' => ['value' => 68, 'unit' => 'C'],
			],
			'clock' => [
				'gfx_0' => ['clk' => ['value' => 2100, 'unit' => 'MHz']],
				'mem_0' => ['clk' => ['value' => 1300, 'unit' => 'MHz']],
			],
			'ecc' => [
				'total_correctable_count'   => ['value' => 12, 'unit' => 'count'],
				'total_uncorrectable_count' => ['value' => 0, 'unit' => 'count'],
			],
			'throttle' => [
				'accumulation_counter'             => ['value' => 1000, 'unit' => 'ticks'],
				'ppt_accumulated'                  => ['value' => 45, 'unit' => 'ticks'],
				'ppt_violation_status'             => 'ACTIVE',
				'socket_thermal_violation_status'  => 'NOT ACTIVE',
				'hbm_thermal_violation_status'     => 'N/A',
				'vr_thermal_violation_status'      => 'NOT ACTIVE',
			],
			'pcie' => [
				'current_bandwidth_sent'     => ['value' => 128, 'unit' => 'Mb/s'],
				'current_bandwidth_received' => ['value' => 64, 'unit' => 'Mb/s'],
			],
		],
	], JSON_THROW_ON_ERROR);

	$collection = (new AmdSmiParser())->parseJson($listJson, $metricJson, 1800000500);

	expect($collection->backend)->toBe(AmdSmiParser::BACKEND)
		->and($collection->readings)->toHaveCount(1);

	$reading = $collection->readings[0];

	expect($reading->report->vendor)->toBe(Vendor::Amd)
		->and($reading->report->uuid)->toBe(AMD_UUID_0)
		->and($reading->report->key())->toBe('amd/' . AMD_UUID_0)
		->and($reading->report->pciBusId)->toBe('00000000:0C:00.0')
		->and($reading->report->partitionInfo)->toBe('partition=0,compute=SPX,memory=NPS1')
		->and($reading->values['util_gpu'])->toBe(74.0)
		->and($reading->values['util_mem'])->toBe(52.0)
		->and($reading->values['mem_used'])->toBe(32768.0 * MetricModel::MIB)
		->and($reading->values['mem_total'])->toBe(196608.0 * MetricModel::MIB)
		// Falls back to junction/hotspot when edge is N/A.
		->and($reading->values['temp_gpu'])->toBe(68.0)
		->and($reading->values['power'])->toBe(415.5)
		->and($reading->values['power_limit'])->toBe(750.0)
		->and($reading->values['clock_sm'])->toBe(2100.0)
		->and($reading->values['clock_mem'])->toBe(1300.0)
		->and($reading->values['ecc_corr'])->toBe(12.0)
		->and($reading->values['ecc_uncorr'])->toBe(0.0)
		->and($reading->values['thr_sw_power_cap'])->toBe(1.0)
		->and($reading->values['thr_sw_thermal'])->toBe(0.0)
		->and($reading->values['thr_hw_thermal'])->toBe(0.0)
		->and($reading->values['thr_hw_slowdown'])->toBeNull()
		->and($reading->mask)->toBeNull()
		->and($reading->vendorExtensions['ppt_accumulated'])->toBe(45.0)
		->and($reading->vendorExtensions['accumulation_counter'])->toBe(1000.0)
		->and($reading->vendorExtensions['pcie_tx_bytes'])->toBe(128.0 * MetricModel::MIB)
		->and($reading->vendorExtensions['pcie_rx_bytes'])->toBe(64.0 * MetricModel::MIB);
});

it('leaves ASIC-unsupported fields as unknown on older MI250 generations', function () {
	$listJson = json_encode([
		['gpu' => 0, 'bdf' => '0000:c1:00.0', 'uuid' => 'GPU-' . AMD_UUID_1, 'market_name' => 'AMD Instinct MI250X'],
	], JSON_THROW_ON_ERROR);

	$metricJson = json_encode([
		[
			'gpu'         => 0,
			'usage'       => ['gfx_activity' => ['value' => 10, 'unit' => '%'], 'umc_activity' => 'N/A'],
			'temperature' => ['edge' => ['value' => 42, 'unit' => 'C']],
			'ecc'         => ['total_correctable_count' => 'N/A', 'total_uncorrectable_count' => 'N/A'],
		],
	], JSON_THROW_ON_ERROR);

	$reading = (new AmdSmiParser())->parseJson($listJson, $metricJson, 1800000600)->readings[0];

	expect($reading->report->uuid)->toBe(AMD_UUID_1)
		->and($reading->values['util_gpu'])->toBe(10.0)
		->and($reading->values['util_mem'])->toBeNull()
		->and($reading->values['temp_gpu'])->toBe(42.0)
		->and($reading->values['ecc_corr'])->toBeNull()
		->and($reading->values['thr_sw_power_cap'])->toBeNull();
});

it('ignores numeric ECC totals when amd-smi explicitly reports ECC disabled', function () {
	$list    = json_encode([['gpu' => 0, 'uuid' => AMD_UUID_0, 'bdf' => '0000:0c:00.0']], JSON_THROW_ON_ERROR);
	$metrics = json_encode([[
		'gpu'   => 0,
		'usage' => ['gfx_activity' => 37],
		'ecc'   => ['enabled' => false, 'total_correctable_count' => 0, 'total_uncorrectable_count' => 7],
	]], JSON_THROW_ON_ERROR);

	$reading = (new AmdSmiParser())->parseJson($list, $metrics, 1800000600)->readings[0];

	expect($reading->eccMode)->toBe('disabled')
		->and($reading->values['ecc_corr'])->toBeNull()
		->and($reading->values['ecc_uncorr'])->toBeNull()
		->and($reading->values['util_gpu'])->toBe(37.0);
});

it('rejects identity mismatch between amd-smi list and metric invocations', function () {
	$listJson = json_encode([
		['gpu' => 0, 'bdf' => '0000:0c:00.0', 'uuid' => AMD_UUID_0],
	], JSON_THROW_ON_ERROR);
	$metricJson = json_encode([
		['gpu' => 0, 'bdf' => '0000:0d:00.0', 'uuid' => AMD_UUID_0],
	], JSON_THROW_ON_ERROR);

	expect(fn () => (new AmdSmiParser())->parseJson($listJson, $metricJson, 1800000700))
		->toThrow(CollectionError::class, 'BDF does not match');
});

it('reconciles a mixed NVIDIA and AMD node snapshot cleanly in IdentityReconciler', function () {
	$node = new Node(1, 10, AdminState::Enabled, 'mixed-node', true, 1, 1);
	$snap = GpuSnapshot::create('mixed', '1.0', [
		GpuReport::create(Vendor::Nvidia, 'GPU-00000000-0000-4000-8000-0000000000a1', 0, '0000:18:00.0', 'NVIDIA H100', '580.95.05'),
		GpuReport::create(Vendor::Amd, AMD_UUID_0, 1, '0000:c1:00.0', 'AMD Instinct MI300X', '6.8.5'),
	]);

	$changes = (new IdentityReconciler())->reconcile($node, [], $snap, 3, 1800000800);

	expect($changes->created)->toHaveCount(2)
		->and($changes->created[0]->vendor)->toBe(Vendor::Nvidia)
		->and($changes->created[1]->vendor)->toBe(Vendor::Amd);
});

it('normalizes GPU- prefixed and bare AMD UUIDs consistently and detects canonical duplicates', function () {
	$listJson = json_encode([
		['gpu' => 0, 'bdf' => '0000:0c:00.0', 'uuid' => 'GPU-' . strtoupper(AMD_UUID_0), 'market_name' => 'AMD Instinct MI300X'],
	], JSON_THROW_ON_ERROR);
	$metricJson = json_encode([
		['uuid' => AMD_UUID_0, 'bdf' => '0000:0c:00.0', 'usage' => ['gfx_activity' => ['value' => 33, 'unit' => '%']]],
	], JSON_THROW_ON_ERROR);

	$collection = (new AmdSmiParser())->parseJson($listJson, $metricJson, 1800000900);
	expect($collection->readings)->toHaveCount(1)
		->and($collection->readings[0]->report->uuid)->toBe(AMD_UUID_0)
		->and($collection->readings[0]->values['util_gpu'])->toBe(33.0);

	$dupList = json_encode([
		['gpu' => 0, 'bdf' => '0000:0c:00.0', 'uuid' => 'GPU-' . AMD_UUID_0],
		['gpu' => 1, 'bdf' => '0000:0d:00.0', 'uuid' => AMD_UUID_0],
	], JSON_THROW_ON_ERROR);

	expect(fn () => (new AmdSmiParser())->parseJson($dupList, '[]', 1800000900))
		->toThrow(CollectionError::class, 'duplicate GPU UUID');
});

it('matches AMD metric rows by normalized BDF when UUID is absent and rejects ambiguous BDFs', function () {
	$listJson = json_encode([
		['gpu' => 0, 'bdf' => '0000:0c:00.0', 'uuid' => AMD_UUID_0, 'market_name' => 'AMD Instinct MI300X'],
		['gpu' => 1, 'bdf' => '0000:0d:00.0', 'uuid' => AMD_UUID_1, 'market_name' => 'AMD Instinct MI300X'],
	], JSON_THROW_ON_ERROR);

	// Metric row has only BDF (8-digit domain spelling) and no UUID or gpu ordinal.
	$metricByBdf = json_encode([
		['bdf' => '00000000:0D:00.0', 'usage' => ['gfx_activity' => ['value' => 61, 'unit' => '%']]],
	], JSON_THROW_ON_ERROR);

	$reading = (new AmdSmiParser())->parseJson($listJson, $metricByBdf, 1800000950)->readings[0];
	expect($reading->report->uuid)->toBe(AMD_UUID_1)
		->and($reading->values['util_gpu'])->toBe(61.0);

	// Contradicting UUID is still rejected even when BDF matches a list row.
	$badUuid = json_encode([
		['uuid' => '99999999-9999-9999-9999-999999999999', 'bdf' => '0000:0c:00.0'],
	], JSON_THROW_ON_ERROR);
	expect(fn () => (new AmdSmiParser())->parseJson($listJson, $badUuid, 1800000950))
		->toThrow(CollectionError::class, 'UUID does not match');

	// Ambiguous BDF in list is rejected when metric supplies only BDF.
	$ambiguousList = json_encode([
		['gpu' => 0, 'bdf' => '0000:0c:00.0', 'uuid' => AMD_UUID_0],
		['gpu' => 1, 'bdf' => '0000:0c:00.0', 'uuid' => AMD_UUID_1],
	], JSON_THROW_ON_ERROR);
	$metricAmbiguous = json_encode([
		['bdf' => '0000:0c:00.0'],
	], JSON_THROW_ON_ERROR);

	expect(fn () => (new AmdSmiParser())->parseJson($ambiguousList, $metricAmbiguous, 1800000950))
		->toThrow(CollectionError::class, 'ambiguous');
});

function amd_extend_output(array $rows): ExtendOutput {
	$lines = explode("\n", json_encode($rows, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

	return new ExtendOutput(0, count($lines), $lines);
}

it('refuses an ambiguous AMD GPU index but still matches an explicit UUID', function (string $index) {
	$list = amd_extend_output([
		['gpu' => 0, 'bdf' => '0000:0c:00.0', 'uuid' => AMD_UUID_0],
		['gpu' => $index, 'bdf' => '0000:0d:00.0', 'uuid' => AMD_UUID_1],
	]);
	$metric = ['gpu' => 0, 'usage' => ['gfx_activity' => 61]];
	$parser = new AmdSmiParser();

	expect(fn () => $parser->parseExtend($list, amd_extend_output([$metric]), 1800000950))
		->toThrow(CollectionError::class, 'ambiguous');

	$metric['uuid'] = AMD_UUID_0;
	$reading = $parser->parseExtend($list, amd_extend_output([$metric]), 1800000950)->readings[0];
	expect($reading->report->uuid)->toBe(AMD_UUID_0)
		->and($reading->values['util_gpu'])->toBe(61.0);
})->with(['0', '00']);

it('keeps accumulated PPT ticks separate from the current power cap status', function (string $ticks) {
	$list = amd_extend_output([['gpu' => 0, 'bdf' => '0000:0c:00.0', 'uuid' => AMD_UUID_0]]);
	$metrics = amd_extend_output([[
		'gpu'      => 0,
		'throttle' => ['ppt_accumulated' => ['value' => $ticks, 'unit' => 'ticks']],
	]]);

	$reading = (new AmdSmiParser())->parseExtend($list, $metrics, 1800000950)->readings[0];
	expect($reading->values['thr_sw_power_cap'])->toBeNull()
		->and($reading->vendorExtensions['ppt_accumulated'])->toBe((float) $ticks);
})->with(['0', '1']);

it('reports AMD fan speed as a percentage only when known', function (array $fan, ?float $expected) {
	$list = amd_extend_output([['gpu' => 0, 'bdf' => '0000:0c:00.0', 'uuid' => AMD_UUID_0]]);
	$metrics = amd_extend_output([['gpu' => 0, 'fan' => $fan]]);

	$reading = (new AmdSmiParser())->parseExtend($list, $metrics, 1800000950)->readings[0];
	expect($reading->extendedTelemetry()->fanSpeedPct)->toBe($expected);
})->with([
	'reported usage' => [['usage' => ['value' => 48.5, 'unit' => '%'], 'speed' => 128, 'max' => 255], 48.5],
	'raw scale'      => [['speed' => 128, 'max' => 255], 50.2],
	'stopped fan'    => [['speed' => 0, 'max' => 255], 0.0],
	'unknown scale'  => [['speed' => 64], null],
	'zero maximum'   => [['speed' => 64, 'max' => 0], null],
	'above maximum'  => [['speed' => 256, 'max' => 255], null],
	'unavailable'    => [['usage' => 'N/A', 'speed' => 128, 'max' => 255], null],
]);

it('uses the unit of the selected AMD PCIe bandwidth field', function (array $pcie, ?float $tx, ?float $rx) {
	$list = amd_extend_output([['gpu' => 0, 'bdf' => '0000:0c:00.0', 'uuid' => AMD_UUID_0]]);
	$metrics = amd_extend_output([['gpu' => 0, 'pcie' => $pcie]]);

	$reading = (new AmdSmiParser())->parseExtend($list, $metrics, 1800000950)->readings[0];
	expect($reading->vendorExtensions['pcie_tx_bytes'])->toBe($tx)
		->and($reading->vendorExtensions['pcie_rx_bytes'])->toBe($rx);
})->with([
	'null aliases' => [[
		'tx_bytes'                   => null,
		'bandwidth_rx'               => null,
		'current_bandwidth_sent'     => 128,
		'current_bandwidth_received' => 64,
	], 128.0 * MetricModel::MIB, 64.0 * MetricModel::MIB],
	'unavailable aliases' => [[
		'tx'                         => 'N/A',
		'rx_bytes'                   => ['value' => 'N/A', 'unit' => 'B'],
		'current_bandwidth_sent'     => ['value' => 3, 'unit' => 'Mb/s'],
		'current_bandwidth_received' => ['value' => 1024, 'unit' => 'KiB/s'],
	], 3.0 * MetricModel::MIB, 1.0 * MetricModel::MIB],
	'valid byte counts take priority' => [[
		'tx_bytes'                   => 0,
		'rx'                         => 32,
		'current_bandwidth_sent'     => 128,
		'current_bandwidth_received' => 64,
	], 0.0, 32.0],
	'all unavailable' => [['tx' => 'N/A', 'current_bandwidth_received' => null], null, null],
]);
