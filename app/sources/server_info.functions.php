<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 *
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 *
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * Certain components of this file may be under different licenses. For
 * details, see the `licenses` directory or individual file headers.
 * ---
 * What the server offers: cores, memory, disks. Shared by the Health page and the control centre of the
 * administrators.
 *
 * @file      server_info.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Cores this instance can use: the ones of the server, or the quota of the container.
 *
 * @return int
 */
function tpGetCpuCores(): int
{
    $detected = 1;
    $cpuinfo = '/proc/cpuinfo';
    if (is_readable($cpuinfo) === true) {
        $content = @file_get_contents($cpuinfo);
        if ($content !== false) {
            preg_match_all('/^processor\s*:/m', $content, $m);
            $count = count($m[0]);
            if ($count > 0) {
                $detected = $count;
            }
        }
    }

    $env = getenv('NUMBER_OF_PROCESSORS');
    if ($detected === 1 && $env !== false && (int) $env > 0) {
        $detected = (int) $env;
    }

    // Respect container CPU quotas instead of always reporting host capacity.
    $quotaFiles = array(
        array('/sys/fs/cgroup/cpu.max', true),
        array('/sys/fs/cgroup/cpu/cpu.cfs_quota_us', false),
    );
    foreach ($quotaFiles as $quotaDefinition) {
        [$quotaPath, $isV2] = $quotaDefinition;
        if (is_readable($quotaPath) === false) {
            continue;
        }

        if ($isV2 === true) {
            $parts = preg_split('/\s+/', trim((string) file_get_contents($quotaPath)));
            if (is_array($parts) === false || count($parts) < 2 || $parts[0] === 'max') {
                continue;
            }
            $quota = (int) $parts[0];
            $period = (int) $parts[1];
        } else {
            $periodPath = '/sys/fs/cgroup/cpu/cpu.cfs_period_us';
            if (is_readable($periodPath) === false) {
                continue;
            }
            $quota = (int) trim((string) file_get_contents($quotaPath));
            $period = (int) trim((string) file_get_contents($periodPath));
        }

        if ($quota > 0 && $period > 0) {
            $detected = min($detected, max(1, (int) ceil($quota / $period)));
        }
    }

    return max(1, $detected);
}

/**
 * Memory of the server, or of the container when it has a limit.
 *
 * @return array<string, mixed>
 */
function tpGetMemInfo(): array
{
    $meminfo = '/proc/meminfo';
    $result = array(
        'total_mb' => 0,
        'available_mb' => 0,
        'used_mb' => 0,
        'used_percent' => 0,
        'swap_total_mb' => 0,
        'swap_free_mb' => 0,
        'source' => 'unavailable',
    );

    if (is_readable($meminfo) === true) {
        $lines = @file($meminfo, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines !== false) {
            $vals = array();
            foreach ($lines as $line) {
                if (preg_match('/^(\w+):\s+(\d+)\s+kB$/', $line, $m) === 1) {
                    $vals[$m[1]] = (int) $m[2];
                }
            }

            $totalKb = (int) ($vals['MemTotal'] ?? 0);
            $availKb = (int) ($vals['MemAvailable'] ?? 0);
            $swapTotalKb = (int) ($vals['SwapTotal'] ?? 0);
            $swapFreeKb = (int) ($vals['SwapFree'] ?? 0);

            $totalMb = (int) round($totalKb / 1024);
            $availMb = (int) round($availKb / 1024);
            $usedMb = max(0, $totalMb - $availMb);

            $result['total_mb'] = $totalMb;
            $result['available_mb'] = $availMb;
            $result['used_mb'] = $usedMb;
            $result['used_percent'] = $totalMb > 0 ? round(($usedMb / $totalMb) * 100, 2) : 0;
            $result['swap_total_mb'] = (int) round($swapTotalKb / 1024);
            $result['swap_free_mb'] = (int) round($swapFreeKb / 1024);
            $result['source'] = 'host';
        }
    }

    $cgroupCandidates = array(
        array('/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory.current', 'cgroup_v2'),
        array('/sys/fs/cgroup/memory/memory.limit_in_bytes', '/sys/fs/cgroup/memory/memory.usage_in_bytes', 'cgroup_v1'),
    );
    foreach ($cgroupCandidates as $candidate) {
        [$limitPath, $usagePath, $source] = $candidate;
        if (is_readable($limitPath) === false || is_readable($usagePath) === false) {
            continue;
        }

        $limitRaw = trim((string) file_get_contents($limitPath));
        $usageRaw = trim((string) file_get_contents($usagePath));
        if ($limitRaw === 'max' || ctype_digit($limitRaw) === false || ctype_digit($usageRaw) === false) {
            continue;
        }

        $limitBytes = (int) $limitRaw;
        $usageBytes = (int) $usageRaw;
        $hostBytes = (int) $result['total_mb'] * 1024 * 1024;
        if ($limitBytes <= 0 || ($hostBytes > 0 && $limitBytes >= $hostBytes)) {
            continue;
        }

        $totalMb = max(1, (int) round($limitBytes / 1024 / 1024));
        $usedMb = max(0, min($totalMb, (int) round($usageBytes / 1024 / 1024)));
        $result['total_mb'] = $totalMb;
        $result['used_mb'] = $usedMb;
        $result['available_mb'] = max(0, $totalMb - $usedMb);
        $result['used_percent'] = round(($usedMb / $totalMb) * 100, 2);
        $result['source'] = $source;
        break;
    }

    return $result;
}

/**
 * Space of the file systems holding some paths.
 *
 * @param array<int, string> $paths
 *
 * @return array<int, array<string, mixed>>
 */
function tpGetDiskInfo(array $paths): array
{
    $out = array();
    $seen = array();

    foreach ($paths as $p) {
        $p = trim((string) $p);
        if ($p === '') {
            continue;
        }

        $real = realpath($p);
        if ($real === false) {
            // fallback to root directory of the path
            $real = realpath(dirname($p));
        }
        if ($real === false) {
            $real = '/';
        }

        $stat = @stat($real);
        $filesystemKey = $stat !== false
            ? 'dev:' . (string) $stat['dev']
            : 'path:' . $real;

        if (isset($seen[$filesystemKey]) === true) {
            $index = (int) $seen[$filesystemKey];
            if (in_array($real, $out[$index]['paths'], true) === false) {
                $out[$index]['paths'][] = $real;
            }
            continue;
        }
        $seen[$filesystemKey] = count($out);

        $total = @disk_total_space($real);
        $free = @disk_free_space($real);

        if ($total === false || $free === false || $total <= 0) {
            $out[] = array(
                'path' => $real,
                'paths' => array($real),
                'total_gb' => 0,
                'free_gb' => 0,
                'used_percent' => 0,
            );
            continue;
        }

        $used = $total - $free;
        $usedPercent = round(($used / $total) * 100, 2);

        $out[] = array(
            'path' => $real,
            'paths' => array($real),
            'total_gb' => round($total / 1024 / 1024 / 1024, 2),
            'free_gb' => round($free / 1024 / 1024 / 1024, 2),
            'used_percent' => $usedPercent,
        );
    }

    return $out;
}
