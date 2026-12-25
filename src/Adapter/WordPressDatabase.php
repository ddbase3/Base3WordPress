<?php declare(strict_types=1);

namespace Base3\Base3WordPress\Adapter;

use Base3\CoreFoundation\Database\Base\AbstractDatabase;
use RuntimeException;

/** Independent SQL connection to the *existing* WordPress MariaDB database.
 * WordPress's $wpdb connection is not closed or transaction-managed by BASE3.
 */
final class WordPressDatabase extends AbstractDatabase {

	private const LOST_CONNECTION_CODES = [2006, 2013, 2055, 4031];
	private const PROBE_IDLE_SECONDS = 1.0;

	private ?\mysqli $connection = null;
	private bool $transactionActive = false;
	private float $lastActivity = 0.0;
	private int $affected = 0;
	private int|string $insertId = 0;
	private int $lastCode = 0;
	private string $lastMessage = '';

	public function connect(): void {
		if ($this->connection !== null) {
			if ($this->transactionActive || $this->connectionScopeDepth > 0) return;
			if (hrtime(true) / 1e9 - $this->lastActivity < self::PROBE_IDLE_SECONDS) return;
			if ($this->probeConnection()) return;
		}
		if ($this->transactionActive || $this->connectionScopeDepth > 0) {
			throw new RuntimeException('Pinned WordPress database connection was lost.');
		}
		if (!extension_loaded('mysqli')) throw new RuntimeException('The mysqli PHP extension is required for BASE3 WordPress database access.');
		$hostSpec = (string) DB_HOST;
		$host = $hostSpec;
		$port = 3306;
		$socket = null;
		if (preg_match('/^(.+?):([0-9]+)$/', $hostSpec, $matches)) {
			$host = $matches[1]; $port = (int) $matches[2];
		} elseif (preg_match('/^(.+?):(\/.*)$/', $hostSpec, $matches)) {
			$host = $matches[1]; $socket = $matches[2];
		}
		try {
			$connection = new \mysqli($host, DB_USER, DB_PASSWORD, DB_NAME, $port, $socket);
			if ($connection->connect_errno !== 0) {
				throw new RuntimeException('BASE3 WordPress database connection failed.', $connection->connect_errno);
			}
			$this->connection = $connection;
			if (!$connection->set_charset('utf8mb4')) throw new RuntimeException('Failed to set BASE3 database charset.', $connection->errno);
			$this->lastActivity = hrtime(true) / 1e9;
			$this->clearError();
		} catch (\Throwable $error) {
			$this->rememberError($error, $this->connection);
			$this->invalidateConnection();
			throw $error;
		}
	}

	public function connected(): bool { return $this->connection !== null; }

	public function disconnect(): void {
		if ($this->connectionScopeDepth > 0) throw new RuntimeException('Cannot close a scoped WordPress database connection.');
		$this->invalidateConnection();
		$this->transactionActive = false;
	}

	/** @inheritDoc */
	public function withConnectionScope(callable $work): mixed {
		return $this->runConnectionScope($work);
	}

	public function beginTransaction(): void {
		if ($this->transactionActive) throw new RuntimeException('Nested BASE3 database transactions are not supported.');
		$this->connect();
		$this->runOperation(static fn(\mysqli $db) => $db->begin_transaction(), 'begin transaction');
		$this->transactionActive = true;
	}

	public function commit(): void {
		// No connection establishment or replay when finishing a transaction.
		if (!$this->transactionActive) throw new RuntimeException('No BASE3 database transaction is active.');
		$this->runOperation(static fn(\mysqli $db) => $db->commit(), 'commit');
		$this->transactionActive = false;
	}

	public function rollback(): void {
		if (!$this->transactionActive) throw new RuntimeException('No BASE3 database transaction is active.');
		try {
			$this->runOperation(static fn(\mysqli $db) => $db->rollback(), 'rollback');
		} catch (\Throwable $error) {
			// This connection is owned by BASE3; do not keep an uncertain transaction.
			$this->invalidateConnection();
			throw $error;
		} finally {
			$this->transactionActive = false;
		}
	}

	public function nonQuery(string $query): void {
		$this->exec($query);
		$this->affected = $this->connection->affected_rows;
		$this->insertId = $this->connection->insert_id;
	}

	public function scalarQuery(string $query): mixed {
		$rows = $this->multiQuery($query);
		return $rows === [] ? null : (array_values($rows[0])[0] ?? null);
	}

	public function singleQuery(string $query): ?array {
		$rows = $this->multiQuery($query);
		return $rows[0] ?? null;
	}

	public function &listQuery(string $query): array {
		$rows = $this->multiQuery($query);
		$list = array_map(static fn(array $row) => array_values($row)[0] ?? null, $rows);
		return $list;
	}

	public function &multiQuery(string $query): array {
		$result = $this->exec($query);
		if (!$result instanceof \mysqli_result) throw new RuntimeException('BASE3 query returned no result set.');
		try {
			$rows = $result->fetch_all(MYSQLI_ASSOC);
		} finally {
			$result->free();
		}
		return $rows;
	}

	public function affectedRows(): int { return $this->affected; }
	public function insertId(): int|string { return $this->insertId; }
	public function escape(string $str): string {
		$this->connect();
		return $this->connection->real_escape_string($str);
	}
	public function isError(): bool { return $this->lastMessage !== ''; }
	public function errorNumber(): int { return $this->lastCode; }
	public function errorMessage(): string { return $this->lastMessage; }

	/** Read-only liveness probe, separate from application statement metadata. */
	private function probeConnection(): bool {
		$connection = $this->connection;
		try {
			$result = $connection->query('SELECT 1');
			if (!$result instanceof \mysqli_result) {
				throw new RuntimeException('WordPress database connection probe failed: ' . $connection->error, $connection->errno);
			}
			$result->free();
			$this->lastActivity = hrtime(true) / 1e9;
			return true;
		} catch (\Throwable $error) {
			$this->rememberError($error, $connection);
			if (!$this->isConnectionLoss()) throw $error;
			$this->invalidateConnection();
			return false;
		}
	}

	private function invalidateConnection(): void {
		$connection = $this->connection;
		$this->connection = null;
		if ($connection !== null) $connection->close();
	}

	/** Dispatch exactly once; a failed write may have taken effect on the server. */
	private function exec(string $query): \mysqli_result|bool {
		$this->connect();
		$this->clearError();
		$this->affected = 0;
		$this->insertId = 0;
		$connection = $this->connection;
		try {
			$result = $connection->query($query);
			if ($result === false) throw new RuntimeException($connection->error, $connection->errno);
			$this->lastActivity = hrtime(true) / 1e9;
			return $result;
		} catch (\Throwable $error) {
			$this->rememberError($error, $connection);
			if ($this->isConnectionLoss()) $this->invalidateConnection();
			throw $error;
		}
	}

	private function runOperation(callable $callback, string $name): void {
		$connection = $this->connection;
		if ($connection === null) throw new RuntimeException('Original WordPress transaction connection is unavailable.');
		$this->clearError();
		try {
			if (!$callback($connection)) throw new RuntimeException('BASE3 database ' . $name . ' failed: ' . $connection->error, $connection->errno);
			$this->lastActivity = hrtime(true) / 1e9;
		} catch (\Throwable $error) {
			$this->rememberError($error, $connection);
			if ($this->isConnectionLoss()) $this->invalidateConnection();
			throw $error;
		}
	}

	private function isConnectionLoss(): bool {
		return in_array($this->lastCode, self::LOST_CONNECTION_CODES, true);
	}

	private function clearError(): void { $this->lastCode = 0; $this->lastMessage = ''; }
	private function rememberError(\Throwable $error, ?\mysqli $connection): void {
		$this->lastCode = (int) $error->getCode();
		if ($this->lastCode === 0 && $connection !== null) $this->lastCode = $connection->errno;
		$this->lastMessage = $error->getMessage();
	}
}
