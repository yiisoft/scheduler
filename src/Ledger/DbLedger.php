<?php

declare(strict_types=1);

namespace Yiisoft\Scheduler\Ledger;

use DateTimeImmutable;
use DateTimeZone;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Expression\Expression;
use Yiisoft\Db\Schema\Column\ColumnBuilder;
use Throwable;
use Yiisoft\Scheduler\Exception\LogicException;
use Yiisoft\Scheduler\Exception\RuntimeException;

use function hash;
use function in_array;
use function is_bool;
use function is_int;
use function is_numeric;
use function is_scalar;
use function max;
use function sprintf;

use const DATE_ATOM;
use const SORT_ASC;

/**
 * The ledger kept in a database reached through `yiisoft/db`.
 *
 * The default persistent store, and the one an application gets by installing `yiisoft/db-sqlite`
 * and pointing this at a file: SQLite gives transactions without a server to operate, which is
 * all the ledger asks of a database. SQLite is also the only driver it is tested on. Nothing here
 * is written for SQLite alone, but no other driver is supported until the contract tests run on
 * it, and Oracle is known not to pass them: two first admissions at once can end in a duplicate
 * key error there, and an empty string is stored as NULL. An application that would rather use
 * its own ORM implements {@see LedgerCommandInterface} and {@see LedgerQueryInterface} instead
 * and never loads this.
 *
 * Every command is a transaction of its own, begun and committed here, and one that finds a
 * transaction already open on the connection is refused: what the ledger returns has to be in
 * the database by then, not waiting on a commit somebody else may never make. A transition
 * takes its row by writing to it, reads it as that write left it, decides on what it read, and
 * writes the change to the row it decided on, named by the authority and the count it read.
 * The record is read back in the same transaction, so what comes back is what the database
 * holds and not what the caller hoped it wrote.
 *
 * The schedule checkpoint is a separate thing and stays where it is. This table holds executions.
 */
final class DbLedger implements LedgerCommandInterface, LedgerQueryInterface
{
    /**
     * Fixed width and UTC, so that the database sorts occurrences the way the ledger orders them
     * and a record written under one timezone is read back the same instant under another.
     */
    private const DATE_FORMAT = 'Y-m-d H:i:s.u';

    private bool $schemaLoaded = false;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly string $table = '{{%scheduler_execution}}',
    ) {}

    /**
     * Creates the table this ledger reads, unless it is already there.
     *
     * Here because an application should be able to try restart-safe scheduling without first
     * adopting a migration tool. One that has migrations writes this table in them instead and
     * never calls this.
     *
     * The table and its index are two statements, and a setup stopped between them leaves a
     * table every query of this ledger would scan. So the index is looked for on every call
     * and made where it is missing, whether or not this call made the table.
     */
    public function createTable(): void
    {
        if (!$this->tableExists()) {
            $this->createLedgerTable();
        }

        if ($this->indexExists()) {
            return;
        }

        try {
            // What every query of this ledger reads: one source's backlog, in the order it
            // happened. Whether a row is still open comes before that order, so a recovery pass
            // walking a year of executions in pages reads the rows it wants rather than the
            // whole history of the source to find them.
            $this->db->createCommand()
                ->createIndex(
                    $this->table,
                    $this->indexName(),
                    ['source_key', 'unresolved', 'occurrence', 'identity_key'],
                )
                ->execute();
        } catch (Throwable $error) {
            // As with the table: the one of two workers that lost is told the index is there.
            if (!$this->indexExists()) {
                throw $error;
            }
        }
    }

    public function admit(
        ExecutionIdentity $identity,
        string $sourceRevision,
        DateTimeImmutable $at,
        DateTimeImmutable $recoveryDeadline,
    ): ExecutionRecord {
        $this->loadSchema();
        $this->refuseOpenTransaction();

        /** @var ExecutionRecord */
        return $this->db->transaction(function () use ($identity, $sourceRevision, $at, $recoveryDeadline) {
            // Insert, and on a row that is already there change nothing: the second admission of
            // one occurrence is the first one's record, with everything that has happened to it
            // since. This is the handoff a crashed planner comes back to.
            $this->db->createCommand()->upsert($this->table, [
                'identity_key' => $identity->key(),
                'source' => $identity->source,
                'source_key' => self::sourceKey($identity->source),
                'task_id' => $identity->taskId,
                'occurrence' => self::writeDate($identity->occurrence),
                'source_revision' => $sourceRevision,
                'authority' => ExecutionAuthority::forAttempt($identity, 1)->token,
                'attempt' => 1,
                'phase' => ExecutionPhase::Admitted->value,
                'launch' => LaunchFact::None->value,
                'process_host' => null,
                'process_pid' => null,
                'process_boot_id' => null,
                'process_started_at' => null,
                'process_attempt' => null,
                'unresolved' => true,
                'outcome' => null,
                'observation' => false,
                'observation_exit_code' => null,
                'observation_signal' => null,
                'admitted_at' => self::writeDate($at),
                'recovery_deadline' => self::writeDate($recoveryDeadline),
                'claimed_at' => null,
                'launched_at' => null,
                'started_at' => null,
                'resolved_at' => null,
                'may_have_run_before' => false,
                'writes' => 0,
            ], false)->execute();

            $row = $this->row($identity);

            if (null === $row) {
                throw new RuntimeException(sprintf(
                    'The execution of task "%s" at %s was admitted and is not in the ledger.',
                    $identity->taskId,
                    $identity->occurrence->format(DATE_ATOM),
                ));
            }

            return self::record($row);
        });
    }

    public function claim(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        DateTimeImmutable $at,
    ): TransitionResult {
        // Claimed once. Both planners that admitted this occurrence hold the authority
        // admission handed out, so the phase is what tells them apart.
        return $this->transition(
            $identity,
            $authority,
            true,
            static fn(ExecutionRecord $record): bool => ExecutionPhase::Admitted === $record->phase,
            static fn(): array => [
                'phase' => ExecutionPhase::Claimed->value,
                'claimed_at' => self::writeDate($at),
            ],
        );
    }

    public function recordLaunch(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        LaunchFact $launch,
        ?LaunchDescription $process,
        DateTimeImmutable $at,
    ): TransitionResult {
        if (LaunchFact::None === $launch) {
            throw new LogicException(
                'A launch is reported as started, as proven not to have started, or as unknown.'
                . ' None of those is "none", which is where an execution begins and says that'
                . ' nothing has been attempted: reporting it would unsay the attempt.',
            );
        }

        if ((LaunchFact::Started === $launch) !== (null !== $process)) {
            throw new LogicException(
                'A started launch is described by its process and any other launch by nothing:'
                . ' there is no process to describe before one starts, and none known to exist'
                . ' when the result of starting it was never learned.',
            );
        }

        // Not refused once terminal: a worker that is quick about it reports what the work
        // came to before the planner that started it has written the launch down, and a
        // receipt turned away for that would leave a process nobody is accounting for. One
        // receipt for each claim, whether or not the outcome got there ahead of it.
        $result = $this->transition(
            $identity,
            $authority,
            false,
            static fn(ExecutionRecord $record): bool => null !== $record->claimedAt
                && (ExecutionPhase::Claimed === $record->phase || $record->isTerminal())
                && LaunchFact::None === $record->launch
                && !$record->holdsProcess(),
            static fn(ExecutionRecord $record): array => [
                // An outcome already in stays the phase, and a process it turns out to hold
                // puts the row back in the backlog until that process is given up.
                'phase' => $record->isTerminal() ? ExecutionPhase::Terminal->value : ExecutionPhase::Launched->value,
                'unresolved' => !$record->isTerminal() || null !== $process,
                'launch' => $launch->value,
                'launched_at' => self::writeDate($at),
                'process_host' => $process?->host,
                'process_pid' => $process?->pid,
                'process_boot_id' => $process?->bootId,
                'process_started_at' => $process?->startedAt,
                'process_attempt' => null === $process ? null : $record->attempt,
            ],
        );

        // A receipt the record has no room for is refused as what it is to the caller: the
        // work is finished, which says more than that the phase was not the one asked for.
        if (TransitionStatus::PhaseNotAllowed === $result->status && true === $result->record?->isTerminal()) {
            return TransitionResult::alreadyTerminal($result->record);
        }

        return $result;
    }

    public function recordStart(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        DateTimeImmutable $at,
    ): TransitionResult {
        return $this->transition(
            $identity,
            $authority,
            true,
            static fn(ExecutionRecord $record): bool => ExecutionPhase::Launched === $record->phase
                && LaunchFact::Started === $record->launch
                && null === $record->startedAt,
            static fn(): array => ['started_at' => self::writeDate($at)],
        );
    }

    public function recordOutcome(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        ExecutionOutcome $outcome,
        DateTimeImmutable $at,
    ): TransitionResult {
        return $this->transition(
            $identity,
            $authority,
            true,
            null,
            static fn(ExecutionRecord $record): array => [
                'phase' => ExecutionPhase::Terminal->value,
                // An outcome does not end the backlog while the process is still held.
                'unresolved' => $record->holdsProcess(),
                'outcome' => $outcome->value,
                'resolved_at' => self::writeDate($at),
            ],
        );
    }

    public function releaseProcess(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        LaunchDescription $process,
        ?ProcessObservation $observation,
        DateTimeImmutable $at,
    ): TransitionResult {
        // Not refused once terminal: giving up a process is how a finished execution stops
        // counting against capacity, and that has to work after its outcome is in. Refused
        // when there is no process, because the observation explains a release and a record
        // that released nothing has nothing to explain, and when the process is not the one
        // named, because a release that arrives twice would give up the one launched since.
        return $this->transition(
            $identity,
            $authority,
            false,
            static fn(ExecutionRecord $record): bool => true === $record->process?->equals($process),
            static fn(ExecutionRecord $record): array => [
                'process_host' => null,
                'process_pid' => null,
                'process_boot_id' => null,
                'process_started_at' => null,
                'process_attempt' => null,
                // Giving up the process ends the backlog only once the outcome is in.
                'unresolved' => !$record->isTerminal(),
                'observation' => null !== $observation,
                'observation_exit_code' => $observation?->exitCode,
                'observation_signal' => $observation?->signal,
            ],
        );
    }

    public function reauthorize(
        ExecutionIdentity $identity,
        ExecutionAuthority $expected,
        DateTimeImmutable $at,
    ): TransitionResult {
        // The process columns are deliberately left alone: replacing the authority does not
        // stop the worker the old one started, and a record that forgot it would leave nothing
        // for recovery to observe and stop counting against capacity.
        return $this->transition(
            $identity,
            $expected,
            true,
            null,
            static fn(ExecutionRecord $record): array => [
                // A previous attempt that started, or that may have, is why this is worth
                // recording at all, and a claim nothing was said about afterwards is one that
                // may have: it is what a planner leaves that stopped between starting the
                // worker and writing it down. A risk once recorded is never taken back off.
                'may_have_run_before' => $record->mayHaveRunBefore
                    || LaunchFact::Started === $record->launch
                    || LaunchFact::Unknown === $record->launch
                    || (null !== $record->claimedAt && LaunchFact::None === $record->launch),
                'authority' => ExecutionAuthority::forAttempt($identity, $record->attempt + 1)->token,
                'attempt' => $record->attempt + 1,
                'phase' => ExecutionPhase::Admitted->value,
                'launch' => LaunchFact::None->value,
                'claimed_at' => null,
                // The moments of the attempt before it are that attempt's.
                'launched_at' => null,
                'started_at' => null,
            ],
        );
    }

    public function find(ExecutionIdentity $identity): ?ExecutionRecord
    {
        $row = $this->row($identity);

        return null === $row ? null : self::record($row);
    }

    public function unresolved(string $source, int $limit, ?ExecutionIdentity $after = null): array
    {
        return $this->page($source, $limit, $after, ['unresolved' => true]);
    }

    public function holdingProcess(string $source, int $limit, ?ExecutionIdentity $after = null): array
    {
        // Every execution still holding a process is unresolved, so naming that first costs
        // nothing and lets the same index skip the source's finished history.
        return $this->page($source, $limit, $after, [
            'and',
            ['unresolved' => true],
            ['not', ['process_host' => null]],
        ]);
    }

    private function createLedgerTable(): void
    {
        try {
            $this->db->createCommand()->createTable($this->table, [
                'identity_key' => ColumnBuilder::string(32)->notNull()->primaryKey(),
                // The name the application gave, beside the key every query of it is made by.
                // A source, a task id and a revision are whatever the application calls them,
                // so none of them has a length to declare here, and comparing the name itself
                // would leave which executions belong to which schedule to the collation of
                // the database: under a case-insensitive one, which is the default on MySQL,
                // two schedules named apart would read each other's backlog.
                'source' => ColumnBuilder::text()->notNull(),
                'source_key' => ColumnBuilder::string(32)->notNull(),
                'task_id' => ColumnBuilder::text()->notNull(),
                'occurrence' => ColumnBuilder::string(26)->notNull(),
                'source_revision' => ColumnBuilder::text()->notNull(),
                'authority' => ColumnBuilder::string(255)->notNull(),
                'attempt' => ColumnBuilder::integer()->notNull(),
                'phase' => ColumnBuilder::string(16)->notNull(),
                'launch' => ColumnBuilder::string(20)->notNull(),
                'process_host' => ColumnBuilder::string(255),
                'process_pid' => ColumnBuilder::integer(),
                'process_boot_id' => ColumnBuilder::string(255),
                'process_started_at' => ColumnBuilder::string(255),
                // The attempt that launched the process held, which stays with it when the
                // execution is given to another one, and is what a release names.
                'process_attempt' => ColumnBuilder::integer(),
                // What `unresolved()` asks for, kept beside the two columns it is read from. A
                // backlog is the few rows still open in a table that only grows, and a database
                // can seek to them by a column it has indexed, but not by `phase` being anything
                // other than one value or `process_host` being set.
                'unresolved' => ColumnBuilder::boolean()->notNull(),
                'outcome' => ColumnBuilder::string(16),
                // Whether a release was explained at all, separately from what it said. An
                // observation carrying neither an exit code nor a signal is an honest one, so
                // two null columns cannot be the way the record says there was none.
                'observation' => ColumnBuilder::boolean()->notNull(),
                'observation_exit_code' => ColumnBuilder::integer(),
                'observation_signal' => ColumnBuilder::integer(),
                'admitted_at' => ColumnBuilder::string(26)->notNull(),
                'recovery_deadline' => ColumnBuilder::string(26)->notNull(),
                'claimed_at' => ColumnBuilder::string(26),
                'launched_at' => ColumnBuilder::string(26),
                'started_at' => ColumnBuilder::string(26),
                'resolved_at' => ColumnBuilder::string(26),
                'may_have_run_before' => ColumnBuilder::boolean()->notNull(),
                // How many commands have taken the row. Counted so that taking it always
                // changes it, which is the only way every database says whether a row was
                // there to take, and so that a change is written to the row it was decided on.
                'writes' => ColumnBuilder::integer()->notNull(),
            ])->execute();
        } catch (Throwable $error) {
            // Two workers setting the ledger up at once both get past the check above, and the
            // one that lost is told the table is already there. That is the answer it came for,
            // so it is not a failure to start over. A table that is still missing is.
            if (!$this->tableExists()) {
                throw $error;
            }
        }
    }

    /**
     * Named after the table rather than fixed, because an index name belongs to the schema and
     * not to the table it is on: two ledgers in one database would collide on one name.
     */
    private function indexName(): string
    {
        return 'idx_' . $this->db->getQuoter()->getRawTableName($this->table) . '_backlog';
    }

    /**
     * One transition, decided and written while the row is this transaction's alone.
     *
     * The row is written to before it is read, by counting the write in `writes`, which is
     * what takes it: every database holds a row for the transaction that wrote to it, and two
     * commands on one execution then run one after the other. A count that changed no row
     * found none to take, and the answer is that the execution is missing without reading
     * for it: a row admitted a moment later would be read without being held. What is read
     * afterwards is the row as the last command left it, the decision is made on that, and the
     * change is written to the row carrying the authority and the count that were read, so a
     * database that did not hold the row fails the command instead of writing a decision made
     * on another state of it.
     *
     * Read after the write rather than before it for a second reason: under REPEATABLE READ,
     * which is what MySQL gives by default, the first plain `SELECT` of a transaction fixes
     * what every later read in it sees, and a write is not one. That holds only while the
     * transaction is this command's own, which is one reason an open one is refused.
     *
     * Every value written is an ordinary one. Nothing is left for the database to work out
     * from a condition, which is not something every database lets an assignment be.
     *
     * @param bool $refuseTerminal Whether an outcome already recorded forbids the change.
     * @param (callable(ExecutionRecord): bool)|null $allows What the record has to be for the
     * change to be allowed at all, beyond not being finished with.
     * @param callable(ExecutionRecord): array<string, mixed> $columns What to write, worked
     * out from the record as it stands.
     */
    private function transition(
        ExecutionIdentity $identity,
        ExecutionAuthority $authority,
        bool $refuseTerminal,
        ?callable $allows,
        callable $columns,
    ): TransitionResult {
        $this->loadSchema();
        $this->refuseOpenTransaction();

        // Begun and ended by hand rather than through transaction(), which commits whatever
        // returns. A refusal returns: the count below was only written to hold the row, and a
        // transition that was refused has to leave the row as it found it, so it is rolled back.
        $transaction = $this->db->beginTransaction();

        try {
            $key = ['identity_key' => $identity->key()];

            $taken = $this->db->createCommand()->update(
                $this->table,
                ['writes' => new Expression($this->db->getQuoter()->quoteColumnName('writes') . ' + 1')],
                $key,
            )->execute();

            if (1 !== $taken) {
                $transaction->rollBack();

                return TransitionResult::missing();
            }

            $row = $this->row($identity);

            if (null === $row) {
                throw new RuntimeException(sprintf(
                    'The execution of task "%s" at %s was taken for a change and could not be read.',
                    $identity->taskId,
                    $identity->occurrence->format(DATE_ATOM),
                ));
            }

            $record = self::record($row);

            // Authority before terminal, as an actor holding a stale one has no standing to be
            // told anything about the record beyond that it is not its to change.
            $refusal = match (true) {
                !$record->authority->equals($authority) => TransitionResult::staleAuthority($record),
                $refuseTerminal && $record->isTerminal() => TransitionResult::alreadyTerminal($record),
                null !== $allows && !$allows($record) => TransitionResult::phaseNotAllowed($record),
                default => null,
            };

            if (null !== $refusal) {
                $transaction->rollBack();

                return $refusal;
            }

            $written = $this->db->createCommand()->update($this->table, $columns($record), [
                ...$key,
                'authority' => $record->authority->token,
                'writes' => self::readInt($row['writes']),
            ])->execute();

            if (1 !== $written) {
                // Thrown, so the transaction is rolled back and the count with it.
                throw new RuntimeException(sprintf(
                    'The execution of task "%s" at %s changed while it was held for a change.',
                    $identity->taskId,
                    $identity->occurrence->format(DATE_ATOM),
                ));
            }

            /** @var array<string, mixed> $after */
            $after = $this->row($identity);

            // Read into a record before the commit and not after it: a row that cannot be read
            // back, such as one holding a date past the year 9999, throws here and is rolled
            // back, where after the commit the caller would be told of an error about a change
            // the ledger keeps.
            $accepted = TransitionResult::accepted(self::record($after));
            $transaction->commit();

            return $accepted;
        } catch (Throwable $error) {
            if ($transaction->isActive()) {
                $transaction->rollBack();
            }

            throw $error;
        }
    }

    /**
     * @param array<array-key, mixed> $matching
     *
     * @return list<ExecutionRecord>
     */
    private function page(string $source, int $limit, ?ExecutionIdentity $after, array $matching): array
    {
        if ($limit <= 0) {
            throw new LogicException(sprintf('The limit must be greater than zero, "%d" given.', $limit));
        }

        $query = $this->db
            ->createQuery()
            ->from($this->table)
            ->where(['source_key' => self::sourceKey($source)])
            ->andWhere($matching)
            // By the occurrence they are for, so a backlog is worked through in the order it
            // happened; by key after that, so that two tasks sharing a due time have an order at
            // all and a page continued from its last record cannot miss one of them.
            ->orderBy(['occurrence' => SORT_ASC, 'identity_key' => SORT_ASC])
            ->limit($limit);

        if (null !== $after) {
            $occurrence = self::writeDate($after->occurrence);

            $query->andWhere([
                'or',
                ['>', 'occurrence', $occurrence],
                ['and', ['occurrence' => $occurrence], ['>', 'identity_key', $after->key()]],
            ]);
        }

        $records = [];

        /** @var array<string, mixed> $row */
        foreach ($query->all() as $row) {
            $records[] = self::record($row);
        }

        return $records;
    }

    /**
     * A command of the ledger is durable when it returns, which it is not inside a transaction
     * the application opened: committing there releases a savepoint, and the planner would
     * move its checkpoint past an occurrence whose record a rollback can still take away.
     */
    private function refuseOpenTransaction(): void
    {
        if (null !== $this->db->getTransaction()) {
            throw new LogicException(
                'The ledger was called inside a transaction that is already open on its connection.'
                . ' What it writes has to be committed when it returns, so give it a connection'
                . ' of its own or call it outside the transaction.',
            );
        }
    }

    /**
     * Reads the schema outside the transaction. Read inside, it makes the transaction a reader
     * first, and SQLite fails such a writer at once with "database is locked" instead of waiting.
     */
    private function loadSchema(): void
    {
        if ($this->schemaLoaded) {
            return;
        }

        $this->db->getTableSchema($this->table);
        $this->schemaLoaded = true;
    }

    /** @return array<string, mixed>|null */
    private function row(ExecutionIdentity $identity): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = $this->db
            ->createQuery()
            ->from($this->table)
            ->where(['identity_key' => $identity->key()])
            ->one();

        return $row;
    }

    /** @param array<string, mixed> $row */
    private static function record(array $row): ExecutionRecord
    {
        return new ExecutionRecord(
            identity: new ExecutionIdentity(
                self::readText($row['source']),
                self::readText($row['task_id']),
                self::readDate(self::readText($row['occurrence'])),
            ),
            sourceRevision: self::readText($row['source_revision']),
            authority: new ExecutionAuthority(self::readText($row['authority'])),
            attempt: max(1, self::readInt($row['attempt'])),
            phase: ExecutionPhase::from(self::readText($row['phase'])),
            launch: LaunchFact::from(self::readText($row['launch'])),
            process: null === $row['process_host'] ? null : new LaunchDescription(
                self::readText($row['process_host']),
                self::readInt($row['process_pid']),
                null === $row['process_boot_id'] ? null : self::readText($row['process_boot_id']),
                null === $row['process_started_at'] ? null : self::readText($row['process_started_at']),
                null === $row['process_attempt'] ? null : max(1, self::readInt($row['process_attempt'])),
            ),
            outcome: null === $row['outcome'] ? null : ExecutionOutcome::from(self::readText($row['outcome'])),
            admittedAt: self::readDate(self::readText($row['admitted_at'])),
            recoveryDeadline: self::readDate(self::readText($row['recovery_deadline'])),
            processObservation: !self::readBool($row['observation']) ? null : new ProcessObservation(
                null === $row['observation_exit_code'] ? null : self::readInt($row['observation_exit_code']),
                null === $row['observation_signal'] ? null : self::readInt($row['observation_signal']),
            ),
            claimedAt: null === $row['claimed_at'] ? null : self::readDate(self::readText($row['claimed_at'])),
            resolvedAt: null === $row['resolved_at'] ? null : self::readDate(self::readText($row['resolved_at'])),
            mayHaveRunBefore: self::readBool($row['may_have_run_before']),
            launchedAt: null === $row['launched_at'] ? null : self::readDate(self::readText($row['launched_at'])),
            startedAt: null === $row['started_at'] ? null : self::readDate(self::readText($row['started_at'])),
        );
    }

    /**
     * Whether the table this ledger reads is there, asked of the database rather than of a
     * schema cache. Marked impure because it is asked again after a table has been created,
     * and that is the whole point of asking twice.
     *
     * @phpstan-impure
     */
    private function tableExists(): bool
    {
        return null !== $this->db->getTableSchema($this->table, true);
    }

    /**
     * Asked again after the index has been created, as the table is above.
     *
     * @phpstan-impure
     */
    private function indexExists(): bool
    {
        foreach ($this->db->getSchema()->getTableIndexes($this->table, true) as $index) {
            if ($index->name === $this->indexName()) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a source is found by. A hash rather than the name, so that which executions belong
     * to a schedule is decided by the bytes the application gave rather than by whether the
     * collation of the database happens to tell two names apart.
     */
    private static function sourceKey(string $source): string
    {
        return hash('xxh128', $source);
    }

    /**
     * What a driver returned for a boolean column: a bool on one, an integer on another, and
     * the string "f" on PostgreSQL, which a plain cast reads as true.
     */
    private static function readBool(mixed $value): bool
    {
        return match (true) {
            is_bool($value) => $value,
            is_int($value) => 0 !== $value,
            default => !in_array(self::readText($value), ['', '0', 'f', 'false'], true),
        };
    }

    /**
     * What a driver returned for a text column. A column of this table holds text or nothing,
     * and a driver is free to hand back a number for one it stored as digits.
     */
    private static function readText(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * What a driver returned for an integer column, which more than one of them answers with
     * the digits as a string.
     */
    private static function readInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function writeDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format(self::DATE_FORMAT);
    }

    private static function readDate(string $written): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $written, new DateTimeZone('UTC'));

        if (false === $date) {
            throw new RuntimeException(sprintf('The ledger holds "%s" where a date was written.', $written));
        }

        return $date;
    }
}
