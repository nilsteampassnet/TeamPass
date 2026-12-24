<?php

declare(strict_types=1);

use GO\Job;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/maintenance_task_schedule.php';
require_once __DIR__ . '/../../app/vendor/peppeocchi/php-cron-scheduler/src/GO/Traits/Interval.php';
require_once __DIR__ . '/../../app/vendor/peppeocchi/php-cron-scheduler/src/GO/Traits/Mailer.php';
require_once __DIR__ . '/../../app/vendor/peppeocchi/php-cron-scheduler/src/GO/Job.php';

/**
 * The schedule of a maintenance task is a stored text read by the command-line scheduler.
 * It must only ever select an execution time, never another option of the job.
 */
class MaintenanceTaskScheduleTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function validProvider(): array
    {
        // schedule, a date when it is due, a date when it is not (2026-12-21 is a Monday)
        return [
            'hourly' => ['hourly;00:15', '2026-12-21 09:15', '2026-12-21 09:00'],
            'daily' => ['daily;23:59', '2026-12-21 23:59', '2026-12-21 23:58'],
            'monthly' => ['monthly;10:05;15', '2026-12-15 10:05', '2026-12-16 10:05'],
            'monday' => ['monday;08:30', '2026-12-21 08:30', '2026-12-22 08:30'],
            'tuesday' => ['tuesday;08:30', '2026-12-22 08:30', '2026-12-21 08:30'],
            'wednesday' => ['wednesday;08:30', '2026-12-23 08:30', '2026-12-21 08:30'],
            'thursday' => ['thursday;08:30', '2026-12-24 08:30', '2026-12-21 08:30'],
            'friday' => ['friday;08:30', '2026-12-25 08:30', '2026-12-21 08:30'],
            'saturday' => ['saturday;08:30', '2026-12-26 08:30', '2026-12-21 08:30'],
            'sunday' => ['sunday;08:30', '2026-12-27 08:30', '2026-12-21 08:30'],
        ];
    }

    #[DataProvider('validProvider')]
    public function testEveryOfferedFrequencySetsTheExecutionTimeOnly(string $value, string $due, string $notDue): void
    {
        $this->assertTrue(maintenanceTaskScheduleIsAcceptable($value));
        $schedule = maintenanceTaskParseSchedule($value);
        $this->assertNotNull($schedule);

        $job = new Job('php task.php');
        $command = $job->compile();
        maintenanceTaskApplySchedule($job, $schedule);

        $this->assertTrue($job->isDue(new DateTime($due)));
        $this->assertFalse($job->isDue(new DateTime($notDue)));
        $this->assertSame($command, $job->compile());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidProvider(): array
    {
        return [
            'output' => ['output;$(id)'],
            'output, valid time' => ['output;10:00'],
            'email' => ['email;a@example.com'],
            'before' => ['before;phpinfo'],
            'then' => ['then;phpinfo'],
            'when' => ['when;phpinfo'],
            'onlyOne' => ['onlyOne;/tmp'],
            'at' => ['at;* * * * *'],
            'command in the time' => ['daily;$(id)'],
            'command after the time' => ['daily;10:00$(id)'],
            'command in the day' => ['monthly;10:00;$(id)'],
            'trailing newline' => ["daily;10:00\n"],
            'other case' => ['Daily;10:00'],
            'leading space' => [' daily;10:00'],
            'hour out of range' => ['daily;24:00'],
            'minute out of range' => ['daily;10:60'],
            'day zero' => ['monthly;10:00;0'],
            'day out of range' => ['monthly;10:00;32'],
            'monthly without day' => ['monthly;10:00'],
            'daily with a day' => ['daily;10:00;1'],
            'no time' => ['daily;'],
            'separator only' => [';'],
            'null' => [null],
            'array' => [['daily;10:00']],
            'boolean' => [true],
        ];
    }

    #[DataProvider('invalidProvider')]
    public function testAnythingElseIsRefused(mixed $value): void
    {
        $this->assertNull(maintenanceTaskParseSchedule($value));
        $this->assertFalse(maintenanceTaskScheduleIsAcceptable($value));
    }

    public function testAnEmptyValueDisablesTheTask(): void
    {
        $this->assertTrue(maintenanceTaskScheduleIsAcceptable(''));
        $this->assertNull(maintenanceTaskParseSchedule(''));
    }

    public function testTheSchedulerNeverCallsAMethodNamedByASetting(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/sources/scheduler.php');

        $this->assertDoesNotMatchRegularExpression('/->\s*\{?\s*\$/', $source);
        $this->assertStringContainsString('maintenanceTaskParseSchedule($SETTINGS[', $source);
        preg_match_all("/'setting' => '([a-z_]+)'/", $source, $matches);
        $this->assertSame(maintenanceTaskSettingNames(), $matches[1]);
    }

    public function testTheGenericSaveValidatesTheScheduleBeforeWriting(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/sources/admin.queries.php');
        $case = (int) strpos($source, "case 'save_option_change':");
        $check = strpos($source, 'maintenanceTaskScheduleIsAcceptable(', $case);
        $write = strpos($source, 'DB::insert(', $case);

        $this->assertNotFalse($check);
        $this->assertNotFalse($write);
        $this->assertLessThan($write, $check);
    }
}
