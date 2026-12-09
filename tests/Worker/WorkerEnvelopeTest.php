<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Tests\Worker;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yiisoft\Scheduler\Exception\InvalidWorkerEnvelopeException;
use Yiisoft\Scheduler\Ledger\ExecutionIdentity;
use Yiisoft\Scheduler\Ledger\InMemoryLedger;
use Yiisoft\Scheduler\Worker\WorkerEnvelope;

use function fopen;
use function fwrite;
use function json_decode;
use function json_encode;
use function rewind;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

final class WorkerEnvelopeTest extends TestCase
{
    public function testEnvelopeOfARecordReadsBackAsTheSameExecution(): void
    {
        $envelope = $this->envelope();
        $read = WorkerEnvelope::decode($envelope->encode());

        $this->assertTrue($envelope->identity->equals($read->identity));
        $this->assertSame('rev-1', $read->sourceRevision);
        $this->assertSame(1, $read->attempt);
        $this->assertTrue($envelope->authority->equals($read->authority));
        // To the microsecond, as the trigger produced it.
        $this->assertSame('00:01:00.250000', $read->identity->occurrence->format('H:i:s.u'));
    }

    public function testEnvelopeCarriesTheTimezoneTheOccurrenceWasAdmittedIn(): void
    {
        $record = (new InMemoryLedger())->admit(
            self::identity(),
            'rev-1',
            new DateTimeImmutable('2026-01-01 00:01:00+00:00'),
            new DateTimeImmutable('2026-01-01 01:01:00+00:00'),
        );

        $read = WorkerEnvelope::decode(
            WorkerEnvelope::forRecord($record, new DateTimeZone('Europe/Skopje'))->encode(),
        );

        $this->assertSame('Europe/Skopje', $read->identity->occurrence->getTimezone()->getName());
        $this->assertEquals($record->identity->occurrence, $read->identity->occurrence, 'the same instant');
        $this->assertTrue($read->authority->equals($record->authority));
    }

    public function testTimezonePhpDoesNotKnowIsRefused(): void
    {
        /** @var array<string, mixed> $data */
        $data = json_decode($this->envelope()->encode(), true);
        $data['timezone'] = 'Nowhere/Land';

        $this->expectException(InvalidWorkerEnvelopeException::class);
        $this->expectExceptionMessage('The timezone of a worker envelope must be one PHP knows.');

        WorkerEnvelope::decode(json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testEnvelopeIsReadFromAStream(): void
    {
        $stream = fopen('php://memory', 'w+b');
        $this->assertIsResource($stream);
        fwrite($stream, $this->envelope()->encode());
        rewind($stream);

        $this->assertSame('report', WorkerEnvelope::read($stream)->identity->taskId);
    }

    public function testNoInputIsALaunchThatWasGivenUp(): void
    {
        $this->expectException(InvalidWorkerEnvelopeException::class);
        $this->expectExceptionMessage('The worker was given no envelope');

        WorkerEnvelope::decode('');
    }

    public function testOversizedInputIsRefusedWithoutBeingRead(): void
    {
        $stream = fopen('php://memory', 'w+b');
        $this->assertIsResource($stream);
        fwrite($stream, str_repeat(' ', WorkerEnvelope::MAX_BYTES) . $this->envelope()->encode());
        rewind($stream);

        $this->expectException(InvalidWorkerEnvelopeException::class);
        $this->expectExceptionMessage('at most 4096 bytes');

        WorkerEnvelope::read($stream);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformed(): iterable
    {
        $valid = [
            'v' => 1,
            'source' => 'default',
            'task' => 'report',
            'occurrence' => '1767225660.250000',
            'revision' => 'rev-1',
            'attempt' => 1,
            'authority' => self::authority(),
        ];

        yield 'not json' => ['{'];
        yield 'not an object' => ['"envelope"'];
        yield 'a list' => ['[1, 2]'];
        yield 'nested' => [(string) json_encode([...$valid, 'task' => ['report']])];
        yield 'an extra field' => [(string) json_encode([...$valid, 'command' => 'rm -rf /'])];
        yield 'a missing field' => [(string) json_encode(['v' => 1, 'source' => 'default'])];
        yield 'another version' => [(string) json_encode([...$valid, 'v' => 2])];
        yield 'an empty source' => [(string) json_encode([...$valid, 'source' => ' '])];
        yield 'a task id too long' => [(string) json_encode([...$valid, 'task' => str_repeat('x', 256)])];
        yield 'a numeric task id' => [(string) json_encode([...$valid, 'task' => 7])];
        yield 'attempt zero' => [(string) json_encode([...$valid, 'attempt' => 0])];
        yield 'attempt as a string' => [(string) json_encode([...$valid, 'attempt' => '1'])];
        yield 'an occurrence without microseconds' => [(string) json_encode([...$valid, 'occurrence' => '1767225660'])];
        yield 'an occurrence as a date' => [(string) json_encode([...$valid, 'occurrence' => '2026-01-01 00:01:00'])];
        yield 'an authority of another attempt' => [(string) json_encode([...$valid, 'attempt' => 2])];
        yield 'an authority of another task' => [(string) json_encode([...$valid, 'task' => 'other'])];
    }

    #[DataProvider('malformed')]
    public function testMalformedEnvelopeIsRefused(string $input): void
    {
        $this->expectException(InvalidWorkerEnvelopeException::class);

        WorkerEnvelope::decode($input);
    }

    private function envelope(): WorkerEnvelope
    {
        $record = (new InMemoryLedger())->admit(
            self::identity(),
            'rev-1',
            new DateTimeImmutable('2026-01-01 00:01:00+00:00'),
            new DateTimeImmutable('2026-01-01 01:01:00+00:00'),
        );

        return WorkerEnvelope::forRecord($record);
    }

    private static function identity(): ExecutionIdentity
    {
        return new ExecutionIdentity('default', 'report', new DateTimeImmutable('2026-01-01 00:01:00.25+00:00'));
    }

    private static function authority(): string
    {
        return self::identity()->key() . '/1';
    }
}
