<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * A translation written as it is between single quotes in a script must not close them nor hold a line break:
 * the whole script of the page would stop. Such a text goes through json_encode() instead.
 */
class LanguageTextsInScriptsTest extends TestCase
{
    public function testNoTranslationBreaksTheScriptOfAPage(): void
    {
        $uses = [];
        foreach (glob(__DIR__ . '/../../app/pages/*.js.php') ?: [] as $page) {
            preg_match_all("/'<\\?php echo \\\$lang->get\\('([a-z0-9_]+)'\\); \\?>'/i", (string) file_get_contents($page), $matches);
            foreach ($matches[1] as $key) {
                $uses[$key][basename($page)] = true;
            }
        }
        self::assertNotEmpty($uses);

        $broken = [];
        foreach (glob(__DIR__ . '/../../app/includes/language/*.php') ?: [] as $file) {
            $texts = include $file;
            foreach (array_intersect_key($texts, $uses) as $key => $text) {
                if (preg_match("/(?<!\\\\)'|[\\r\\n]/", (string) $text) === 1) {
                    $broken[] = basename($file, '.php') . ': ' . $key . ' in ' . implode(', ', array_keys($uses[$key]));
                }
            }
        }
        self::assertSame([], $broken);
    }
}
