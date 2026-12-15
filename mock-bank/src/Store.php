<?php

declare(strict_types=1);

namespace MockBank;

use PDO;
use Throwable;

final class Store
{
    private PDO $db;

    public function __construct(string $file)
    {
        $this->db = new PDO('sqlite:' . $file, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS payments (
                id TEXT PRIMARY KEY, order_id TEXT NOT NULL, amount INTEGER NOT NULL, currency TEXT NOT NULL,
                installments INTEGER NOT NULL, callback_url TEXT NOT NULL, state TEXT NOT NULL,
                reason TEXT NOT NULL DEFAULT "", masked_card TEXT NOT NULL DEFAULT "", card_outcome TEXT NOT NULL DEFAULT "",
                sms_tries INTEGER NOT NULL DEFAULT 0, refunded INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS idempotency (
                key TEXT PRIMARY KEY, fingerprint TEXT NOT NULL, status INTEGER NOT NULL, body TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS settings (name TEXT PRIMARY KEY, value TEXT NOT NULL);',
        );
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        // IMMEDIATE: yazma kilidi baştan alınır, aynı ödemeye gelen iki istek sıraya girer.
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->db->exec('COMMIT');

            return $result;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** @return array<string, mixed>|null */
    public function payment(string $id): ?array
    {
        return $this->row('SELECT * FROM payments WHERE id = ?', [$id]);
    }

    /** @param array<string, scalar> $payment */
    public function insertPayment(array $payment): void
    {
        $columns = array_keys($payment);
        $this->db->prepare(sprintf(
            'INSERT INTO payments (%s) VALUES (%s)',
            implode(', ', $columns),
            implode(', ', array_fill(0, count($columns), '?')),
        ))->execute(array_values($payment));
    }

    /** @param array<string, scalar> $changes */
    public function updatePayment(string $id, array $changes): void
    {
        $assignments = implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($changes)));
        $this->db->prepare("UPDATE payments SET {$assignments} WHERE id = ?")->execute([...array_values($changes), $id]);
    }

    /** @return array<string, mixed>|null */
    public function idempotentResponse(string $key): ?array
    {
        return $this->row('SELECT * FROM idempotency WHERE key = ?', [$key]);
    }

    public function rememberResponse(string $key, string $fingerprint, Response $response): void
    {
        $this->db->prepare('INSERT INTO idempotency (key, fingerprint, status, body) VALUES (?, ?, ?, ?)')
            ->execute([$key, $fingerprint, $response->status, $response->body]);
    }

    public function mode(): string
    {
        return (string) ($this->row('SELECT value FROM settings WHERE name = ?', ['mode'])['value'] ?? 'normal');
    }

    public function setMode(string $mode): void
    {
        $this->db->prepare('INSERT OR REPLACE INTO settings (name, value) VALUES (?, ?)')->execute(['mode', $mode]);
    }

    /**
     * @param list<scalar> $params
     * @return array<string, mixed>|null
     */
    private function row(string $sql, array $params): ?array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }
}
