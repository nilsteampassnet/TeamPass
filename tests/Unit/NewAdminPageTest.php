<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/ui_v2_logic.php';
require_once __DIR__ . '/../../app/sources/install_security_logic.php';
require_once __DIR__ . '/../../app/sources/pilot_logic.php';
require_once __DIR__ . '/../../app/sources/pilot_pages_logic.php';
require_once __DIR__ . '/../../app/sources/secret_settings_logic.php';

/**
 * Control centre of the administrators: when it is served, what guards it, and the texts it uses.
 */
final class NewAdminPageTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';
    private const SERVER = ['app/sources/pilot_logic.php', 'app/sources/pilot_views_logic.php', 'app/sources/pilot_gauges_logic.php', 'app/sources/pilot.functions.php', 'app/sources/pilot.queries.php', 'app/sources/pilot_pages_logic.php', 'app/sources/pilot_pages.functions.php', 'app/sources/pilot_doors.functions.php', 'app/sources/pilot_server_logic.php', 'app/sources/pilot_server.functions.php', 'app/sources/pilot_keys.functions.php', 'app/sources/pilot_proof_logic.php', 'app/sources/pilot_proof.functions.php', 'app/sources/pilot_usage_logic.php', 'app/sources/pilot_usage.functions.php', 'app/sources/pilot_shape_logic.php', 'app/sources/pilot_shape.functions.php', 'app/sources/pilot_people_logic.php', 'app/sources/pilot_people.functions.php', 'app/sources/pilot_find.functions.php', 'app/sources/crew.queries.php'];

    private static function source(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }

    private static function sources(string ...$patterns): string
    {
        $files = [];
        foreach ($patterns as $pattern) {
            $files = array_merge($files, glob(self::ROOT . '/frontend/src/' . $pattern) ?: []);
        }
        // The set-up of the browser extension is not offered here
        $files = array_filter($files, static fn (string $file): bool => basename($file) !== 'extension.js');
        return implode("\n", array_map('file_get_contents', $files));
    }

    private static function server(): string
    {
        return implode("\n", array_map(self::source(...), self::SERVER));
    }

    public function testThePageFollowsTheOffer(): void
    {
        $dist = self::ROOT . '/public/dist';
        self::assertTrue(uiV2PageIsEnabled('admin', true, $dist));
        self::assertFalse(uiV2PageIsEnabled('admin', false, $dist));
    }

    public function testTheTablesComeWithTheInstallationAndTheUpgrade(): void
    {
        // A restored backup is complete when it holds a table for each of these steps: they have its name
        foreach (['settings_journal', 'pilot_state'] as $table) {
            self::assertStringContainsString("action: '" . $table . "'", self::source('public/install/install-steps/install.js'));
            self::assertStringContainsString('private function ' . $table . '()', self::source('public/install/install-steps/run.step5.php'));
            self::assertContains($table, installAllowedActions('step5'));
        }
        foreach (['public/install/install-steps/run.step5.php', 'public/install/upgrade_run_3.2.5.php'] as $script) {
            self::assertStringContainsString('pilotSchemaSql(', self::source($script));
        }
        self::assertStringContainsString("require_once TEAMPASS_ROOT . '/app/sources/pilot.queries.php'", str_replace('"', "'", self::source('public/sources/pilot.queries.php')));
    }

    /**
     * The page is served before any output of index.php, to administrators only, and the classic page
     * stays until the tables exist.
     */
    public function testIndexDecidesAndThePageChecksTheAccess(): void
    {
        $index = self::source('public/index.php');
        $hook = (int) strpos($index, "'/core/admin_v2.php'");
        self::assertGreaterThan(0, $hook);
        self::assertLessThan(strpos($index, '<!DOCTYPE'), $hook);
        self::assertStringContainsString('&& pilotIsInstalled() === true', $index);

        foreach (['app/core/admin_v2.php', 'app/sources/pilot.queries.php'] as $file) {
            $guard = self::source($file);
            self::assertStringContainsString("userAccessPage('admin') === false", $guard, $file);
            self::assertStringContainsString('checkSession() === false', $guard, $file);
            self::assertStringContainsString("(int) \$session->get('user-admin') !== 1", $guard, $file);
        }
        foreach (['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'] as $flag) {
            self::assertStringContainsString($flag, self::source('app/core/admin_v2.php'));
        }
        $handler = self::source('app/sources/pilot.queries.php');
        self::assertLessThan(strpos($handler, 'switch ('), strpos($handler, "hash_equals((string) \$session->get('key')"));
        self::assertLessThan(strpos($handler, 'switch ('), strpos($handler, "'pilot_names_shown'"));
    }

    /**
     * MySQL refuses an unsigned subtraction with a negative result: a task can start before its own creation
     * time, by a second or two.
     */
    public function testNoUnsignedValueIsSubtracted(): void
    {
        self::assertDoesNotMatchRegularExpression('/AS UNSIGNED\)\s*-/', self::source('app/sources/pilot.functions.php'));
    }

    public function testNoSecretIsWrittenInTheJournal(): void
    {
        $functions = self::source('app/sources/pilot.functions.php');
        self::assertStringContainsString('array_merge(tpSecretSettingNames(), PILOT_KEPT_OUT)', $functions);
        preg_match('/const PILOT_KEPT_OUT = \[(.+?)\];/', $functions, $kept);
        foreach (['bck_script_passkey', 'browser_extension_key', 'duo_ikey', 'duo_skey'] as $secret) {
            self::assertStringContainsString("'" . $secret . "'", $kept[1] ?? '');
            self::assertNotContains($secret, PILOT_SETTINGS);
        }
        self::assertStringContainsString("in_array(\$field, PILOT_SETTINGS, true) === false", $functions);
        foreach (PILOT_FIELDS as $parts) {
            foreach (array_merge(...array_map('array_values', array_values($parts))) as $fields) {
                foreach ($fields as $setting => $field) {
                    // A secret goes its own way, encrypted, and only its name is told
                    self::assertSame($field['kind'] === 'secret', in_array($setting, tpSecretSettingNames(), true), $setting);
                    self::assertSame($field['kind'] !== 'secret', in_array($setting, PILOT_SETTINGS, true), $setting);
                }
            }
        }
    }

    /** What the former pages of the sign-in, the directories, the emails and the Linux accounts set is set here too. */
    public function testNothingIsLeftOnTheFormerPagesThatAreNoLongerLinked(): void
    {
        require_once __DIR__ . '/../../app/sources/pilot_server_logic.php';
        $held = array_merge(PILOT_SETTINGS, tpSecretSettingNames());
        foreach (PILOT_MAIL as $fields) {
            $held = array_merge($held, array_keys($fields));
        }
        // Widgets of the pages that are not settings
        // The key of the server has its own request: it is made once, and never goes to the journal
        $others = ['browser_extension_key', 'passwordHelpBlock', 'oauth2_callback_url', 'email_test_dest'];
        foreach (['2fa', 'ldap', 'oauth', 'emails', 'emails_transport_form', 'admin_lapr', 'api'] as $page) {
            preg_match_all('/\bid=[\'"]([a-z][a-z0-9]*(?:_[a-zA-Z0-9]+)+)[\'"]|laprAdminToggle\(\'([a-z_]+)\'/', self::source('app/pages/' . $page . '.php'), $ids);
            $ids = array_filter(array_merge($ids[1], $ids[2]), static fn (string $id): bool => $id !== '' && str_ends_with($id, '_input') === false);
            self::assertNotSame([], $ids, $page);
            self::assertSame([], array_values(array_diff($ids, $held, $others)), $page);
        }
    }

    public function testTheCodeOfTheTrialCanBeDrawn(): void
    {
        self::assertStringContainsString('<QrCode', self::sources('admin/*'));
        // Without this script, QrCode.vue writes the link in place of the code
        self::assertStringContainsString("'plugins/qrcodejs/qrcode.min.js'", self::source('app/core/admin_v2.php'));
    }

    public function testEveryTextOfThePageIsPassedToItAndTranslated(): void
    {
        preg_match_all('/\b(?:texts|t)\.([a-z][a-z0-9_]+)\b/', self::sources('admin/*', 'frame/*', 'shared/*'), $used);
        $used = array_unique($used[1]);
        self::assertGreaterThan(20, count($used));
        preg_match('/foreach \(\[(.+?)\] as \$adminV2Key\)/s', self::source('app/core/admin_v2.php'), $list);
        preg_match_all("/'([a-z0-9_]+)'/", $list[1], $passed);
        // The keys the page completes with an id
        foreach (['topic' => PILOT_STARTS, 'state' => ['good', 'watch', 'act'], 'way' => ['better', 'worse', 'flat'], 'kept' => ['log', 'daily', 'now']] as $stem => $ids) {
            array_push($used, ...array_map(static fn (string $id): string => 'pilot_' . $stem . '_' . $id, $ids));
        }
        self::assertSame([], array_values(array_diff($used, $passed[1])), 'used by the page but not passed to it');

        // The keys written whole by the server: a stem ends with _ or is completed by pilotCount()
        preg_match_all("/'(pilot_[a-z0-9_]*[a-z0-9])'(?! \.)/", self::server(), $server);
        $keys = array_unique(array_merge($passed[1], $server[1], []));
        foreach (['english', 'french'] as $language) {
            $texts = include self::ROOT . '/app/includes/language/' . $language . '.php';
            $has = static fn (string $key): bool => trim((string) ($texts[$key] ?? '')) !== '';
            $missing = array_filter($keys, static fn (string $key): bool => $has($key) === false && ($has($key . '_one') && $has($key . '_many')) === false);
            // Types of requests and names of log entries, not texts
            $missing = array_diff($missing, ['pilot_devices', 'pilot_device_remove', 'pilot_server_key', 'pilot_get', 'pilot_start', 'pilot_later_forget', 'pilot_settle', 'pilot_bench', 'pilot_state', 'pilot_view', 'pilot_find', 'pilot_account', 'pilot_access', 'pilot_known', 'pilot_leaver', 'pilot_rights', 'pilot_sentences', 'pilot_fields', 'pilot_address', 'pilot_free', 'pilot_group', 'pilot_try', 'pilot_plan', 'pilot_leave', 'pilot_free_item', 'pilot_keys_task', 'pilot_log', 'pilot_log_clean', 'pilot_usage', 'pilot_rotations', 'pilot_search', 'pilot_search_keep', 'pilot_shape', 'pilot_image', 'pilot_directories']);
            self::assertSame([], array_values($missing), $language);
        }
    }

    /**
     * The texts whose key is made from an id: every decision, part of the instance and detail has its own.
     */
    public function testEveryDecisionAndEveryPartHasItsTexts(): void
    {
        preg_match_all("/\\\$add\('([a-z]+)'/", self::source('app/sources/pilot_logic.php'), $decisions);
        preg_match_all("/\\\$add\('([a-z]+)'/", self::source('app/sources/pilot_views_logic.php'), $organs);
        preg_match_all("/(?<!_)\\\$row\('([a-zA-Z]+)'|\\\$detail\('([a-z]+)'/", self::source('app/sources/pilot_views_logic.php'), $rows);
        self::assertGreaterThan(15, count($decisions[1]));
        self::assertGreaterThan(8, count($organs[1]));
        preg_match_all("/\\\$add\('([a-z]+)'/", self::source('app/sources/pilot_gauges_logic.php'), $gauges);
        self::assertCount(16, array_unique($gauges[1]));
        self::assertEqualsCanonicalizing(PILOT_ORDER, array_merge(array_unique($decisions[1]), ['watch']));
        foreach (['english', 'french'] as $language) {
            $texts = include self::ROOT . '/app/includes/language/' . $language . '.php';
            $keys = [];
            foreach (array_unique($decisions[1]) as $id) {
                array_push($keys, 'pilot_' . $id . '_source', 'pilot_brief_' . $id);
            }
            foreach (array_unique($gauges[1]) as $id) {
                array_push($keys, 'pilot_gauge_' . $id, 'pilot_gauge_' . $id . '_short', 'pilot_gauge_' . $id . '_goal', 'pilot_gauge_' . $id . '_what');
            }
            foreach (array_unique($organs[1]) as $id) {
                array_push($keys, 'pilot_organ_' . $id, 'pilot_fall_' . $id, 'pilot_hold_' . $id);
            }
            foreach (array_unique(array_filter($rows[1])) as $id) {
                $keys[] = 'pilot_row_' . $id;
            }
            foreach (array_unique(array_filter($rows[2])) as $id) {
                $keys[] = 'pilot_detail_' . $id;
            }
            self::assertSame([], array_values(array_filter($keys, static fn (string $key): bool => trim((string) ($texts[$key] ?? '')) === '')), $language);
        }
    }

    public function testTheSameMarksAreInBothLanguages(): void
    {
        $english = include self::ROOT . '/app/includes/language/english.php';
        $french = include self::ROOT . '/app/includes/language/french.php';
        $marks = static function (string $text): array {
            preg_match_all('/#[a-z]+#|\]\(!?[a-z]+\)/', $text, $found);
            $found = array_unique($found[0]);
            sort($found);
            return $found;
        };
        foreach ($english as $key => $text) {
            if (str_starts_with((string) $key, 'pilot_')) {
                self::assertSame($marks((string) $text), $marks((string) ($french[$key] ?? '')), (string) $key);
            }
        }
    }

    public function testTheBuildIsSelfContainedAndNoMarkupIsInjected(): void
    {
        $sources = self::sources('admin/*', 'frame/*', 'shared/*');
        $script = self::source('public/dist/admin.js');
        preg_match_all('/\bi-lucide-([a-z0-9-]+)/', $sources, $icons);
        self::assertGreaterThan(5, count(array_unique($icons[1])));
        foreach (array_unique($icons[1]) as $icon) {
            self::assertTrue(str_contains($script, '"' . $icon . '":{"width"'), $icon . ' is not in the build');
        }
        // The icons chosen by the server are not in these sources by themselves: icons.js lists them
        preg_match_all("/\\\$add\('[a-z]+', '([a-z-]+)'/", self::server(), $named);
        self::assertGreaterThan(15, count($named[1]));
        self::assertSame([], array_values(array_diff(array_unique($named[1]), $icons[1])), 'missing from frontend/src/admin/icons.js');

        self::assertSame(0, preg_match('/\bimport\s*\(\s*["\'`]|\bfrom\s*["\'`]\.\//', $script), 'admin.js loads a chunk');
        self::assertDoesNotMatchRegularExpression('/url\(\s*["\']?(?:https?:)?\/\/|@import/i', self::source('public/dist/admin.css'));
        self::assertDoesNotMatchRegularExpression('/v-html|innerHTML|insertAdjacentHTML/', $sources);
    }
}
