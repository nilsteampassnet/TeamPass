<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/main_queries_logic.php';

/**
 * The scope guards of users.queries.php and main.queries.php cast "user_id" to an integer, while
 * the handlers keep its digits: a value the two read differently must be refused (GHSA-7q4p-48h8-c6wc).
 */
class TargetUserIdAmbiguityTest extends TestCase
{
    /**
     * @dataProvider ambiguousProvider
     */
    public function testRefusesAnIdReadDifferentlyByTheGuardAndTheHandlers(mixed $userId): void
    {
        self::assertFalse(receivedUserIdIsUnambiguous(['user_id' => $userId]));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function ambiguousProvider(): iterable
    {
        yield 'exponent' => ['1000000e1'];
        yield 'space' => ['2 1'];
        yield 'letter' => ['2x1'];
        yield 'decimal point' => ['2.1'];
        yield 'float' => [2.1];
        yield 'sign' => ['2-1'];
        yield 'trailing new line' => ["21\n"];
        yield 'array' => [[21]];
        yield 'boolean' => [true];
    }

    /**
     * @dataProvider plainProvider
     */
    public function testAcceptsWhatThePagesSend(mixed $payload): void
    {
        self::assertTrue(receivedUserIdIsUnambiguous($payload));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function plainProvider(): iterable
    {
        yield 'integer' => [['user_id' => 10000001]];
        yield 'digits' => [['user_id' => '10000001']];
        yield 'empty string' => [['user_id' => '']];
        yield 'null' => [['user_id' => null]];
        yield 'no target' => [['login' => 'x']];
        yield 'no payload' => [''];
        yield 'invalid json' => [null];
    }

    /**
     * The check runs before anything reads the target account.
     *
     * @dataProvider entryPointProvider
     */
    public function testBothEntryPointsCheckBeforeTheirGuard(string $file, string $guard): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../app/sources/' . $file);
        $check = strpos($src, 'if (receivedUserIdIsUnambiguous($dataReceived) === false) {');

        self::assertNotFalse($check);
        self::assertLessThan(strpos($src, $guard), $check);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function entryPointProvider(): iterable
    {
        yield 'users' => ['users.queries.php', "isset(\$dataReceived['user_id'])"];
        yield 'main' => ['main.queries.php', "switch (\$inputData['type_category'])"];
    }
}
