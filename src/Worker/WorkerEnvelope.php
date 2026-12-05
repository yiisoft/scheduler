<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Worker;

use DateTimeImmutable;
use JsonException;
use Yiisoft\Scheduler\Exception\InvalidWorkerEnvelopeException;
use Yiisoft\Scheduler\Ledger\ExecutionAuthority;
use Yiisoft\Scheduler\Ledger\ExecutionIdentity;
use Yiisoft\Scheduler\Ledger\ExecutionRecord;

use function array_keys;
use function fread;
use function implode;
use function feof;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function sort;
use function sprintf;
use function strlen;
use function trim;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * What a planner hands a fresh worker process: which execution to run and under which authority.
 *
 * Scalars only and bounded in size, because a worker reads it before anything of the
 * application is built and has nothing to judge it by but its shape. It names the execution
 * and the attempt, nothing more: the task itself is rebuilt from the configuration the worker
 * loads, and only once the ledger has confirmed that this attempt is the one holding the
 * execution and that this process is the one launched for it.
 *
 * It is not a secret and not a proof. Anyone can write one; what makes a worker act on it is
 * the ledger agreeing with every field of it.
 */
final class WorkerEnvelope
{
    /** Read from the worker's input at most, one byte past which an envelope is refused. */
    public const MAX_BYTES = 4096;

    private const VERSION = 1;
    private const MAX_FIELD_LENGTH = 255;
    private const FIELDS = ['attempt', 'authority', 'occurrence', 'revision', 'source', 'task', 'v'];

    /**
     * @param positive-int $attempt
     */
    private function __construct(
        public readonly ExecutionIdentity $identity,
        public readonly string $sourceRevision,
        public readonly int $attempt,
        public readonly ExecutionAuthority $authority,
    ) {}

    /**
     * The envelope for the attempt a record holds.
     *
     * Read back before it is handed out, so that a source or task id a worker would refuse,
     * one longer than a field may be, is refused here, once, rather than by every worker.
     *
     * @throws InvalidWorkerEnvelopeException
     */
    public static function forRecord(ExecutionRecord $record): self
    {
        return self::decode(
            (new self($record->identity, $record->sourceRevision, $record->attempt, $record->authority))->encode(),
        );
    }

    public function encode(): string
    {
        return json_encode(
            [
                'v' => self::VERSION,
                'source' => $this->identity->source,
                'task' => $this->identity->taskId,
                'occurrence' => $this->identity->occurrence->format('U.u'),
                'revision' => $this->sourceRevision,
                'attempt' => $this->attempt,
                'authority' => $this->authority->token,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * Reads an envelope from a stream, at most {@see MAX_BYTES} of it.
     *
     * @param resource|false $stream
     *
     * @throws InvalidWorkerEnvelopeException
     */
    public static function read($stream): self
    {
        if (!is_resource($stream)) {
            throw new InvalidWorkerEnvelopeException('The worker input is not readable.');
        }

        $input = '';

        while (!feof($stream) && strlen($input) <= self::MAX_BYTES) {
            $chunk = fread($stream, self::MAX_BYTES + 1 - strlen($input));

            if (false === $chunk || '' === $chunk) {
                break;
            }

            $input .= $chunk;
        }

        return self::decode($input);
    }

    /**
     * @throws InvalidWorkerEnvelopeException
     */
    public static function decode(string $input): self
    {
        if ('' === trim($input)) {
            throw new InvalidWorkerEnvelopeException(
                'The worker was given no envelope: the planner gave up on the launch before handing it one.',
            );
        }

        if (strlen($input) > self::MAX_BYTES) {
            throw new InvalidWorkerEnvelopeException(
                sprintf('A worker envelope must be at most %d bytes.', self::MAX_BYTES),
            );
        }

        try {
            /** @var mixed $data */
            $data = json_decode($input, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidWorkerEnvelopeException('A worker envelope must be a JSON object.', 0, $exception);
        }

        if (!is_array($data)) {
            throw new InvalidWorkerEnvelopeException('A worker envelope must be a JSON object.');
        }

        $keys = array_keys($data);
        sort($keys);

        if ($keys !== self::FIELDS) {
            throw new InvalidWorkerEnvelopeException(sprintf(
                'A worker envelope must have exactly the fields %s.',
                implode(', ', self::FIELDS),
            ));
        }

        if (self::VERSION !== $data['v']) {
            throw new InvalidWorkerEnvelopeException('The worker envelope is of a version this worker does not read.');
        }

        $source = self::string($data, 'source');
        $task = self::string($data, 'task');
        $occurrence = self::string($data, 'occurrence');
        $revision = self::string($data, 'revision');
        $authority = self::string($data, 'authority');
        $attempt = $data['attempt'];

        if (!is_int($attempt) || $attempt < 1) {
            throw new InvalidWorkerEnvelopeException('The attempt of a worker envelope must be a positive integer.');
        }

        if (1 !== preg_match('/^-?\d{1,19}\.\d{6}$/', $occurrence)) {
            throw new InvalidWorkerEnvelopeException('The occurrence of a worker envelope must be a timestamp with microseconds.');
        }

        $at = DateTimeImmutable::createFromFormat('U.u', $occurrence);

        if (false === $at) {
            throw new InvalidWorkerEnvelopeException('The occurrence of a worker envelope must be a timestamp with microseconds.');
        }

        $identity = new ExecutionIdentity($source, $task, $at);

        // The authority is derived from the identity and the attempt, so one that does not
        // follow from the other two fields was not written by a planner for this execution.
        $expected = ExecutionAuthority::forAttempt($identity, $attempt);

        if ($expected->token !== $authority) {
            throw new InvalidWorkerEnvelopeException('The authority of a worker envelope does not belong to its execution and attempt.');
        }

        return new self($identity, $revision, $attempt, $expected);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function string(array $data, string $field): string
    {
        $value = $data[$field];

        if (!is_string($value) || '' === trim($value) || strlen($value) > self::MAX_FIELD_LENGTH) {
            throw new InvalidWorkerEnvelopeException(sprintf(
                'The %s of a worker envelope must be a non-empty string of at most %d bytes.',
                $field,
                self::MAX_FIELD_LENGTH,
            ));
        }

        return $value;
    }
}
