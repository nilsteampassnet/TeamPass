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
        define('TEAMPASS_APP', dirname(__DIR__, 2) . '/app');
        $main = file_get_contents(TEAMPASS_APP . '/sources/main.functions.php');
        eval(functionSource($main, 'emailTemplatesCatalog'));
        eval(functionSource($main, 'getEmailTemplateSubject'));
        $source = file_get_contents(TEAMPASS_APP . '/sources/emails_templates.queries.php');
        eval(functionSource($source, 'emailsTemplatesLanguageExists'));
        eval(functionSource($source, 'emailsTemplatesStoredRows'));
        eval(functionSource($source, 'emailsTemplatesUpsert'));
        require_once TEAMPASS_APP . '/sources/emails_templates_logic.php';
        define('EMAILS_TEMPLATES_MAX_LENGTH', 65536);
        $this->actions = substr($source, strpos($source, 'switch ($post_type)'));

        DB::$connection = new SQLite3(':memory:');
        DB::$connection->enableExceptions(true);
        DB::$connection->exec("CREATE TABLE editor_languages (name TEXT);
            INSERT INTO editor_languages VALUES ('french'), ('english');
            CREATE TABLE editor_users (id INTEGER, login TEXT);
            CREATE TABLE editor_misc (type TEXT, intitule TEXT, valeur TEXT);
            CREATE TABLE editor_emails_templates (template_key TEXT, language TEXT, content TEXT,
                updated_at INTEGER, updated_by INTEGER, UNIQUE(template_key, language))");
    }

    /** Exercise the controller after authentication and capture the response. */
    private function request(string $post_type, string $language, string $template = 'scheduled_backup_report', array $texts = []): array
    {
        $emailsCatalog = require __DIR__ . '/../../app/config/emails_templates.php';
        $post_data = compact('language', 'template') + $texts;
        $antiXss = new \voku\helper\AntiXSS();
        $userId = 1;
        $session = new class {
            /** Supply the audit actor. */
            public function get(string $key): string
            {
                return 'admin';
            }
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

    /** A local override can mask an English body until reset. The subject resolves independently. */
    public function testResetRevealsEnglishBodyAndShippedFrenchSubject(): void
    {
        DB::$connection->exec("INSERT INTO editor_emails_templates (template_key, language, content) VALUES
            ('email_body_scheduled_backup_report', 'english', 'Older report'),
            ('email_body_scheduled_backup_report', 'french', 'Local report'),
            ('email_subject_scheduled_backup_report', 'french', 'Local subject')");
        $before = $this->request('get_template', 'french');
        self::assertTrue($before['customized']);
        self::assertSame('Local report', $before['body']);
        self::assertTrue($before['fields']['body']['english_after_reset']);
        self::assertFalse($before['fields']['subject']['english_after_reset']);

        $this->request('reset_template', 'french');
        $after = $this->request('get_template', 'french');
        self::assertFalse($after['customized']);
        self::assertSame('Older report', $after['body']);
        self::assertNotSame($after['body_shipped'], $after['body']);
        self::assertSame($after['subject_shipped'], $after['subject']);
        self::assertSame(['customized' => false, 'english_after_reset' => true], $after['fields']['body']);

        $english = $this->request('get_template', 'english');
        self::assertFalse($english['fields']['body']['english_after_reset']);
        $this->request('reset_template', 'english');
        $default = $this->request('get_template', 'french');
        self::assertSame($default['body_shipped'], $default['body']);
        self::assertFalse($default['fields']['body']['english_after_reset']);
    }

    /** An inherited shared subject and a local body can coexist. Blank rows are ignored. */
    public function testSubjectOnlyInheritanceWithALocalBody(): void
    {
        $catalog = require TEAMPASS_APP . '/config/emails_templates.php';
        $template = $catalog['user_keys_ready'];
        $insert = DB::$connection->prepare('INSERT INTO editor_emails_templates
            (template_key, language, content) VALUES (?, ?, ?)');
        foreach ([
            [$template['subject_key'], 'english', 'Shared subject'],
            [$template['subject_key'], 'french', '   '],
            [$template['body_key'], 'french', 'Local body'],
        ] as $values) {
            foreach ($values as $i => $value) {
                $insert->bindValue($i + 1, $value);
            }
            $insert->execute();
        }
        $page = $this->request('get_template', 'french', 'user_keys_ready');
        self::assertNotEmpty($page['shared_subject_with']);
        self::assertSame('Shared subject', $page['subject']);
        self::assertSame(['customized' => false, 'english_after_reset' => true], $page['fields']['subject']);
        self::assertSame(['customized' => true, 'english_after_reset' => false], $page['fields']['body']);
        self::assertTrue($page['customized']);
    }

    /** Saving one field must not turn the text inherited by the other one into a customization. */
    public function testSaveStoresOnlyTheFieldThatChanged(): void
    {
        DB::$connection->exec("INSERT INTO editor_emails_templates (template_key, language, content) VALUES
            ('email_subject_scheduled_backup_report', 'english', 'English subject')");
        $page = $this->request('get_template', 'french');
        $texts = ['subject' => $page['subject'], 'body' => $page['body']];
        self::assertSame('English subject', $page['subject']);

        self::assertFalse($this->request('save_template', 'french', texts: $texts)['customized']);
        self::assertSame([], DB::$events);

        $texts['body'] .= '<p>Added</p>';
        self::assertTrue($this->request('save_template', 'french', texts: $texts)['customized']);
        self::assertSame(['at_email_template_updated:scheduled_backup_report:french'], DB::$events);
        $after = $this->request('get_template', 'french');
        self::assertStringContainsString('Added', $after['body']);
        self::assertSame(['customized' => false, 'english_after_reset' => true], $after['fields']['subject']);
        self::assertTrue($after['fields']['body']['customized']);

        // A field that is already customized is still written, and emptying it removes it.
        $texts['subject'] = 'Local subject';
        $this->request('save_template', 'french', texts: $texts);
        self::assertSame('Local subject', $this->request('get_template', 'french')['subject']);
        $texts['subject'] = '';
        $this->request('save_template', 'french', texts: $texts);
        self::assertSame('English subject', $this->request('get_template', 'french')['subject']);
    }

    /** A fragment only has a body. Disabled customizations never appear as an active fallback. */
    public function testDisabledOverridesAndSubjectlessFragment(): void
    {
        DB::$connection->exec("INSERT INTO editor_misc VALUES ('admin', 'emails_templates_enabled', '0');
            INSERT INTO editor_emails_templates (template_key, language, content) VALUES
            ('email_body_scheduled_backup_externalized_report', 'english', 'English block'),
            ('email_body_scheduled_backup_externalized_report', 'french', 'Local block')");
        $page = $this->request('get_template', 'french', 'scheduled_backup_externalized_block');
        self::assertSame(['body' => ['customized' => true, 'english_after_reset' => false]], $page['fields']);
        self::assertSame($page['body_shipped'], $page['body']);
        self::assertTrue($this->request('reset_template', 'french', 'scheduled_backup_externalized_block')['changed']);
        self::assertSame('English block', DB::queryFirstField('SELECT content FROM editor_emails_templates'));
    }
}
