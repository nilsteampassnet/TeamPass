<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use TeampassClasses\Language\Language;
use function TeamPass\Tests\SourceStructure\functionSource;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EmailTemplateResetTest extends TestCase
{
    private string $actions;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Fixtures/php_source_structure.php';
        require_once __DIR__ . '/../Fixtures/email_templates_db.php';
        $source = file_get_contents(__DIR__ . '/../../app/sources/emails_templates.queries.php');
        eval(functionSource($source, 'emailsTemplatesLanguageExists'));
        $this->actions = substr($source, strpos($source, 'switch ($post_type)'));

        DB::$connection = new SQLite3(':memory:');
        DB::$connection->enableExceptions(true);
        DB::$connection->exec("CREATE TABLE editor_languages (name TEXT);
            INSERT INTO editor_languages VALUES ('french'), ('english');
            CREATE TABLE editor_misc (type TEXT, intitule TEXT, valeur TEXT);
            CREATE TABLE editor_emails_templates (template_key TEXT, language TEXT, content TEXT,
                updated_at INTEGER, updated_by INTEGER, UNIQUE(template_key, language))");
    }

    /** Exercise the controller after authentication and capture the response. */
    private function request(string $post_type, string $language, string $template = 'scheduled_backup_report'): array
    {
        $emailsCatalog = require __DIR__ . '/../../app/config/emails_templates.php';
        $post_data = compact('language', 'template');
        $userId = 1;
        $session = new class {
            /** Supply the audit actor. */
            public function get(string $key): string { return 'admin'; }
        };
        $SETTINGS = ['date_format' => 'Y-m-d', 'time_format' => 'H:i'];
        $lang = new Language('english');
        ob_start();
        try {
            eval('use TeampassClasses\Language\Language; ' . $this->actions);
            return json_decode(ob_get_contents(), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            ob_end_clean();
        }
    }

    /** A repeated reset must neither report another change nor log a second deletion. */
    public function testResetOnlyAuditsRowsDeletedForThisLanguageAndTemplate(): void
    {
        DB::$connection->exec("INSERT INTO editor_emails_templates (template_key, language, content) VALUES
            ('email_subject_scheduled_backup_report', 'french', 'Local subject'),
            ('email_body_scheduled_backup_report', 'french', 'Local body'),
            ('email_body_scheduled_backup_report', 'english', 'Inherited body'),
            ('email_body_scheduled_backup_externalized_report', 'french', 'Separate block')");

        $first = $this->request('reset_template', 'french');
        $second = $this->request('reset_template', 'french');
        self::assertSame(['at_email_template_reset:scheduled_backup_report:french'], DB::$events);
        self::assertTrue($first['changed']);
        self::assertFalse($second['changed']);
        self::assertNotSame($first['message'], $second['message']);
        self::assertSame(['Inherited body', 'Separate block'], array_column(
            DB::query('SELECT content FROM editor_emails_templates ORDER BY content'), 'content'
        ));
    }
}
