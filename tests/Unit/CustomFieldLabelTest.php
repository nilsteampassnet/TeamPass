<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License v3.0.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/ui_v2_logic.php';

/** Custom field definitions use the same labels in the table and the edit controls. */
final class CustomFieldLabelTest extends TestCase
{
    /** Stored names may contain HTML entities or plain UTF-8. */
    public static function labels(): array
    {
        return [
            ['R&eacute;seau &amp; s&eacute;curit&eacute;', 'Réseau & sécurité'],
            ['Support &amp; R&amp;D', 'Support & R&D'],
            ['O&#039;Brien &quot;Cl&eacute;&quot; &lt;SI&gt;', 'O\'Brien "Clé" <SI>'],
            ['O&apos;Brien', "O'Brien"],
            ['Équipe R&D <site> "A" \\ B', 'Équipe R&D <site> "A" \\ B'],
            ['&amp;lt;texte&amp;gt;', '&lt;texte&gt;'],
        ];
    }

    /** Render both actual option expressions, including the folder depth and selected ids. */
    #[DataProvider('labels')]
    public function testFolderAndRoleOptions(string $stored, string $text): void
    {
        $page = (string) file_get_contents(__DIR__ . '/../../app/pages/fields.php');
        $folder = (object) ['id' => 17, 'title' => $stored];
        $ident = '--';
        $record = ['id' => 28, 'title' => $stored];
        preg_match_all("~<option value=\"' \. [^\r\n]+?</option>~", $page, $options);
        self::assertCount(2, $options[0]);
        foreach ($options[0] as $i => $option) {
            $html = eval("return '" . $option . "';");
            self::assertStringNotContainsString('<site>', $html);
            self::assertStringNotContainsString('<SI>', $html);
            $prefix = $i === 0 ? '<option value="17">--' . "\u{00a0}" : '<option value="28">';
            self::assertSame($prefix . $text . '</option>', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
    }

    /** The AJAX table supplies plain text for the labels, badges and ordering controls. */
    #[DataProvider('labels')]
    public function testDefinitionLabels(string $stored, string $text): void
    {
        $controller = (string) file_get_contents(__DIR__ . '/../../app/sources/fields.queries.php');
        $list = explode("case 'add_new_category':", explode("case 'loadFieldsList':", $controller)[1])[0];
        $recordF = $record = $field = $data = ['title' => $stored];
        preg_match_all("/'title'\s*=>\s*(.+),\s*$/m", $list, $titles);
        $storedTitles = array_filter($titles[1], static fn ($value) => !str_contains($value, '$lang->'));
        self::assertCount(4, $storedTitles);
        foreach ($storedTitles as $expression) {
            self::assertSame($text, eval('return ' . $expression . ';'));
        }
    }

    /** The new form and detail view share plain text, including literal entity names. */
    #[DataProvider('labels')]
    public function testItemFieldDefinitions(string $stored, string $text): void
    {
        $fields = uiV2ItemFields([[
            'id' => 3,
            'title' => addslashes($stored),
            'fields' => [['id' => 7, 'title' => addslashes($stored), 'regex' => '^\\d+$']],
        ]]);
        self::assertSame($text, $fields[7]['title']);
        self::assertSame($text, $fields[7]['category']);
        self::assertSame('^\\d+$', $fields[7]['regex']);
    }

    /** Render the classic form and card from the same role-filtered session data. */
    #[DataProvider('labels')]
    public function testClassicFormAndCard(string $stored, string $text): void
    {
        $page = (string) file_get_contents(__DIR__ . '/../../app/pages/items.php');
        $field = ['title' => addslashes($stored), 'is_mandatory' => '0', 'regex' => ''];
        $session = new \Symfony\Component\HttpFoundation\ParameterBag([
            'system-item_fields' => [[
                'id' => 3,
                'title' => addslashes($stored),
                'fields' => [
                    ['id' => 7, 'type' => 'text'] + $field,
                    ['id' => 8, 'type' => 'textarea'] + $field,
                ],
            ]],
        ]);
        $lang = new \Symfony\Component\HttpFoundation\ParameterBag();
        $SETTINGS = [];
        foreach (['form-item-field', 'card-item-fields'] as $container) {
            self::assertSame(1, preg_match('~id="' . $container . '"[^>]*>\s*<\?php(.*?)\?>~s', $page, $match), $container);
            ob_start();
            try {
                eval($match[1]);
                $html = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
            $visible = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            self::assertSame(3, substr_count($visible, $text), $container);
        }
    }
}
