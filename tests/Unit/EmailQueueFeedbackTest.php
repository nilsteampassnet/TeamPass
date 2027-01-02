<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class EmailQueueFeedbackTest extends TestCase
{
    private function probe(string $mode): string
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/email_queue_feedback_probe.php', $mode]);
        $process->setTimeout(15);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringNotContainsString('private-temporary-credential', $process->getOutput() . $process->getErrorOutput());
        if ($mode === 'first-delayed-ok') {
            self::assertSame('', $process->getErrorOutput());
        }
        return $process->getOutput();
    }

    /** Keep null for queued success and return the normal encoded error contract on failure. */
    public function testQueuedMailWrapperReportsFailure(): void
    {
        $accepted = json_decode($this->probe('wrapper-ok'), true, 512, JSON_THROW_ON_ERROR);
        self::assertNull($accepted['response']);
        $failed = json_decode($this->probe('wrapper-fail'), true, 512, JSON_THROW_ON_ERROR);
        $response = json_decode($failed['response'], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($response['error']);
        self::assertStringContainsString('could not be queued', $response['message']);
        self::assertSame(1, $failed['state']['queued_calls']);
    }

    /** The MFA action cannot claim an email was sent when enqueue failed. */
    public function testGaEmailReportsOnlySuccessfullyQueuedMessages(): void
    {
        $accepted = json_decode($this->probe('ga-ok'), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($accepted['error']);
        self::assertArrayHasKey('email_result', $accepted);
        $failed = json_decode($this->probe('ga-fail'), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($failed['error']);
        self::assertStringContainsString('could not be queued', $failed['message']);
        self::assertArrayNotHasKey('email_result', $failed);
    }

    /** Both paths report only a queued invitation, and notify the worker after commit. */
    public function testFirstEnrolmentAndResetKeepTheCodeAndQueueTogether(): void
    {
        foreach (['first', 'ga'] as $path) {
            $ok = json_decode($this->probe($path . '-ok'), true, 512, JSON_THROW_ON_ERROR);
            self::assertFalse($ok['error']);
            self::assertStringContainsString('queued', $ok['email_result']);
            self::assertFalse($ok['state']['notify_immediately']);
            self::assertSame(['begin', 'update', 'commit', 'wake'], $ok['state']['events']);
            self::assertSame(['at_2fa_google_code_send_by_email'], $ok['state']['audit']);
            $failed = json_decode($this->probe($path . '-fail'), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($failed['error']);
            self::assertSame(['begin', 'rollback'], $failed['state']['events']);
            self::assertSame([], $failed['state']['audit']);
            self::assertArrayNotHasKey('email_result', $failed);
            if ($path === 'first') {
                self::assertTrue($ok['started']);
                self::assertFalse($failed['started']);
            }
        }
    }

    /** A delayed background worker does not invalidate a committed invitation. */
    public function testTheNextWorkerCanStillDeliverTheSameCode(): void
    {
        $answer = json_decode($this->probe('first-delayed-ok'), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($answer['error']);
        self::assertTrue($answer['started']);
        self::assertStringContainsString('queued', $answer['email_result']);
        self::assertSame(1, $answer['state']['queued_calls']);
        self::assertSame(['begin', 'update', 'commit', 'wake'], $answer['state']['events']);
    }

    /** A missing transport, a replay and a competing enrolment never replace the existing factor. */
    public function testUnavailableOrStaleRequestsDoNotQueueMail(): void
    {
        foreach (['first-unconfigured', 'ga-changed', 'ga-replay'] as $mode) {
            $answer = json_decode($this->probe($mode), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($answer['error']);
            self::assertSame(0, $answer['state']['queued_calls']);
            self::assertSame([], $answer['state']['audit']);
            self::assertNotContains('update', $answer['state']['events'] ?? []);
        }
    }

    /** A completed reset still revokes sessions and audits the change, but renders a mail failure. */
    public function testResetPageDoesNotReportSuccessAfterAnEnqueueFailure(): void
    {
        $accepted = $this->probe('reset-ok');
        self::assertStringContainsString('alert-success', $accepted);
        self::assertStringContainsString('A temporary password has been sent', $accepted);
        $failed = $this->probe('reset-fail');
        self::assertStringContainsString('alert-danger', $failed);
        self::assertStringContainsString('Contact your administrator', $failed);
        self::assertStringNotContainsString('alert-success', $failed);
        self::assertStringNotContainsString('A temporary password has been sent', $failed);
        preg_match('/<!-- state:(.+) -->/', $failed, $matches);
        $state = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($state['reset']);
        self::assertTrue($state['consumed']);
        self::assertTrue($state['revoked']);
        self::assertContains('at_user_pwd_changed', $state['audit']);
    }
}
