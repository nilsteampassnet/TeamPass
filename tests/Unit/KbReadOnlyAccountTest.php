<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace KbReadOnlyAccountRuntime;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * A read-only account reads the knowledge base and changes nothing in it.
 */
final class KbReadOnlyAccountTest extends TestCase
{
    private static function source(): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../app/sources/kb.queries.php'));
    }

    public static function setUpBeforeClass(): void
    {
        $code = '';
        foreach (['kbIsAdmin', 'kbIsReadOnly', 'kbCanEdit', 'kbCanDelete', 'kbCanComment', 'kbCanDeleteComment'] as $name) {
            self::assertSame(1, preg_match('/^function ' . $name . '\(.*?^}$/ms', self::source(), $match), $name);
            $code .= $match[0] . "\n";
        }
        eval('namespace ' . __NAMESPACE__ . '; use ' . SessionInterface::class . '; ' . $code);
    }

    /** The database returns the flag as a string. */
    private static function session(string $readOnly): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('user-id', 7);
        $session->set('user-admin', 0);
        $session->set('user-read_only', $readOnly);

        return $session;
    }

    /** Neither its own articles, nor those open to everybody. */
    public function testAReadOnlyAccountHasNoRightOnAnyArticle(): void
    {
        $session = self::session('1');
        foreach ([7, 8] as $author) {
            $kb = ['author_id' => $author, 'anyone_can_modify' => 1, 'allow_comments' => 1];
            self::assertFalse(kbCanEdit($kb, $session));
            self::assertFalse(kbCanDelete($kb, $session));
            self::assertFalse(kbCanComment($kb, $session));
            self::assertFalse(kbCanDeleteComment(['author_id' => 7], $kb, $session));
        }
    }

    public function testTheOtherAccountsKeepTheirRights(): void
    {
        $session = self::session('0');
        $own = ['author_id' => 7, 'anyone_can_modify' => 0, 'allow_comments' => 1];
        $open = ['author_id' => 8, 'anyone_can_modify' => 1, 'allow_comments' => 0];
        $closed = ['author_id' => 8, 'anyone_can_modify' => 0, 'allow_comments' => 0];

        self::assertTrue(kbCanEdit($own, $session));
        self::assertTrue(kbCanDelete($own, $session));
        self::assertTrue(kbCanComment($own, $session));
        self::assertTrue(kbCanDeleteComment(['author_id' => 8], $own, $session));
        self::assertTrue(kbCanEdit($open, $session));
        self::assertFalse(kbCanDelete($open, $session));
        self::assertFalse(kbCanEdit($closed, $session));
    }

    /** An action added later without the guard makes this test fail. */
    public function testEveryActionThatWritesIsRefusedBeforeItRuns(): void
    {
        $source = self::source();
        self::assertSame(1, preg_match('/^\$writeTypes = \[(.*?)\];\nif \(kbIsReadOnly\(\$session\) === true/m', $source, $match, PREG_OFFSET_CAPTURE));
        $switch = (int) strpos($source, "\nswitch (\$type) {");
        self::assertLessThan($switch, $match[0][1]);
        preg_match_all("/'([a-z_]+)'/", $match[1][0], $guarded);

        $writing = [];
        $cases = preg_split("/^    case '([a-z_]+)':$/m", substr($source, $switch), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        for ($i = 1; $i < count($cases); $i += 2) {
            // Administrators' maintenance has its own guard
            if (str_contains($cases[$i + 1], 'if (!kbIsAdmin($session))')) {
                continue;
            }
            if (preg_match('/DB::(insert|update|delete)\(|kbInsertMiscRow\(|kbDeleteAttachmentFileAndRow\(/', $cases[$i + 1]) === 1) {
                $writing[] = $cases[$i];
            }
        }
        self::assertGreaterThanOrEqual(6, count($writing));
        self::assertSame([], array_diff($writing, $guarded[1]));
    }
}
