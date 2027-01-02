<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use TeampassClasses\Language\Language;

require_once __DIR__ . '/../../app/sources/ui_v2_frame.php';

/**
 * Bar, panorama and appearance shared by the signed-in pages of the new interface.
 */
defined('TP_VERSION') || define('TP_VERSION', '3.2.5');
defined('TP_VERSION_MINOR') || define('TP_VERSION_MINOR', '0');

final class NewFrameTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';
    private const PAGES = ['items', 'profile', 'search', 'favourites', 'kb', 'dashboard', 'renewal', 'export', 'import'];

    private static function source(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }

    private static function sources(string $pattern): string
    {
        return implode("\n", array_map('file_get_contents', glob(self::ROOT . '/frontend/src/' . $pattern) ?: []));
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $user
     *
     * @return array<string, mixed>
     */
    private function frame(array $settings = [], array $user = []): array
    {
        $session = new Session(new MockArraySessionStorage());
        foreach ($user as $name => $value) {
            $session->set('user-' . $name, $value);
        }
        $lang = $this->createMock(Language::class);
        $lang->method('get')->willReturnArgument(0);

        return uiV2Frame($settings, $session, $lang);
    }

    /**
     * @param array<string, mixed> $frame
     *
     * @return list<string>
     */
    private static function pages(array $frame): array
    {
        return array_column(array_merge(...$frame['menu']), 'page');
    }

    public function testOnlyThePagesOfTheUserAreOffered(): void
    {
        $user = $this->frame();
        self::assertSame(['items', 'search', 'utilities.renewal'], self::pages($user));
        self::assertSame(['page' => 'items', 'label' => 'frame_passwords'], $user['menu'][0][0]);

        $settings = ['lapr_enabled' => '1'];
        self::assertNotContains('users', self::pages($this->frame($settings)));
        $manager = self::pages($this->frame($settings, ['manager' => 1]));
        foreach (['users', 'utilities.logs'] as $page) {
            self::assertContains($page, $manager);
        }
        self::assertNotContains('lapr_endpoints', $manager);
        self::assertContains('lapr_endpoints', self::pages($this->frame($settings, ['can_manage_lapr' => 1])));
        self::assertContains('users', self::pages($this->frame([], ['can_manage_all_users' => 1])));
        // No access to the items, nor to the pages built on them
        self::assertNull($this->frame($settings, ['admin' => 1])['menu']);
    }

    public function testTheActionsFollowTheSettingsAndTheAccount(): void
    {
        $settings = ['otv_is_enabled' => '1', 'secure_send_allow_notes' => '1'];
        $offered = static fn (array $frame): array => [$frame['settings']['newItem'], $frame['settings']['sendSecret']];
        self::assertSame([true, true], $offered($this->frame($settings)));
        self::assertSame([false, true], $offered($this->frame($settings, ['read_only' => 1])));
        self::assertSame([true, false], $offered($this->frame(['otv_is_enabled' => '0'] + $settings)));
        // The classic passwords page does not open on an action
        self::assertSame([false, false], $offered($this->frame(['ui_v2' => '0'] + $settings)));

        // The palette follows the switch of the classic one
        $palette = fn (array $settings, array $user = []): bool => $this->frame($settings, $user)['settings']['palette'];
        self::assertSame([false, true, false], [
            $palette([]), $palette(['command_palette_enabled' => '1']), $palette(['command_palette_enabled' => '1'], ['admin' => 1]),
        ]);

        $length = fn (array $settings): int => $this->frame($settings)['settings']['passwordLength'];
        self::assertSame([14, 8, 20, 10], [
            $length([]), $length(['pwd_default_length' => '4']),
            $length(['pwd_default_length' => '20', 'pwd_maximum_length' => '40']),
            $length(['pwd_default_length' => '20', 'pwd_maximum_length' => '10']),
        ]);
    }

    /**
     * Same conditions as app/core/onboarding.js.php: no step leads to something the user cannot use.
     */
    public function testTheSetupGuideOnlyHoldsWhatTheUserCanDo(): void
    {
        $all = ['otv_is_enabled' => '1', 'allow_import' => '1', 'api' => '1', 'extension_token_all_auth_types' => '1'];
        $steps = fn (array $settings, array $user = []): ?array => $this->frame($settings, $user)['guide']['steps'] ?? null;
        self::assertSame(['item'], $steps([]));
        self::assertSame(['folder', 'item', 'send', 'import', 'extension'], $steps($all, ['manager' => 1]));
        self::assertSame(['folder', 'item'], $steps([], ['can_manage_all_users' => 1]));
        self::assertSame(['send', 'import', 'extension'], $steps($all, ['read_only' => 1]));
        // The server would refuse the set-up
        self::assertSame(['item'], $steps(['api' => '1']));
        self::assertNull($steps([], ['read_only' => 1]));
        self::assertNull($steps($all, ['admin' => 1]));

        $first = fn (array $user): bool => $this->frame([], $user)['guide']['first'];
        self::assertSame([true, false, false], [
            $first(['first_connection' => true]),
            $first(['first_connection' => true, 'onboarding_completed' => 1]),
            $first(['first_connection' => false]),
        ]);
    }

    public function testEveryTextIsPassedAndTranslated(): void
    {
        $sources = self::sources('frame/*');
        preg_match_all('/\b(?:words|w)\.([a-z][a-z0-9_]+)\b/', $sources, $used);
        // Named after the choices themselves
        $theme = self::source('frontend/src/shared/theme.js');
        foreach (['color' => 'COLORS', 'neutral' => 'NEUTRALS'] as $kind => $list) {
            self::assertStringContainsString("w['theme_{$kind}_' + value]", $sources);
            preg_match('/const ' . $list . ' = \[(.+?)\]/s', $theme, $values);
            preg_match_all("/'([a-z]+)'/", $values[1], $values);
            $used[1] = array_merge($used[1], array_map(static fn (string $value): string => "theme_{$kind}_{$value}", $values[1]));
        }
        self::assertEqualsCanonicalizing(array_values(array_unique($used[1])), UI_V2_FRAME_TEXTS);

        $english = include self::ROOT . '/app/includes/language/english.php';
        $french = include self::ROOT . '/app/includes/language/french.php';
        foreach (UI_V2_FRAME_TEXTS as $key) {
            self::assertNotSame('', trim((string) ($english[$key] ?? '')), $key . ' (english)');
            self::assertNotSame('', trim((string) ($french[$key] ?? '')), $key . ' (french)');
            preg_match_all('/#[a-z]+#/', (string) $english[$key], $tokens);
            preg_match_all('/#[a-z]+#/', (string) $french[$key], $translated);
            self::assertEqualsCanonicalizing($tokens[0], $translated[0], $key);
        }
    }

    /**
     * The form is outside TeamPass: an administrator can close the way to it.
     */
    public function testTheOpinionsAreOnUntilAnAdministratorTurnsThemOff(): void
    {
        $form = $this->frame()['feedback'];
        self::assertSame(['entries', 'url', 'version'], array_keys(array_replace(['entries' => 0, 'url' => 0, 'version' => 0], $form)));
        self::assertStringStartsWith('https://docs.google.com/forms/d/e/', $form['url']);
        self::assertSame(TP_VERSION . '.' . TP_VERSION_MINOR, $form['version']);
        self::assertSame(['page', 'opinion', 'version'], array_keys($form['entries']));
        self::assertCount(3, array_unique(array_filter($form['entries'], 'ctype_digit')));
        self::assertNull($this->frame(['ui_v2_feedback' => '0'])['feedback']);

        self::assertStringContainsString("array('admin', 'ui_v2_feedback', '1'),", self::source('public/install/install-steps/run.step5.php'));
        self::assertStringContainsString("('admin', 'ui_v2_feedback', '1')", self::source('public/install/upgrade_run_3.2.5.php'));
        self::assertStringContainsString('rel="noopener noreferrer"', self::source('frontend/src/frame/FeedbackChoices.vue'));
    }

    /**
     * A row left open puts the next tabs of the settings inside the one before.
     */
    public function testTheSettingsOfTheNewPagesAreWellClosed(): void
    {
        $options = self::source('app/pages/options.php');
        self::assertStringContainsString("id='ui_v2_feedback'", $options);
        self::assertSame(substr_count($options, '<div'), substr_count($options, '</div>'));
    }

    /**
     * Each page keeps its own bar out: a page added later without the shared one has no way to the others.
     */
    public function testEveryPageHasTheBarAndWhatItNeeds(): void
    {
        preg_match_all('/\bi-lucide-([a-z0-9-]+)/', self::sources('frame/*'), $icons);
        self::assertGreaterThan(30, count(array_unique($icons[1])));
        foreach (self::PAGES as $page) {
            $app = self::source('frontend/src/' . $page . '/App.vue');
            self::assertMatchesRegularExpression('/<(?:AppBar|PageShell)\b/', $app, $page);
            self::assertStringNotContainsString('<header', $app, $page);

            $server = self::source('app/core/' . $page . '_v2.php');
            self::assertStringContainsString("'frame' => uiV2Frame(\$SETTINGS, \$session, \$lang),", $server, $page);
            self::assertStringContainsString("'assets/js/secure-clipboard-cleaner.js'", $server, $page);

            $script = self::source('public/dist/' . $page . '.js');
            foreach (array_unique($icons[1]) as $icon) {
                self::assertTrue(str_contains($script, '"' . $icon . '":{"width"'), $icon . ' is not in ' . $page . '.js');
            }
        }
        self::assertDoesNotMatchRegularExpression('/v-html|innerHTML|insertAdjacentHTML/', self::sources('frame/*'));
    }

    /**
     * The shortcuts are the same on every page: none answers them by itself.
     */
    public function testTheShortcutsBelongToTheBar(): void
    {
        foreach (self::PAGES as $page) {
            self::assertDoesNotMatchRegularExpression('/(?:ctrlKey|metaKey)[^\n]*===? \'[fk]\'|Ctrl K/', self::sources($page . '/*'), $page);
        }
        self::assertStringContainsString('<ShortcutsCard', self::source('frontend/src/profile/App.vue'));
    }

    public function testEveryColourIsInTheStyleSheets(): void
    {
        $theme = self::source('frontend/src/shared/theme.js');
        preg_match('/const COLORS = \[(.+?)\]/s', $theme, $colors);
        preg_match('/const NEUTRALS = \[(.+?)\]/s', $theme, $neutrals);
        preg_match_all("/'([a-z]+)'/", $colors[1] . $neutrals[1], $names);
        self::assertCount(28, $names[1]);
        foreach (array_merge(['login'], self::PAGES) as $page) {
            $sheet = self::source('public/dist/' . $page . '.css');
            foreach (array_diff($names[1], ['black']) as $name) {
                foreach ([400, 700, 900] as $shade) {
                    self::assertStringContainsString('--color-' . ($name === 'neutral' ? 'old-neutral' : $name) . '-' . $shade . ':', $sheet, $page);
                }
            }
        }
    }

    /**
     * The colours of the chosen look, before the application of the page starts.
     */
    public function testEveryPageIsOutlinedUntilItStarts(): void
    {
        // The script is a file: the Content-Security-Policy of these pages refuses inline scripts
        $boot = self::source('frontend/static/boot.js');
        self::assertSame($boot, self::source('public/dist/boot.js'));
        self::assertStringContainsString("localStorage.getItem('tpTheme')", $boot);
        self::assertStringContainsString("const SAVED = 'tpTheme'", self::source('frontend/src/shared/theme.js'));
        // What the browser kept only ever names a colour
        self::assertStringContainsString('/^[a-z]+$/.test(value)', $boot);
        self::assertStringContainsString('class="tp-boot" aria-hidden="true"', uiV2Boot());
        self::assertStringNotContainsString('<script', uiV2Boot());
        self::assertStringNotContainsString('style=', uiV2Boot());
        foreach (self::PAGES as $page) {
            self::assertStringContainsString('<div id="app" class="isolate"><?php echo uiV2Boot(); ?></div>', self::source('app/core/' . $page . '_v2.php'), $page);
            $sheet = self::source('public/dist/' . $page . '.css');
            self::assertStringContainsString('.tp-boot', $sheet, $page);
            self::assertStringContainsString('.tp-late', $sheet, $page);
        }
    }

    /**
     * A text alone while waiting makes the page jump when the answer comes.
     */
    public function testWhatIsAwaitedIsOutlined(): void
    {
        foreach (glob(self::ROOT . '/frontend/src/*/*.vue') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression('/<p v-(?:else-)?if="[^"]*"[^>]*>\{\{ (?:t|w|texts)\.loading \}\}/', $source, basename($file));
            if (str_contains($source, '<LoadingBones')) {
                self::assertStringContainsString("import LoadingBones from './LoadingBones.vue'", str_replace('../frame/', './', $source), $file);
            }
        }
    }

    /**
     * The picture of the account is shown on every page, and none is asked for without one.
     */
    public function testThePictureOfTheAccountIsGivenToEveryPage(): void
    {
        self::assertSame('', $this->frame()['picture']);
        self::assertStringContainsString(
            "getUserAvatarUrl([\$session->get('user-avatar_thumb'), \$session->get('user-avatar')])",
            self::source('app/sources/ui_v2_frame.php')
        );
        self::assertStringContainsString('props.picture ?? config.frame.picture', self::source('frontend/src/frame/AppBar.vue'));
    }

    /**
     * Each window tells what it is about with an icon next to its title.
     */
    public function testEveryWindowHasAnIconInItsTitle(): void
    {
        foreach (glob(self::ROOT . '/frontend/src/*/*.vue') ?: [] as $file) {
            if (basename($file) === 'Palette.vue') {
                // Opens on a search field: its title is only read aloud
                continue;
            }
            $source = (string) file_get_contents($file);
            $windows = preg_match_all('/<(?:UModal|USlideover)\b/', $source);
            self::assertSame($windows, substr_count($source, '<template #title><DialogTitle '), basename($file));
        }
    }

    /**
     * The new profile page no longer sends the choice made for the classic passwords page: it must survive.
     */
    public function testTheSplitViewOfTheClassicPageIsKept(): void
    {
        self::assertDoesNotMatchRegularExpression('/split_?view/i', self::sources('profile/*') . self::source('app/core/profile_v2.php'));
        self::assertStringContainsString(
            "'split_view_mode' => \$dataReceived['split_view_mode'] ?? \$session->get('user-split_view_mode'),",
            self::source('app/sources/users.queries.php')
        );
    }
}
