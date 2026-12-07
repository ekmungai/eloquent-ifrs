<?php

namespace IFRS\Support;

use Illuminate\Database\Connection;

/**
 * Database edit history also covers query-builder updates, bulk writes and rollbacks.
 */
final class AccountingAuditTrail
{
    private const TABLES = [
        'entities', 'currencies', 'accounts', 'categories', 'balances', 'transactions', 'line_items', 'ledgers',
        'reporting_periods', 'vats', 'applied_vats', 'exchange_rates', 'closing_rates',
        'closing_transactions', 'assignments', 'gst_documents', 'gst_rates',
    ];

    private const OPERATIONS = ['INSERT' => 'NEW', 'UPDATE' => 'NEW', 'DELETE' => 'OLD'];

    private string $auditTable;
    private string $driver;

    public function __construct(private Connection $connection, private string $prefix)
    {
        $this->auditTable = $connection->getQueryGrammar()->wrapTable($prefix . 'accounting_audit_entries');
        $this->driver = $connection->getDriverName();
    }

    public function install(): void
    {
        if (!in_array($this->driver, ['sqlite', 'mysql', 'mariadb', 'pgsql'], true)) {
            return;
        }
        foreach (self::TABLES as $name) {
            $columns = $this->connection->getSchemaBuilder()->getColumnListing($this->prefix . $name);
            foreach (self::OPERATIONS as $operation => $record) {
                $this->installSourceTrigger($name, $columns, $operation, $record);
            }
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            $trigger = $this->trigger('accounting_audit_entries', $operation);
            $this->createTrigger(
                $trigger,
                $this->auditTable,
                'BEFORE',
                $operation,
                match ($this->driver) {
                    'sqlite' => "SELECT RAISE(ABORT, 'Accounting audit entries are append-only')",
                    'pgsql' => "RAISE EXCEPTION 'Accounting audit entries are append-only'",
                    default => "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accounting audit entries are append-only'",
                }
            );
        }
    }

    public function uninstall(): void
    {
        if (!in_array($this->driver, ['sqlite', 'mysql', 'mariadb', 'pgsql'], true)) {
            return;
        }
        foreach ([...self::TABLES, 'accounting_audit_entries'] as $name) {
            $operations = $name === 'accounting_audit_entries' ? ['UPDATE', 'DELETE'] : array_keys(self::OPERATIONS);
            foreach ($operations as $operation) {
                $trigger = $this->trigger($name, $operation);
                $on = $this->driver === 'pgsql' ? ' ON ' . $this->table($name) : '';
                $this->connection->unprepared("DROP TRIGGER IF EXISTS $trigger$on");
                if ($this->driver === 'pgsql') {
                    $this->connection->unprepared("DROP FUNCTION IF EXISTS {$trigger}_fn()");
                }
            }
        }
    }

    private function installSourceTrigger(string $name, array $columns, string $operation, string $record): void
    {
        $entity = match (true) {
            in_array('entity_id', $columns, true) => "$record.entity_id",
            $name === 'entities' => "$record.id",
            $name === 'applied_vats' => "(SELECT entity_id FROM {$this->table('line_items')} WHERE id = $record.line_item_id)",
            default => 'NULL',
        };
        $before = $operation === 'INSERT' ? 'NULL' : $this->snapshot('OLD', $columns);
        $after = $operation === 'DELETE' ? 'NULL' : $this->snapshot('NEW', $columns);
        $now = match ($this->driver) {
            'sqlite' => "STRFTIME('%Y-%m-%d %H:%M:%f', 'now')",
            'pgsql' => "CLOCK_TIMESTAMP() AT TIME ZONE 'UTC'",
            default => 'UTC_TIMESTAMP(6)',
        };
        $sql = "INSERT INTO $this->auditTable
            (entity_id, record_table, record_id, operation, changed_at, before_values, after_values)
            VALUES ($entity, '$name', $record.id, '$operation', $now, $before, $after)";
        $this->createTrigger($this->trigger($name, $operation), $this->table($name), 'AFTER', $operation, $sql);
    }

    private function createTrigger(string $trigger, string $table, string $when, string $operation, string $sql): void
    {
        if ($this->driver === 'pgsql') {
            $this->connection->unprepared(
                "CREATE FUNCTION {$trigger}_fn() RETURNS trigger LANGUAGE plpgsql
                AS \$audit\$ BEGIN $sql; RETURN NULL; END; \$audit\$"
            );
            $this->connection->unprepared(
                "CREATE TRIGGER $trigger $when $operation ON $table FOR EACH ROW EXECUTE FUNCTION {$trigger}_fn()"
            );
            return;
        }

        $this->connection->unprepared("CREATE TRIGGER $trigger $when $operation ON $table FOR EACH ROW BEGIN $sql; END");
    }

    private function snapshot(string $record, array $columns): string
    {
        if ($this->driver === 'pgsql') {
            return "row_to_json($record)";
        }
        $grammar = $this->connection->getQueryGrammar();
        $pairs = array_map(
            static fn (string $column): string => "'" . str_replace("'", "''", $column) . "', $record." . $grammar->wrap($column),
            $columns
        );

        return 'JSON_OBJECT(' . implode(', ', $pairs) . ')';
    }

    private function table(string $name): string
    {
        return $this->connection->getQueryGrammar()->wrapTable($this->prefix . $name);
    }

    private function trigger(string $name, string $operation): string
    {
        return 'ifrs_audit_' . substr(hash('sha256', $this->connection->getTablePrefix() . $this->prefix . $name), 0, 16)
            . '_' . strtolower($operation);
    }
}
