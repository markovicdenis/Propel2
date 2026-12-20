<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Runtime\Connection;

use Override;
use PDOException;
use Propel\Runtime\Connection\Exception\ConnectionException;
use Propel\Runtime\Connection\Exception\RollbackException;
use Propel\Runtime\Connection\Exception\TransactionLostException;
use Propel\Runtime\DataFetcher\DataFetcherInterface;
use Propel\Runtime\Exception\InvalidArgumentException;
use Propel\Runtime\Propel;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function constant;
use function count;
use function defined;
use function in_array;
use function is_string;
use function sprintf;

/**
 * Wraps a Connection class, providing nested transactions and logging.
 *
 * PDO throws when a transaction is begun while one is open, and Propel relies on nested transactions. So the wrapper counts nested scopes over one driver transaction: beginTransaction() does not throw when a transaction is in progress, only the outermost commit() commits, and after a nested rollback the outer commit() throws a RollbackException.
 *
 * isInTransaction() reports the scopes the wrapper counts, inTransaction() the driver. When a nested begin, a commit or a rollback finds that the driver no longer holds the transaction, the wrapper drops its scopes, calls onTransactionStateLost() once and throws a TransactionLostException, so later work never runs in autocommit inside a scope its caller believes is atomic.
 *
 * A wrapper that cannot tell whether a transaction is still open, because the driver cannot report it or a rollback failed and left it open, is quarantined: it refuses all SQL, including statements prepared before, until the connection is replaced.
 */
class ConnectionWrapper implements ConnectionInterface, LoggerAwareInterface
{
    /**
     * Attribute to use to set whether to cache prepared statements.
     *
     * The base wrapper keeps the setting for subclasses but no longer shares statements: prepare() gives every caller a driver statement of its own, because a shared one shares its bindings and its cursor.
     */
    public const PROPEL_ATTR_CACHE_PREPARES = -1;

    /**
     * Set debug mode for all instances without instance-specific configuration.
     *
     * @var bool
     */
    public static $useDebugMode = false;

    /**
     * Instance-specific debug mode setting.
     *
     * @var bool|null
     */
    protected $useDebugModeOnInstance;

    /**
     * @var string The datasource name associated to this connection
     */
    protected $name;

    /**
     * The wrapped connection class
     *
     * @var \Propel\Runtime\Connection\ConnectionInterface|null
     */
    protected $connection;

    /**
     * The current transaction depth.
     *
     * @var int
     */
    protected $nestedTransactionCount = 0;

    /**
     * @var bool
     * Whether the final commit is possible
     * Is false if a nested transaction is rolled back
     */
    protected $isUncommitable = false;

    /**
     * A depth can be reused while a transaction callback is running. Opening another scope at that depth invalidates the callback's ownership.
     *
     * @var array<int, int> Callback ID by depth.
     */
    private array $scopeIds = [];

    private int $nextScopeId = 0;

    /**
     * Set when the wrapper lost track of the driver's transaction state: it then refuses all SQL until the connection is replaced, since only a new connection has a known state.
     */
    private bool $quarantined = false;

    /**
     * Count of queries performed.
     *
     * @var int
     */
    protected $queryCount = 0;

    /**
     * SQL code of the latest performed query.
     *
     * @var string
     */
    protected $lastExecutedQuery;

    /**
     * Cache of prepared statements (StatementWrapper) keyed by SQL, for subclasses: the base prepare() neither reads nor fills it.
     *
     * @var array<string, StatementWrapper>
     */
    protected $cachedPreparedStatements = [];

    /**
     * Whether to cache prepared statements.
     *
     * @var bool
     */
    protected $isCachePreparedStatements = false;

    /**
     * The list of methods that trigger logging.
     *
     * @var array
     */
    protected $logMethods = [
        'exec',
        'query',
        'execute',
    ];

    /**
     * Configured logger.
     *
     * @var \Psr\Log\LoggerInterface|null
     */
    protected $logger;

    /**
     * Determines if debug mode is used on this connection instance.
     *
     * @return bool
     */
    public function isInDebugMode(): bool
    {
        if ($this->useDebugModeOnInstance === null) {
            return static::$useDebugMode;
        }

        return $this->useDebugModeOnInstance;
    }

    /**
     * Creates a Connection instance.
     *
     * @param \Propel\Runtime\Connection\ConnectionInterface $connection
     */
    public function __construct(ConnectionInterface $connection)
    {
        $this->connection = $connection;
    }

    /**
     * @param string $name The datasource name associated to this connection
     *
     * @return void
     */
    public function setName(string $name): void
    {
        $this->name = $name;
    }

    /**
     * @return string|null The datasource name associated to this connection
     */
    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * @return \Propel\Runtime\Connection\ConnectionInterface|null
     */
    public function getWrappedConnection(): ?ConnectionInterface
    {
        return $this->connection;
    }

    /**
     * Gets the current transaction depth.
     *
     * @return int
     */
    public function getNestedTransactionCount(): int
    {
        return $this->nestedTransactionCount;
    }

    /**
     * Set the current transaction depth.
     *
     * @param int $v The new depth.
     *
     * @return void
     */
    protected function setNestedTransactionCount(int $v): void
    {
        if ($v === 0) {
            $this->scopeIds = [];
        }
        $this->nestedTransactionCount = $v;
    }

    /**
     * Is this PDO connection currently in-transaction?
     * This is equivalent to asking whether the current nested transaction count is greater than 0.
     *
     * @return bool
     */
    public function isInTransaction(): bool
    {
        return ($this->getNestedTransactionCount() > 0);
    }

    /**
     * Check whether the connection contains a transaction that can be committed.
     * To be used in an environment where Propelexceptions are caught.
     *
     * @return bool True if the connection is in a committable transaction
     */
    public function isCommitable(): bool
    {
        return $this->isInTransaction() && !$this->isUncommitable;
    }

    /**
     * Whether the wrapper lost track of the driver's transaction state.
     *
     * Replace the connection after an inconclusive driver probe or a rollback that left a transaction open. Quarantined wrappers reject SQL, including execution of already prepared statements.
     *
     * @return bool
     */
    public function isQuarantined(): bool
    {
        return $this->quarantined;
    }

    /**
     * Overrides PDO::beginTransaction() to prevent errors due to already-in-progress transaction.
     *
     * The outermost call begins the driver transaction and counts a scope only when the driver reports success. A nested call first checks that the driver still holds the transaction. It throws a TransactionLostException when the connection is quarantined, or when a nested call finds the transaction gone.
     *
     * @return bool
     */
    public function beginTransaction(): bool
    {
        $this->assertNotQuarantined('begin a transaction');

        if ($this->nestedTransactionCount > 0) {
            $this->assertTransactionStillOpen('begin a nested transaction');
            $this->nestedTransactionCount++;
            unset($this->scopeIds[$this->nestedTransactionCount]);

            return true;
        }

        $timer = QueryProfile::start();
        try {
            $started = $this->connection->beginTransaction();
        } finally {
            $timer?->finish('BEGIN');
        }
        if (!$started) {
            return false;
        }
        $this->isUncommitable = false;
        $this->nestedTransactionCount = 1;
        $this->scopeIds = [];
        $this->logTransaction('Begin transaction');

        return true;
    }

    /**
     * Overrides PDO::commit() to only commit the transaction if we are in the outermost
     * transaction nesting level.
     *
     * With no scope open it does nothing and returns true: it never commits a transaction begun outside the wrapper. When the driver fails to commit, a transaction it still holds stays open for a rollback and can no longer commit, and a transaction it no longer holds is dropped. Either way the failure surfaces: a failed commit is no proof of a rollback. It throws a TransactionLostException when the connection is quarantined or the transaction is gone.
     *
     * @throws \Propel\Runtime\Connection\Exception\RollbackException When a nested transaction was rolled back, or an earlier commit failed.
     *
     * @return bool
     */
    public function commit(): bool
    {
        $this->assertNotQuarantined('commit');

        if ($this->nestedTransactionCount === 0) {
            return true;
        }
        $this->assertTransactionStillOpen('commit');
        if ($this->nestedTransactionCount > 1) {
            $this->nestedTransactionCount--;

            return true;
        }
        if ($this->isUncommitable) {
            throw new RollbackException('Cannot commit because a nested transaction was rolled back or an earlier commit failed');
        }

        $timer = QueryProfile::start();
        try {
            $committed = $this->connection->commit();
        } catch (Throwable $e) {
            $this->settleFailedCommit();

            throw $e;
        } finally {
            $timer?->finish('COMMIT');
        }
        if (!$committed) {
            $this->settleFailedCommit();

            return false;
        }
        $this->nestedTransactionCount = 0;
        $this->logTransaction('Commit transaction');

        return true;
    }

    /**
     * Overrides PDO::rollBack() to only rollback the transaction if we are in the outermost
     * transaction nesting level
     *
     * With no scope open it does nothing and returns true, so cleanup code can always call it. It throws a TransactionLostException when the transaction is gone: its work may have been committed.
     *
     * @return bool Whether operation was successful.
     */
    public function rollBack(): bool
    {
        if ($this->nestedTransactionCount === 0) {
            return true;
        }
        $this->assertTransactionStillOpen('roll back');
        if ($this->nestedTransactionCount > 1) {
            $this->isUncommitable = true;
            $this->nestedTransactionCount--;

            return true;
        }
        if (!$this->rollBackDriverTransaction()) {
            return false;
        }
        $this->logTransaction('Rollback transaction');

        return true;
    }

    /**
     * Rollback the whole transaction, even if this is a nested rollback
     * and reset the nested transaction count to 0.
     *
     * With no scope open it does nothing and returns true. It throws a TransactionLostException when the transaction is gone: its work may have been committed.
     *
     * @return bool Whether operation was successful.
     */
    public function forceRollBack(): bool
    {
        if ($this->nestedTransactionCount === 0) {
            return true;
        }
        $this->assertTransactionStillOpen('roll back');
        if (!$this->rollBackDriverTransaction()) {
            return false;
        }
        $this->logTransaction('Rollback transaction');

        return true;
    }

    /**
     * Runs the callable in a transaction scope of its own: commits the scope when the callable returns, and rolls it back, with any scope the callable left open in it, when the callable throws.
     *
     * The callable may close its own scope, and then this call commits nothing. It must not leave a nested scope open: this call then rolls back its scope and the ones left in it, and throws. A scope the callable opens at the same depth after closing its own is not this call's, and neither is anything after the wrapper lost the transaction: this call then commits or rolls back nothing, and throws a TransactionLostException if the callable returned. A failed rollback does not replace the callable's error: it is logged as a warning.
     *
     * @template TResult
     *
     * @param callable(): TResult $callable
     *
     * @throws \Propel\Runtime\Connection\Exception\ConnectionException When the transaction cannot begin or commit, the callable left a nested scope open, or the transaction was lost or replaced while the callable ran.
     * @throws Throwable The callable's error, after its scope was rolled back.
     *
     * @return TResult
     */
    #[Override]
    public function transaction(callable $callable): mixed
    {
        if (!$this->beginTransaction()) {
            throw new ConnectionException(sprintf('Could not begin a transaction on %s.', $this->describeConnection()));
        }
        $depth = $this->nestedTransactionCount;
        $scopeId = ++$this->nextScopeId;
        $this->scopeIds[$depth] = $scopeId;

        try {
            $result = $callable();

            if (!$this->ownsScope($depth, $scopeId)) {
                throw new TransactionLostException(sprintf('The callback lost ownership of its transaction on %s. The commit outcome is unknown.', $this->describeConnection()));
            }
            if ($this->nestedTransactionCount > $depth) {
                throw new ConnectionException(sprintf('The callback left nested transactions open on %s.', $this->describeConnection()));
            }
            if ($this->nestedTransactionCount === $depth && !$this->commit()) {
                throw new ConnectionException(sprintf('Could not commit the transaction on %s.', $this->describeConnection()));
            }

            return $result;
        } catch (Throwable $e) {
            $this->rollBackScope($depth, $scopeId);

            throw $e;
        } finally {
            unset($this->scopeIds[$depth]);
        }
    }

    /**
     * Called once each time the wrapper drops a transaction it lost track of, after it reset the depth and the rollback-only flag, and before it throws.
     *
     * Override it to drop state tied to the lost transaction, such as callbacks queued for its commit. It must not throw.
     *
     * @return void
     */
    protected function onTransactionStateLost(): void
    {
    }

    /**
     * Throws when the wrapper is quarantined. Public so that the statements it prepared refuse to run as well.
     *
     * @param string $operation What the caller was about to do, for the message.
     *
     * @throws \Propel\Runtime\Connection\Exception\TransactionLostException When the wrapper is quarantined.
     *
     * @return void
     */
    public function assertNotQuarantined(string $operation): void
    {
        if ($this->quarantined) {
            throw new TransactionLostException(sprintf('Cannot %s on %s: it lost track of its transaction state, so it must be replaced.', $operation, $this->describeConnection()));
        }
    }

    /**
     * Checks that the driver still holds the transaction the wrapper counts scopes for, and drops the scopes when it does not.
     *
     * @param string $operation
     *
     * @throws \Propel\Runtime\Connection\Exception\TransactionLostException
     *
     * @return void
     */
    private function assertTransactionStillOpen(string $operation): void
    {
        try {
            $open = $this->inTransaction();
        } catch (Throwable $e) {
            $this->quarantine();

            throw new TransactionLostException(sprintf('Cannot %s on %s: the driver could not report its transaction state, so the connection must be replaced.', $operation, $this->describeConnection()), 0, $e);
        }
        if (!$open) {
            $this->transactionStateLost();

            throw new TransactionLostException(sprintf('Cannot %s on %s: the driver no longer holds the transaction, so its work may or may not have been committed.', $operation, $this->describeConnection()));
        }
    }

    /**
     * Rolls back the driver transaction and drops every scope. The callers log the rollback: log() filters on the name of the method that calls it.
     *
     * A failed rollback that leaves the transaction open, or that leaves its state unknown, quarantines the connection: no scope remains that could clean it up.
     *
     * @throws Throwable The driver's error, after the scopes were dropped.
     *
     * @return bool
     */
    private function rollBackDriverTransaction(): bool
    {
        $timer = QueryProfile::start();
        try {
            $rolledBack = $this->connection->rollBack();
        } catch (Throwable $e) {
            $this->settleFailedRollBack();

            throw $e;
        } finally {
            $timer?->finish('ROLLBACK');
        }
        if (!$rolledBack) {
            $this->settleFailedRollBack();

            return false;
        }
        $this->nestedTransactionCount = 0;

        return true;
    }

    /**
     * After the driver failed to commit: a transaction it still holds stays open for a rollback and can no longer commit, a vanished one is dropped, and a connection that cannot tell is quarantined.
     *
     * @return void
     */
    private function settleFailedCommit(): void
    {
        try {
            $open = $this->inTransaction();
        } catch (Throwable) {
            $this->quarantine();

            return;
        }
        if ($open) {
            $this->isUncommitable = true;

            return;
        }
        $this->transactionStateLost();
    }

    /**
     * After the driver failed to roll back: a vanished transaction is dropped, and one it still holds or cannot report on quarantines the connection.
     *
     * @return void
     */
    private function settleFailedRollBack(): void
    {
        try {
            $open = $this->inTransaction();
        } catch (Throwable) {
            $open = true;
        }
        if ($open) {
            $this->quarantine();

            return;
        }
        $this->transactionStateLost();
    }

    /**
     * @return bool
     */
    private function ownsScope(int $depth, int $scopeId): bool
    {
        return ($this->scopeIds[$depth] ?? null) === $scopeId;
    }

    /**
     * @return void
     */
    private function rollBackScope(int $depth, int $scopeId): void
    {
        while ($this->nestedTransactionCount >= $depth && $this->ownsScope($depth, $scopeId)) {
            $depthBefore = $this->nestedTransactionCount;
            try {
                if (!$this->rollBack() || $this->nestedTransactionCount >= $depthBefore) {
                    throw new ConnectionException('Rollback did not close the scope.');
                }
            } catch (Throwable $e) {
                $this->logTransaction('Rolling back the transaction failed', $e);

                return;
            }
        }
    }

    /**
     * @return void
     */
    private function logTransaction(string $message, ?Throwable $failure = null): void
    {
        try {
            if ($failure !== null) {
                $this->getLogger()->warning(sprintf('%s on %s: %s', $message, $this->describeConnection(), $failure->getMessage()), ['exception' => $failure]);
            } elseif ($this->isInDebugMode()) {
                $this->log($message);
            }
        } catch (Throwable) {
            // Diagnostics must never change a transaction outcome or mask the original exception.
        }
    }

    /**
     * @return void
     */
    private function quarantine(): void
    {
        $this->quarantined = true;
        $this->transactionStateLost();
    }

    /**
     * @return void
     */
    private function transactionStateLost(): void
    {
        $this->nestedTransactionCount = 0;
        $this->isUncommitable = false;
        $this->scopeIds = [];
        $this->onTransactionStateLost();
    }

    /**
     * @return string
     */
    private function describeConnection(): string
    {
        $name = $this->getName();

        return $name === null ? 'the connection' : sprintf('connection "%s"', $name);
    }

    /**
     * Checks if inside a transaction.
     *
     * @return bool TRUE if a transaction is currently active, and FALSE if not.
     */
    public function inTransaction(): bool
    {
        return $this->connection->inTransaction();
    }

    /**
     * Retrieve a database connection attribute.
     *
     * @param int $attribute The name of the attribute to retrieve,
     *                          e.g. PDO::ATTR_AUTOCOMMIT
     *
     * @return mixed A successful call returns the value of the requested attribute.
     *               An unsuccessful call returns null.
     */
    public function getAttribute(int $attribute)
    {
        switch ($attribute) {
            case self::PROPEL_ATTR_CACHE_PREPARES:
                return $this->isCachePreparedStatements;
            default:
                return $this->connection->getAttribute($attribute);
        }
    }

    /**
     * Set an attribute.
     *
     * @param string|int $attribute The attribute name, or the constant name containing the attribute name (e.g. 'PDO::ATTR_CASE')
     * @param mixed $value
     *
     * @throws \Propel\Runtime\Exception\InvalidArgumentException
     *
     * @return bool
     */
    public function setAttribute($attribute, $value): bool
    {
        if (is_string($attribute)) {
            if (strpos($attribute, '::') === false) {
                if (defined('\PDO::' . $attribute)) {
                    $attribute = '\PDO::' . $attribute;
                } else {
                    $attribute = self::class . '::' . $attribute;
                }
            }
            if (!defined($attribute)) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid connection option/attribute name specified: "%s"',
                    $attribute,
                ));
            }
            $attribute = constant($attribute);
        }
        switch ($attribute) {
            case self::PROPEL_ATTR_CACHE_PREPARES:
                $this->isCachePreparedStatements = $value;

                break;
            default:
                $this->connection->setAttribute($attribute, $value);
        }

        return true;
    }

    /**
     * Prepares a statement for execution and returns a statement object.
     *
     * Overrides PDO::prepare() in order to add logging and query counting if logging is true.
     *
     * Every call prepares a driver statement of its own, with PROPEL_ATTR_CACHE_PREPARES set or not: two callers that prepare the same SQL must not overwrite each other's bindings or reset each other's cursor.
     *
     * @param string $statement This must be a valid SQL statement for the target database server.
     * @param array $driverOptions One $array or more key => value pairs to set attribute values
     *                               for the PDOStatement object that this method returns.
     *
     * @return \Propel\Runtime\Connection\StatementInterface|false
     */
    public function prepare(string $statement, array $driverOptions = [])
    {
        $this->assertNotQuarantined('prepare a statement');
        $statementWrapper = $this->createStatementWrapper($statement);
        $statementWrapper->prepare($driverOptions);

        if ($this->isInDebugMode()) {
            $this->log($statement);
        }

        return $statementWrapper;
    }

    /**
     * @inheritDoc
     */
    public function exec($statement): int
    {
        $this->assertNotQuarantined('execute SQL');
        $timer = QueryProfile::start();
        try {
            if ($this->isInDebugMode()) {
                $callback = $this->getWrappedConnection()->exec(...);

                return $this->callUserFunctionWithLogging($callback, [$statement], $statement);
            }

            return $this->connection->exec($statement);
        } finally {
            $timer?->finish($statement);
        }
    }

    /**
     * Executes an SQL statement and returns a Propel data fetcher.
     *
     * ConnectionWrapper normalizes query() to Propel's DataFetcherInterface
     * rather than exposing PDO's fetch-mode overloads.
     *
     * @param string $statement The SQL statement to prepare and execute.
     *                          Data inside the query should be properly escaped.
     *
     * @return \Propel\Runtime\DataFetcher\DataFetcherInterface
     */
    public function query(string $statement): DataFetcherInterface
    {
        $this->assertNotQuarantined('query');
        $statementWrapper = $this->createStatementWrapper($statement);

        return $statementWrapper->query();
    }

    /**
     * Run a query callback and log the SQL statement.
     *
     * This method ensures, that the statement is logged, even if an error occures, and that the
     * query is logged after it was run. The latter is necessary for profiling to work.
     *
     * @param callable $callback
     * @param array|null $args
     * @param string $sqlForLog Logged SQL query
     *
     * @return mixed
     */
    public function callUserFunctionWithLogging(callable $callback, ?array $args, string $sqlForLog)
    {
        if ($args === null) {
            $args = [];
        }
        $pdoException = null;
        $return = null;

        try {
            $return = $callback(...$args);
        } catch (PDOException $e) {
            $pdoException = $e;
        }

        // For profiling to work, $this->log() needs to be run after the query was executed
        $this->log($sqlForLog);
        $this->setLastExecutedQuery($sqlForLog);
        $this->incrementQueryCount();

        if ($pdoException !== null) {
            throw $pdoException;
        }

        return $return;
    }

    /**
     * Quotes a string for use in a query.
     *
     * Places quotes around the input string (if required) and escapes special
     * characters within the input string, using a quoting style appropriate to
     * the underlying driver.
     *
     * @param string $string The string to be quoted.
     * @param int $parameterType Provides a data type hint for drivers that
     *                               have alternate quoting styles.
     *
     * @return string A quoted string that is theoretically safe to pass into an
     *                SQL statement. Returns FALSE if the driver does not support
     *                quoting in this way.
     */
    public function quote(string $string, int $parameterType = 2): string
    {
        return $this->connection->quote($string, $parameterType);
    }

    /**
     * @inheritDoc
     */
    public function getSingleDataFetcher($data): DataFetcherInterface
    {
        return $this->connection->getSingleDataFetcher($data);
    }

    /**
     * @inheritDoc
     */
    public function getDataFetcher($data): DataFetcherInterface
    {
        return $this->connection->getDataFetcher($data);
    }

    /**
     * Creates a wrapper for the Statement object.
     *
     * @param string $sql A valid SQL statement
     *
     * @return \Propel\Runtime\Connection\StatementWrapper
     */
    protected function createStatementWrapper(string $sql): StatementWrapper
    {
        return new StatementWrapper($sql, $this);
    }

    /**
     * Returns the ID of the last inserted row or sequence value.
     *
     * Returns the ID of the last inserted row, or the last value from a sequence
     * object, depending on the underlying driver. For example, PDO_PGSQL()
     * requires you to specify the name of a sequence object for the name parameter.
     *
     * @param string|null $name Name of the sequence object from which the ID should be
     *                     returned.
     *
     * @return string|int|false If a sequence name was not specified for the name parameter,
     *                returns a string representing the row ID of the last row that was
     *                inserted into the database.
     *                If a sequence name was specified for the name parameter, returns
     *                a string representing the last value retrieved from the specified
     *                sequence object.
     */
    public function lastInsertId(?string $name = null)
    {
        return $this->connection->lastInsertId($name);
    }

    /**
     * Clears any stored prepared statements for this connection.
     *
     * @return void
     */
    public function clearStatementCache(): void
    {
        $this->cachedPreparedStatements = [];
    }

    /**
     * Returns the number of queries this DebugPDO instance has performed on the database connection.
     *
     * When using DebugPDOStatement as the statement class, any queries by DebugPDOStatement instances
     * are counted as well.
     *
     * @return int
     */
    public function getQueryCount(): int
    {
        return $this->queryCount;
    }

    /**
     * Increments the number of queries performed by this DebugPDO instance.
     *
     * Returns the original number of queries (ie the value of $this->queryCount before calling this method).
     *
     * @return void
     */
    public function incrementQueryCount(): void
    {
        $this->queryCount++;
    }

    /**
     * Get the SQL code for the latest query executed by Propel
     *
     * @return string Executable SQL code
     */
    public function getLastExecutedQuery(): string
    {
        return $this->lastExecutedQuery;
    }

    /**
     * Set the SQL code for the latest query executed by Propel
     *
     * @param string $query Executable SQL code
     *
     * @return void
     */
    public function setLastExecutedQuery(string $query): void
    {
        $this->lastExecutedQuery = $query;
    }

    /**
     * Enable or disable the query debug features
     *
     * @param bool|null $value True to enable debug (default), false to disable it, null to use mode from class
     *
     * @return void
     */
    public function useDebug(?bool $value = true): void
    {
        if (!$value) {
            // reset query logging
            $this->setLastExecutedQuery('');
            $this->queryCount = 0;
        }
        $this->clearStatementCache();
        $this->useDebugModeOnInstance = $value;
    }

    /**
     * @param array $logMethods
     *
     * @return void
     */
    public function setLogMethods(array $logMethods): void
    {
        $this->logMethods = $logMethods;
    }

    /**
     * @return array
     */
    public function getLogMethods(): array
    {
        return $this->logMethods;
    }

    /**
     * @param string $methodName
     *
     * @return bool
     */
    protected function isLogEnabledForMethod(string $methodName): bool
    {
        return in_array($methodName, $this->getLogMethods(), true);
    }

    /**
     * @param \Psr\Log\LoggerInterface $logger
     *
     * @return void
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * Gets the logger to use for this connection.
     * If no logger was set, returns the default logger from the Service Container.
     *
     * @return \Psr\Log\LoggerInterface A logger.
     */
    public function getLogger(): LoggerInterface
    {
        if ($this->logger === null) {
            return Propel::getServiceContainer()->getLogger($this->getName());
        }

        return $this->logger;
    }

    /**
     * Logs the method call or the executed SQL statement.
     *
     * @param string $msg Message to log.
     *
     * @return void
     */
    public function log(string $msg): void
    {
        $backtrace = debug_backtrace();
        if (!isset($backtrace[1]['function'])) {
            return;
        }

        $i = 1;
        $stackSize = count($backtrace);
        do {
            $callingMethod = $backtrace[$i]['function'];
            $i++;
        } while (in_array($callingMethod, ['log', 'logTransaction', 'callUserFunctionWithLogging'], true) && $i < $stackSize);

        if (!$msg || !$this->isLogEnabledForMethod($callingMethod)) {
            return;
        }

        $this->getLogger()->info($msg);
    }

    /**
     * Forward any call to a method not found to the wrapped connection.
     *
     * @param string $method
     * @param mixed $args
     *
     * @return mixed
     */
    public function __call(string $method, $args)
    {
        $this->assertNotQuarantined($method);

        return $this->connection->$method(...$args);
    }

    /**
     * @return bool
     */
    public function createFunction(
        string $functionName,
        callable $callback,
        int $numArgs = -1,
        int $flags = 0,
    ): bool {
        return $this->connection->createFunction($functionName, $callback, $numArgs, $flags);
    }
}
