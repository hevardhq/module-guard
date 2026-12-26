<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Cron;

use Hevard\Guard\Cron\CheckIn;
use Hevard\Guard\Model\Feed\State;
use Hevard\Guard\Model\Feed\Updater;
use PHPUnit\Framework\TestCase;

class ScheduleTest extends TestCase
{
    private const ID = '3f2b8c1e-6a4d-4e0f-9b7a-2c5d8e1f0a9b';
    /** 2027-01-15 08:00:00 UTC */
    private const HOUR = 1800000000;

    /** Seconds past the hour at which self::ID is due. */
    private static function slot(): int
    {
        return crc32(self::ID) % 60 * 60;
    }

    private static function due(int $now, ?int $last): bool
    {
        return CheckIn::isDue($now, ['install_id' => self::ID, 'last_check' => $last]);
    }

    public function testJobRunsEveryMinute(): void
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../etc/crontab.xml');
        $job = $xml->xpath('//job[@name="hevard_guard_feed_checkin"]');
        $this->assertCount(1, $job);
        $this->assertSame('* * * * *', (string)$job[0]->schedule);
        $this->assertSame(CheckIn::class, (string)$job[0]['instance']);
    }

    public function testChecksInOncePerHourAtItsOwnMinute(): void
    {
        $last = self::HOUR + self::slot();
        $runs = [];
        // One day of cron runs, each a few seconds after the minute.
        for ($now = $last + 60, $end = $last + 86400; $now <= $end; $now += 60) {
            if (self::due($now + 5, $last)) {
                $last = $now + 5;
                $runs[] = ($now - self::HOUR) % 3600;
            }
        }
        $this->assertSame(array_fill(0, 24, self::slot()), $runs);
    }

    public function testFirstCheckIsDueAtOnce(): void
    {
        $this->assertTrue(CheckIn::isDue(self::HOUR, ['install_id' => null, 'last_check' => null]));
    }

    public function testLateCronStillChecksIn(): void
    {
        $slot = self::HOUR + self::slot();
        $this->assertFalse(self::due($slot + 3599, $slot));
        $this->assertTrue(self::due($slot + 3600 + 1500, $slot));
    }

    public function testClockSetBackDoesNotStopChecks(): void
    {
        $this->assertTrue(self::due(self::HOUR, self::HOUR + 31536000));
    }

    public function testStoresAreSpreadOverTheHour(): void
    {
        $perMinute = array_fill(0, 60, 0);
        for ($i = 0; $i < 6000; $i++) {
            $id = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5((string)$i), 4));
            for ($minute = 0; $minute < 60; $minute++) {
                // Last checked just before this minute: due now only if this minute is the store's own.
                $now = self::HOUR + $minute * 60;
                $perMinute[$minute] += (int)CheckIn::isDue($now, ['install_id' => $id, 'last_check' => $now - 1]);
            }
        }
        $this->assertSame(6000, array_sum($perMinute));
        $this->assertGreaterThan(50, min($perMinute));
        $this->assertLessThan(160, max($perMinute));
    }

    public function testExecuteContactsTheServerOnlyWhenDue(): void
    {
        foreach ([[time(), 0], [null, 1], [time() - 3600, 1]] as [$last, $runs]) {
            $state = $this->createMock(State::class);
            // The store's minute is half an hour away, so it can't come between "just checked" and now.
            $state->method('load')->willReturn(['install_id' => self::idForMinute(((int)gmdate('i') + 30) % 60), 'last_check' => $last]);
            $updater = $this->createMock(Updater::class);
            $updater->expects($this->exactly($runs))->method('run');
            (new CheckIn($updater, $state))->execute();
        }
    }

    private static function idForMinute(int $minute): string
    {
        for ($i = 0; crc32((string)$i) % 60 !== $minute; $i++);
        return (string)$i;
    }
}
