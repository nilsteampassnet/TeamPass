<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use TeampassClasses\Language\Language;

require_once __DIR__ . '/../../app/vendor/sergeytsalkov/meekrodb/db.class.php';
require_once __DIR__ . '/../../app/sources/profile_activity.php';

final class ProfileActivityTest extends TestCase
{
    /** Render a synthetic system row without a session or an installation. */
    private function entry(string $type, string $label, string $detail = '', string $language = 'french'): array
    {
        return profileActivityEntry([
            'event_time' => 1700000000, 'is_item' => 0, 'type' => $type, 'label' => $label, 'field_1' => $detail,
        ], [], new Language($language), 'U');
    }

    public function testOnlyConnectionsAmongAccountEventsHaveAChannelAndPasskeysDoNotExposeCredentialIds(): void
    {
        $web = $this->entry('user_connection', 'connection');
        self::assertSame(['time' => '1700000000', 'text' => 'Connexion', 'item' => '', 'kind' => 'connection', 'channel' => 'web'], $web);
        $logout = $this->entry('user_connection', 'disconnect');
        self::assertSame('Déconnexion', $logout['text']);
        self::assertSame('web', $logout['channel']);
        $passkey = $this->entry('user_connection', 'connection', 'tp_auth=passkey:19');
        self::assertSame('Connexion par clé d’accès', $passkey['text']);
        self::assertSame('passkey', $passkey['kind']);
        self::assertSame('web', $passkey['channel']);
        self::assertSame($web, $this->entry('user_connection', 'connection', 'tp_auth=passkey:abc'));
        $api = $this->entry('user_connection', 'user_connection', 'api | tp_src=api');
        self::assertSame(array_replace($web, ['channel' => 'api']), $api);
        self::assertSame($api, $this->entry('user_connection', 'connection', 'api'));
        self::assertSame($api, $this->entry('api', 'user_connection'));
        self::assertSame('Connection', $this->entry('api', 'user_connection', '', 'english')['text']);
        $revoked = $this->entry('user_mngt', 'at_api_session_revoked', '42');
        self::assertSame('Session API révoquée', $revoked['text']);
        self::assertSame('', $revoked['channel']);
        $mfa = $this->entry('user_connection', 'at_2fa_google_code_send_by_email', 'tp_src=api');
        self::assertSame('Code MFA envoyé par email', $mfa['text']);
        self::assertSame('', $mfa['channel']);
    }

    public function testDayHeadingsUseLocalMidnightAndKeepTheConfiguredFormats(): void
    {
        $zone = date_default_timezone_get();
        try {
            date_default_timezone_set('Europe/Paris');
            $lang = new Language('english');
            $settings = ['date_format' => 'd.m.Y', 'time_format' => 'H:i'];
            $midnight = (int) strtotime('2026-03-29 00:00:00');
            $event = ['is_item' => 0, 'type' => 'user_connection', 'label' => 'connection', 'field_1' => ''];
            $days = profileActivityDays([
                ['event_time' => $midnight + 7200] + $event,
                ['event_time' => $midnight] + $event,
                ['event_time' => $midnight - 1] + $event,
            ], [], $lang, $settings);
            self::assertSame(['2026-03-29', '2026-03-28'], array_column($days, 'day'));
            self::assertSame(['29.03.2026', '28.03.2026'], array_column($days, 'date'));
            self::assertSame(['03:00', '00:00'], array_column($days[0]['entries'], 'time'));
            self::assertSame('23:59', $days[1]['entries'][0]['time']);
            self::assertSame([], profileActivityDays([], [], $lang, $settings));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testKnownEventsUseCompleteKeysAndDoNotIncludeLogPayloads(): void
    {
        foreach ([
            'at_user_email_changed:old@example.invalid' => 'Adresse e-mail de l’utilisateur modifiée',
            'at_user_pwd_changed' => 'Mot de passe de l’utilisateur modifié',
            'at_user_webauthn_added' => 'Clé d’accès de connexion ajoutée',
            'at_device_pairing_completed' => 'Association d’un appareil terminée',
            'at_extension_token_generated' => 'Jeton de l’extension de navigateur généré',
            'at_user_oauth2_roles_synced' => 'Rôles synchronisés avec les groupes OAuth2',
        ] as $label => $expected) {
            self::assertSame($expected, $this->entry('user_mngt', $label, 'private detail')['text']);
        }
        self::assertSame('Private key automatically re-encrypted', $this->entry('user_connection', 'auto_reencryption_success', '', 'english')['text']);
        self::assertSame('activity', $this->entry('user_mngt', 'at_user_email_changed:old_pwd_changed@example.invalid')['kind']);
        self::assertSame('security', $this->entry('user_mngt', 'at_user_initial_pwd_changed')['kind']);
        self::assertSame('alert', $this->entry('security_alert', 'key_integrity_check_failed')['kind']);
        self::assertSame('Échec du contrôle d’intégrité de la clé privée', $this->entry('security_alert', 'key_integrity_check_failed')['text']);
        self::assertSame('Réparation des clés de partage terminée', $this->entry('admin_action', 'restore_missing_sharekeys: details')['text']);
        self::assertSame('Modèle d’e-mail réinitialisé', $this->entry('admin_action', 'at_email_template_reset:send_pw:en')['text']);
        self::assertSame('Autre activité du compte', $this->entry('admin_action', 'at_unknown:private detail')['text']);
        self::assertSame('Autre activité du compte', $this->entry('error', '<error>', 'private detail')['text']);
        self::assertSame('Other account activity', $this->entry('user_mngt', 'at_unknown', '', 'english')['text']);
    }

    public function testControlCentreActionsKeepTheirOwnLabel(): void
    {
        foreach ([
            'admin_action' => ['pilot_applied', 'pilot_undone', 'pilot_watched', 'pilot_names_shown', 'pilot_item_freed',
                'pilot_disconnected', 'pilot_log_written', 'pilot_log_cleaned', 'pilot_search_written', 'pilot_rights_changed'],
            'user_mngt' => ['pilot_roles_changed', 'pilot_card_changed', 'pilot_factor_changed'],
        ] as $type => $labels) {
            foreach ($labels as $label) {
                $text = $this->entry($type, $label, 'private detail', 'english')['text'];
                self::assertNotContains($text, ['', $label, 'Other account activity'], $label);
                self::assertStringNotContainsString('private detail', $text);
            }
        }
        self::assertSame('Change made from the control centre', $this->entry('admin_action', 'pilot_applied', '', 'english')['text']);
        self::assertSame('Other account activity', $this->entry('admin_action', 'pilot_not_in_the_catalog', '', 'english')['text']);
    }

    public function testItemEventsOnlyShowTitlesResolvedForTheCurrentReader(): void
    {
        $row = ['is_item' => 1, 'event_id' => 7, 'event_time' => 1700000000, 'type' => null, 'label' => null, 'field_1' => null];
        $lang = new Language('french');
        foreach ([
            'at_access' => ['request', 'Demande d’accès', 'Access requested'],
            'at_shown' => ['view', 'Élément consulté', 'Item viewed'],
            'at_creation' => ['create', 'Élément créé', 'Item created'],
            'at_modification' => ['edit', 'Élément modifié', 'Item edited'],
        ] as $action => [$kind, $french, $english]) {
            $row['item_action'] = $action;
            $entry = profileActivityEntry($row, [7 => [
                'title' => 'R&amp;D O&#039;Brien &quot;&lt;app&gt;&quot;', 'channel' => 'web',
            ]], $lang, 'U');
            self::assertSame($kind, $entry['kind']);
            self::assertSame($french, $entry['text']);
            self::assertSame('web', $entry['channel']);
            self::assertSame('R&D O\'Brien "<app>"', $entry['item']);
            $hidden = profileActivityEntry($row, [7 => ['title' => '', 'channel' => 'api']], new Language('english'), 'U');
            self::assertSame($english, $hidden['text']);
            self::assertSame('api', $hidden['channel']);
            self::assertSame('', $hidden['item']);
            $missing = profileActivityEntry($row, [8 => ['title' => 'Other', 'channel' => 'web']], $lang, 'U');
            self::assertSame('', $missing['item']);
            self::assertSame('', $missing['channel']);
        }
        self::assertSame([], profileActivityTimeline(0, $lang, []));
    }

    public function testProfileFiltersOnlyOfferKnownLinksAndKeepTheTimelineOpen(): void
    {
        foreach ([null, ['connections'], 'unknown', 'at_password_shown', 1] as $input) {
            self::assertSame('all', profileActivityFilter($input));
        }
        foreach (['english', 'french'] as $locale) {
            $lang = new Language($locale);
            foreach (['all', 'connections', 'views', 'edits'] as $filter) {
                $links = profileActivityLinks(profileActivityFilter($filter), $lang);
                self::assertCount(4, $links);
                self::assertSame($locale === 'french' ? 'Créations et modifications' : 'Item creations and edits', $links[3]['label']);
                self::assertSame(1, count(array_filter(array_column($links, 'active'))));
                foreach ($links as $link) {
                    parse_str((string) parse_url($link['href'], PHP_URL_QUERY), $query);
                    self::assertSame('profile', $query['page']);
                    self::assertSame('timeline', $query['tab']);
                    self::assertSame($filter === ($query['activity'] ?? 'all'), $link['active']);
                    self::assertNotContains($link['label'], ['', ...array_values(PROFILE_ACTIVITY_FILTERS)]);
                }
            }
        }
    }

    #[RequiresPhpExtension('sqlite3')]
    public function testJournalScopeTieBreaksAndLimitWithRealPlaceholders(): void
    {
        $db = new SQLite3(':memory:');
        $db->enableExceptions(true);
        $parser = new class extends MeekroDB {
            /** Use the real MeekroDB parser with SQLite string quoting. */
            public function escape($value)
            {
                return "'" . SQLite3::escapeString((string) $value) . "'";
            }
        };
        $db->exec("CREATE TABLE sys (id INTEGER PRIMARY KEY, date TEXT, type TEXT, label TEXT, field_1 TEXT, qui TEXT);
            CREATE TABLE actions (increment_id INTEGER PRIMARY KEY, date TEXT, action TEXT, id_user INTEGER, id_item INTEGER, raison TEXT);
            CREATE TABLE entries (id INTEGER PRIMARY KEY, created_at TEXT);
            INSERT INTO sys VALUES
                (1, '999999999', 'user_connection', 'connection', '', '42'),
                (2, '1700000000', 'user_mngt', 'at_api_session_revoked', '1', '42'),
                (3, '1700000000', 'user_mngt', 'at_api_session_revoked', '2', '42'),
                (4, '1700000001', 'user_connection', 'connection', '', '43'),
                (5, '1700000002', 'failed_auth', 'bad', '', '42'),
                (6, '1700000003', 'error', 'error', '', '42.0.0.1');
            INSERT INTO entries VALUES (7, '1700000000'), (9, '1900000001');
            INSERT INTO actions (increment_id, date, action, id_user, id_item) VALUES
                (1, '1700000000', 'at_access', 42, 7),
                (2, '1700000004', 'at_access', 43, 7),
                (3, '1700000005', 'at_shown', 42, 7),
                (4, '1700000006', 'at_access', 42, 8),
                (5, '1700000005', 'at_modification', 42, 7),
                (6, '1700000007', 'at_password_shown', 42, 7),
                (7, '1700000008', 'at_modification', 43, 7),
                (8, '1700000009', 'at_shown', 43, 7)");
        $tables = ['log_system' => 'sys', 'log_items' => 'actions', 'items' => 'entries'];
        [$sql, $args] = profileActivityQuery(42, $tables);
        $query = $parser->parse($sql, ...$args);
        self::assertStringContainsString("qui = '42'", $query);
        $result = $db->query($query);
        $ids = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $ids[] = [$row['is_item'], $row['event_id']];
        }
        self::assertSame([[1, 5], [1, 3], [1, 1], [0, 3], [0, 2], [0, 1]], $ids);
        for ($i = 1; $i <= 41; ++$i) {
            $db->exec("INSERT INTO sys (date, type, label, qui) VALUES ('1800000000', 'user_connection', 'connection', '42')");
        }
        $summary = $db->querySingle("SELECT COUNT(*), MAX(event_id), MIN(event_id) FROM ($query)", true);
        self::assertSame([40, 47, 8], array_values($summary));
        $db->exec("INSERT INTO sys VALUES
            (48, '1800000001', 'user_connection', 'disconnect', '', '42'),
            (49, '1800000002', 'api', 'user_connection', '', '42'),
            (50, '1800000003', 'user_connection', 'user_connection', 'api', '42'),
            (51, '1800000004', 'user_connection', 'at_2fa_google_code_send_by_email', '', '42'),
            (52, '1800000005', 'user_connection', 'connection', '', '43')");
        for ($i = 9; $i <= 50; ++$i) {
            $db->exec("INSERT INTO actions VALUES ($i, '1900000000', 'at_shown', 42, 7, '')");
        }
        // Opening the newly created item must not push an older view out of the first 40.
        $db->exec("INSERT INTO actions VALUES
            (51, '1900000001', 'at_creation', 42, 9, ''),
            (52, '1900000002', 'at_shown', 42, 9, ''),
            (53, '1900000003', 'at_creation', 43, 7, 'tp_src=api')");
        foreach ([
            'all' => [51, ...range(50, 12)],
            'views' => range(50, 11),
            'edits' => [51, 5],
            'connections' => range(50, 11),
        ] as $filter => $expected) {
            [$sql, $args] = profileActivityQuery(42, $tables, $filter);
            $result = $db->query($parser->parse($sql, ...$args));
            $ids = [];
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                self::assertSame($filter === 'connections' ? 0 : 1, $row['is_item']);
                $ids[] = $row['event_id'];
            }
            self::assertSame($expected, $ids, $filter);
        }
        $db->close();
    }
}
