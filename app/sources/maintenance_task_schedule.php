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
 * @file      maintenance_task_schedule.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Schedule of the maintenance tasks, stored as "frequency;HH:MM" or "monthly;HH:MM;day".
 *
 * The scheduler library appends some of its job options to a shell command without
 * escaping them. A stored value must therefore never name the method to call: it is
 * parsed here, and only the frequencies offered by the Tasks page are accepted.
 */

/**
 * Settings holding the schedule of a maintenance task.
 *
 * @return list<string>
 */
function maintenanceTaskSettingNames(): array
{
    return [
        'users_personal_folder_task',
        'clean_orphan_objects_task',
        'purge_temporary_files_task',
        'reload_cache_table_task',
    ];
}

/**
 * Parse a stored or submitted schedule.
 *
 * @param mixed $value Setting value
 *
 * @return array{frequency: string, hour: int, minute: int, day: int}|null Null when it is not a valid schedule
 */
function maintenanceTaskParseSchedule(mixed $value): ?array
{
    if (is_string($value) === false
        || preg_match(
            '/^(?:(hourly|daily|monday|tuesday|wednesday|thursday|friday|saturday|sunday);([01][0-9]|2[0-3]):([0-5][0-9])'
            . '|(monthly);([01][0-9]|2[0-3]):([0-5][0-9]);(0?[1-9]|[12][0-9]|3[01]))$/D',
            $value,
            $matches
        ) !== 1
    ) {
        return null;
    }

    if (($matches[4] ?? '') === 'monthly') {
        return [
            'frequency' => 'monthly',
            'hour' => (int) $matches[5],
            'minute' => (int) $matches[6],
            'day' => (int) $matches[7],
        ];
    }

    return [
        'frequency' => $matches[1],
        'hour' => (int) $matches[2],
        'minute' => (int) $matches[3],
        'day' => 1,
    ];
}

/**
 * Tell whether a submitted schedule can be saved. An empty value disables the task.
 *
 * @param mixed $value Submitted value
 *
 * @return bool
 */
function maintenanceTaskScheduleIsAcceptable(mixed $value): bool
{
    return $value === '' || maintenanceTaskParseSchedule($value) !== null;
}

/**
 * Set the execution time of a job from a parsed schedule.
 *
 * @param \GO\Job $job Queued job
 * @param array{frequency: string, hour: int, minute: int, day: int} $schedule Result of maintenanceTaskParseSchedule()
 *
 * @return void
 */
function maintenanceTaskApplySchedule(\GO\Job $job, array $schedule): void
{
    $hour = $schedule['hour'];
    $minute = $schedule['minute'];

    match ($schedule['frequency']) {
        'hourly' => $job->hourly($minute),
        'daily' => $job->daily($hour, $minute),
        'monthly' => $job->monthly('*', $schedule['day'], $hour, $minute),
        'monday' => $job->monday($hour, $minute),
        'tuesday' => $job->tuesday($hour, $minute),
        'wednesday' => $job->wednesday($hour, $minute),
        'thursday' => $job->thursday($hour, $minute),
        'friday' => $job->friday($hour, $minute),
        'saturday' => $job->saturday($hour, $minute),
        'sunday' => $job->sunday($hour, $minute),
        default => throw new InvalidArgumentException('Unknown schedule frequency.'),
    };
}
