<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/pilot_logic.php';
require_once __DIR__ . '/../../app/sources/pilot_server_logic.php';

/**
 * Pages of the control centre that hold the server: hours of the tasks, checks, way of an email.
 */
final class PilotServerLogicTest extends TestCase
{
    public function testATaskSaysWhomItIsAbout(): void
    {
        $byId = [7 => 'Zoé Martin', 8 => 'Bruno Petit'];
        $byMail = ['zoe@example.org' => ['Zoé Martin'], 'desk@example.org' => ['Zoé Martin', 'Bruno Petit']];
        foreach ([
            '{"accepted":true,"email":"Zoe@example.org","login":"zoe"}' => 'Zoé Martin',
            '{"failed":true,"email":"zoe@example.org","login":""}' => 'Zoé Martin',
            '{"email":"desk@example.org","login":"L&eacute;a"}' => 'Léa',
            '{"email":"out@example.com","login":""}' => 'out@example.com',
            '{"receivers":"zoe@example.org","subject":"x"}' => 'Zoé Martin',
            '{"new_user_id":7,"owner_id":8}' => 'Zoé Martin',
            '{"item_id":7,"author":"8"}' => 'Bruno Petit',
            '{"user_id":99}' => '',
            // An email that waits is sealed
            '{"email_payload_version":1,"ciphertext":"abc"}' => '',
            '{"user_id":["7"]}' => '',
            '' => '', 'null' => '',
        ] as $arguments => $who) {
            self::assertSame($who, pilotJobWho(pilotJobPerson((string) $arguments), $byId, $byMail), (string) $arguments);
        }
    }

    /** @return callable(string, array<string, string|int>=): string */
    private static function say(): callable
    {
        return static fn (string $key, array $marks = []): string => $key . ($marks === [] ? '' : ' ' . implode(' ', $marks));
    }

    /**
     * @param array<string, mixed> $server What differs from a server where all is well
     * @param array<string, mixed> $facts  Same, for the rest
     *
     * @return array<string, array<string, string>> Check => what it says
     */
    private static function checks(array $server = [], array $facts = []): array
    {
        $files = ['has_result' => true, 'stale' => false, 'running' => false, 'status' => 'success', 'counts' => ['modified' => 0, 'missing' => 0, 'unknown' => 0, 'permission_issues' => 0]];

        return array_column(pilotHealthChecks(array_replace_recursive([
            'server' => $server + [
                'keyIsFine' => true, 'innerKey' => '', 'gcm' => true, 'written' => true, 'base' => 'MariaDB', 'size' => '1 MB', 'latency' => '1 ms', 'cronAge' => 30,
                'failed' => 0, 'freeGb' => 50.0, 'disk' => '50 GB', 'live' => 'off', 'liveAddress' => '', 'redis' => 'off', 'redisAddress' => '',
            ],
            'files' => $files, 'items' => ['has_result' => true, 'count' => 0], 'sealed' => 100, 'php' => '8.3', 'version' => '1',
        ], $facts), self::say()), null, 'id');
    }

    public function testTheHourOfEachTaskIsRead(): void
    {
        $plans = pilotPlans([
            'purge_temporary_files_task' => 'monthly;04:30;12', 'clean_orphan_objects_task' => 'sunday;03:00', 'reload_cache_table_task' => 'anything',
            'bck_scheduled_enabled' => '1', 'bck_scheduled_frequency' => 'weekly', 'bck_scheduled_dow' => '3', 'bck_scheduled_time' => '01:15',
        ]);
        self::assertSame(['every' => 'monthly', 'at' => '04:30', 'day' => 12], $plans['temp']);
        self::assertSame(['sunday', '03:00'], [$plans['orphans']['every'], $plans['orphans']['at']]);
        self::assertSame(['off', 'off'], [$plans['cache']['every'], $plans['own']['every']]);
        self::assertSame(['wednesday', '01:15'], [$plans['backup']['every'], $plans['backup']['at']]);
        self::assertSame('off', pilotPlans([])['backup']['every']);
    }

    public function testMovingATaskOnlyWritesWhatChanges(): void
    {
        $plans = pilotPlans(['purge_temporary_files_task' => 'daily;02:00', 'bck_scheduled_enabled' => '1', 'bck_scheduled_frequency' => 'daily', 'bck_scheduled_time' => '02:00']);
        self::assertSame([], pilotPlanSettings($plans, ['temp' => $plans['temp']]));
        self::assertSame(['purge_temporary_files_task' => 'daily;03:00'], pilotPlanSettings($plans, ['temp' => ['at' => '03:00'] + $plans['temp']]));
        self::assertSame(['purge_temporary_files_task' => 'monthly;03:00;31'], pilotPlanSettings($plans, ['temp' => ['every' => 'monthly', 'at' => '03:00', 'day' => 31]]));
        self::assertSame(['purge_temporary_files_task' => ''], pilotPlanSettings($plans, ['temp' => ['every' => 'off', 'at' => '03:00', 'day' => 1]]));
        self::assertSame(['bck_scheduled_enabled' => '0'], pilotPlanSettings($plans, ['backup' => ['every' => 'off', 'at' => '02:00', 'day' => 1]]));
        self::assertSame(
            ['bck_scheduled_enabled' => '1', 'bck_scheduled_frequency' => 'weekly', 'bck_scheduled_time' => '05:00', 'bck_scheduled_dow' => '7'],
            pilotPlanSettings(pilotPlans([]), ['backup' => ['every' => 'sunday', 'at' => '05:00', 'day' => 1]])
        );
    }

    public function testAMovedTaskIsReadBackAsItWasAsked(): void
    {
        foreach (array_keys(PILOT_PLANS) as $id) {
            foreach (array_merge(['daily', 'monthly'], PILOT_WEEK) as $every) {
                $asked = ['every' => $every, 'at' => '05:30', 'day' => $every === 'monthly' ? 31 : 1];
                self::assertSame($asked['every'] . $asked['at'], implode('', array_slice(pilotPlans(pilotPlanSettings(pilotPlans([]), [$id => $asked]) ?? [])[$id], 0, 2)));
            }
        }
    }

    public function testAnHourThatIsNotOfferedIsRefused(): void
    {
        $plan = ['every' => 'daily', 'at' => '03:00', 'day' => 1];
        foreach ([
            'temp', ['other' => $plan], ['temp' => 'daily'], ['temp' => ['at' => '25:00'] + $plan], ['temp' => ['every' => 'yearly'] + $plan], ['temp' => ['every' => 'monthly', 'day' => 32] + $plan],
            ['temp' => ['at' => '03:00;1'] + $plan], ['backup' => ['every' => 'hourly'] + $plan], ['temp' => ['day' => '1'] + $plan],
        ] as $asked) {
            self::assertNull(pilotPlanSettings(pilotPlans([]), $asked), json_encode($asked) ?: '');
        }
    }

    public function testWhatIsLostCountsFromTheHourOfTheBackup(): void
    {
        $hours = [['hour' => 9, 'created' => 5, 'changed' => 5], ['hour' => 10, 'created' => 1, 'changed' => 0], ['hour' => 12, 'created' => 2, 'changed' => 4]];
        self::assertSame(['created' => 3, 'changed' => 4], pilotLostSince($hours, 10 * 3600 + 1800));
        self::assertSame(['created' => 0, 'changed' => 0], pilotLostSince($hours, 13 * 3600));
    }

    public function testAServerWhereAllIsWellHasNothingToRepair(): void
    {
        $checks = self::checks();
        self::assertSame(['good'], array_values(array_unique(array_column($checks, 'state'))));
        self::assertSame([''], array_values(array_unique(array_column($checks, 'told'))));
        self::assertArrayNotHasKey('live', $checks);
    }

    public function testEachFindingHasItsRepair(): void
    {
        self::assertSame(['act', 'crontab'], [self::checks(['cronAge' => null])['cron']['state'], self::checks(['cronAge' => 700])['cron']['fix']]);
        self::assertSame(['watch', 'tasks'], [self::checks(['failed' => 2])['jobs']['state'], self::checks(['failed' => 2])['jobs']['fix']]);
        self::assertSame(['act', 'watch'], [self::checks(['freeGb' => 0.5])['disk']['state'], self::checks(['freeGb' => 3.0])['disk']['state']]);
        self::assertSame(['act', 'items'], [self::checks([], ['items' => ['count' => 1]])['items']['state'], self::checks([], ['items' => ['count' => 1]])['items']['fix']]);
        self::assertSame('act', self::checks([], ['files' => ['counts' => ['missing' => 1]]])['files']['state']);
        self::assertSame('watch', self::checks([], ['files' => ['counts' => ['unknown' => 1]]])['files']['state']);
        self::assertSame('rights', self::checks([], ['files' => ['counts' => ['permission_issues' => 1]]])['rights']['fix']);
        self::assertSame('scan', self::checks([], ['files' => ['stale' => true]])['files']['fix']);
        self::assertSame('wait', self::checks([], ['files' => ['running' => true]])['files']['fix']);
        self::assertSame('act', self::checks(['live' => 'down'])['live']['state']);
    }

    public function testALostKeyOfTheInternalAccountIsNotALostKeyOfTheInstance(): void
    {
        $lost = self::checks(['keyIsFine' => false]);
        self::assertSame('act', $lost['key']['state']);
        self::assertArrayNotHasKey('inner', $lost);
        $inner = self::checks(['keyIsFine' => false, 'innerKey' => 'password_unreadable']);
        self::assertSame(['good', 'act', 'tools'], [$inner['key']['state'], $inner['inner']['state'], $inner['inner']['fix']]);
        self::assertSame('tp_key_status_password_unreadable', $inner['inner']['line']);
    }

    public function testASecretOfTheEmailsNeverLeaves(): void
    {
        $steps = pilotMailFields(['email_auth_pwd' => 'def502', 'email_smtp_auth' => '1', 'email_smtp_server' => 'smtp.example.org'], self::say());
        self::assertStringNotContainsString('def502', json_encode($steps) ?: '');
        $fields = array_column(array_merge(...array_values($steps)), null, 'id');
        self::assertSame(['smtp', 'password', 'smtp.example.org'], [$fields['email_transport']['value'], $fields['email_smtp_auth_mode']['value'], $fields['email_smtp_server']['value']]);
        self::assertSame('google', $fields['email_google_client_id']['for']);
    }

    public function testACopyHasOnlyArrivedWhenItIsOver(): void
    {
        $state = static fn (string $status, array $at = []): string => pilotCopyState(['bck_externalized_last_status' => $status] + $at)['state'];
        self::assertSame('never', $state(''));
        self::assertSame('moving', $state('queued'));
        self::assertSame('moving', $state('running'));
        self::assertSame('fine', $state('completed'));
        self::assertSame('failed', $state('failed', ['bck_externalized_last_run_at' => '20', 'bck_externalized_last_test_at' => '10']));
        // A try of the place says nothing of the copies
        self::assertSame('tried', $state('ok', ['bck_externalized_last_test_at' => '30']));
        self::assertSame('refused', $state('failed', ['bck_externalized_last_run_at' => '20', 'bck_externalized_last_test_at' => '30']));
    }

    public function testThePlaceOfTheCopiesTellsNothingSecret(): void
    {
        self::assertSame(
            ['type' => 'webdav', 'where' => 'cloud.example.org, copies'],
            pilotCopyPlace(['bck_externalized_destination_type' => 'webdav', 'bck_externalized_webdav_url' => 'https://me:secret@cloud.example.org/dav', 'bck_externalized_target_dir' => 'copies'])
        );
        self::assertSame('me@host', pilotCopyPlace(['bck_externalized_destination_type' => 'sftp', 'bck_externalized_sftp_host' => 'host', 'bck_externalized_sftp_username' => 'me'])['where']);
        self::assertSame(['type' => 'local_directory', 'where' => ''], pilotCopyPlace([]));
    }

    public function testEveryNameIsTranslated(): void
    {
        foreach (['english', 'french'] as $language) {
            $texts = include __DIR__ . '/../../app/includes/language/' . $language . '.php';
            $keys = array_merge(
                array_map(static fn (string $id): string => 'pilot_plan_' . $id, array_merge(['off', 'hourly', 'daily', 'monthly'], PILOT_WEEK)),
                array_map(static fn (string $id): string => 'pilot_plan_' . $id . '_short', PILOT_WEEK),
                array_map(static fn (string $id): string => 'pilot_job_' . $id, PILOT_JOBS)
            );
            foreach (array_keys(PILOT_PLANS) as $id) {
                array_push($keys, 'pilot_task_' . $id, 'pilot_task_' . $id . '_what');
            }
            preg_match_all("/\\\$check\(\s*'[a-z]+',\s*'([a-z]+)'/", (string) file_get_contents(__DIR__ . '/../../app/sources/pilot_server_logic.php'), $checks);
            self::assertGreaterThan(12, count(array_unique($checks[1])));
            foreach (array_unique($checks[1]) as $id) {
                array_push($keys, 'pilot_check_' . $id, ...(in_array($id, ['version', 'php', 'base'], true) ? [] : ['pilot_check_' . $id . '_told']));
            }
            foreach (PILOT_MAIL as $fields) {
                foreach ($fields as $field) {
                    array_push($keys, $field['label'], ...array_map(static fn (string $choice): string => 'pilot_choice_' . $choice, is_array($field['kind']) ? $field['kind'] : []));
                }
            }
            self::assertSame([], array_values(array_filter($keys, static fn (string $key): bool => trim((string) ($texts[$key] ?? '')) === '')), $language);
        }
    }

    public function testTheChangesOfPasswordsAreCountedByBarWithTheirFailures(): void
    {
        $rows = [['bar' => '1', 'result' => 'success', 'n' => '4'], ['bar' => '1', 'result' => 'failure', 'n' => '2'], ['bar' => '0', 'result' => 'failure', 'n' => '9']];
        self::assertSame(['bars' => [['n' => 6, 'bad' => 2], ['n' => 0, 'bad' => 0]]], pilotRotationBars($rows, 2));
    }

    public function testAPersonalItemBeingEditedIsNotNamed(): void
    {
        $lease = ['item_id' => '7', 'user_id' => '3', 'seen' => '940', 'label' => 'R&amp;D', 'perso' => '0', 'name' => 'Ana', 'lastname' => 'L&eacute;v&ecirc;que', 'login' => 'ana'];
        $held = pilotHeldItems([$lease, ['perso' => '1', 'name' => '', 'lastname' => ''] + $lease], 1000, self::say());
        self::assertSame(['R&D', 'Ana Lévêque', 7, 3], [$held[0]['name'], $held[0]['who'], $held[0]['id'], $held[0]['user']]);
        self::assertStringStartsWith('pilot_held_personal', $held[1]['name']);
        self::assertStringNotContainsString('R&', $held[1]['name']);
        self::assertSame('ana', $held[1]['who']);
    }
}
