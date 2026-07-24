<?php

declare(strict_types=1);

use FoxyDB\Client;
use FoxyDB\Exception\FoxyException;
use FoxyDB\QueryResult;
use FoxyDB\TlsOptions;
use FoxyDB\Value\BinaryValue;

require_once __DIR__ . '/../foxydb/Autoloader.php';

$config = require dirname(__DIR__) . '/config/config.php';
session_name('myfoxydb');
session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);

function h(mixed $value): string
{
    if ($value instanceof BinaryValue) return '[binary ' . $value->length() . ' bytes]';
    if ($value === null) return '<span class="null">NULL</span>';
    if (is_bool($value)) $value = $value ? 'true' : 'false';
    if (is_array($value) || is_object($value)) $value = json_encode($value, JSON_UNESCAPED_SLASHES);
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function hv(mixed $value): string
{
    if ($value instanceof BinaryValue) return bin2hex($value->bytes);
    if ($value === null) return '';
    if (is_bool($value)) return $value ? '1' : '0';
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function verify_csrf(): void
{
    $token = $_POST['csrf'] ?? '';
    if (!is_string($token) || !hash_equals((string) ($_SESSION['csrf'] ?? ''), $token)) {
        throw new RuntimeException('The form token expired. Reload the page and try again.');
    }
}

function redirect(string $url = 'index.php'): never
{
    header('Location: ' . $url);
    exit;
}

function flash(string $message, string $type = 'success'): void
{
    $_SESSION['flash'][] = compact('message', 'type');
}

function flashes(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

function connect_foxy(array $settings): Client
{
    return Client::connect(
        host: (string) $settings['host'],
        port: (int) $settings['port'],
        username: (string) $settings['username'],
        password: (string) $settings['password'],
        timeoutSeconds: (float) ($settings['timeout'] ?? 10),
        maximumResultRows: (int) ($settings['result_rows'] ?? 1000),
        tlsOptions: new TlsOptions(
            mode: (string) $settings['ssl_mode'],
            caFile: empty($settings['ssl_ca']) ? null : (string) $settings['ssl_ca'],
        ),
    );
}

function active_connection(array $config): ?Client
{
    if (!is_array($_SESSION['connection'] ?? null)) return null;
    return connect_foxy(array_merge([
        'timeout' => (float) $config['timeout'],
        'result_rows' => (int) $config['result_rows'],
    ], $_SESSION['connection']));
}

function error_message(Throwable $exception): string
{
    return $exception instanceof FoxyException
        ? $exception->getMessage() . ' [' . $exception->errorCode . ']'
        : $exception->getMessage();
}

function valid_identifier(string $identifier): bool
{
    return preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $identifier) === 1;
}

function require_identifier(mixed $value, string $label): string
{
    $identifier = is_string($value) ? $value : '';
    if (!valid_identifier($identifier)) {
        throw new RuntimeException("{$label} must start with a letter or underscore and contain at most 64 letters, numbers, or underscores.");
    }
    return strtolower($identifier);
}

function quote_identifier(string $identifier): string
{
    return '`' . str_replace('`', '``', require_identifier($identifier, 'Identifier')) . '`';
}

function context_url(string $page = 'server', ?string $database = null, ?string $table = null, array $extra = []): string
{
    $query = ['page' => $page];
    if ($database !== null) $query['db'] = $database;
    if ($table !== null) $query['table'] = $table;
    return 'index.php?' . http_build_query(array_merge($query, $extra));
}

function context_database(): ?string
{
    $value = $_GET['db'] ?? $_POST['db'] ?? null;
    return is_string($value) && valid_identifier($value) ? strtolower($value) : null;
}

function context_table(): ?string
{
    $value = $_GET['table'] ?? $_POST['table'] ?? null;
    return is_string($value) && valid_identifier($value) ? strtolower($value) : null;
}

function query_rows(Client $db, string $sql, array $parameters = []): array
{
    $result = $db->query($sql, $parameters);
    return [$result->columns, $result->rows, $result];
}

function table_schema(Client $db, string $table): array
{
    [, $columns] = query_rows($db, 'DESCRIBE ' . quote_identifier($table));
    [, $indexes] = query_rows($db, 'SHOW INDEXES FROM ' . quote_identifier($table));
    return ['columns' => $columns, 'indexes' => $indexes];
}

function identity_columns(array $schema): array
{
    $groups = [];
    foreach ($schema['indexes'] as $index) {
        if (($index['primary'] ?? false) || ($index['unique'] ?? false)) {
            $groups[(string) $index['index']][(int) $index['sequence']] = (string) $index['column'];
        }
    }
    foreach ($groups as $columns) {
        ksort($columns);
        if ($columns !== []) return array_values($columns);
    }
    return [];
}

function encode_locator(array $row, array $columns): string
{
    $values = [];
    foreach ($columns as $column) {
        $value = $row[$column] ?? null;
        // Nullable unique keys are unsafe locators because FoxyDB allows duplicate NULL keys.
        if ($value === null || $value instanceof BinaryValue) return '';
        $values[$column] = $value;
    }
    return rtrim(strtr(base64_encode((string) json_encode($values)), '+/', '-_'), '=');
}

function decode_locator(string $locator, array $allowed): array
{
    $decoded = base64_decode(strtr($locator, '-_', '+/'), true);
    $values = $decoded === false ? null : json_decode($decoded, true);
    if (!is_array($values) || array_keys($values) !== $allowed) throw new RuntimeException('The row locator is invalid.');
    return $values;
}

function locator_where(array $values): array
{
    $parts = [];
    $parameters = [];
    foreach ($values as $column => $value) {
        if ($value === null) $parts[] = quote_identifier((string) $column) . ' IS NULL';
        else {
            $parts[] = quote_identifier((string) $column) . ' = ?';
            $parameters[] = $value;
        }
    }
    return [implode(' AND ', $parts), $parameters];
}

function posted_value(array $column): mixed
{
    $name = (string) $column['column'];
    if (isset($_POST['null'][$name])) return null;
    $value = (string) ($_POST['value'][$name] ?? '');
    if (in_array($column['type'], ['BOOLEAN'], true)) return $value === '1';
    if (str_starts_with((string) $column['type'], 'BINARY') || $column['type'] === 'BLOB') {
        if (preg_match('/^(?:[0-9a-fA-F]{2})*$/', $value) !== 1) {
            throw new RuntimeException("{$name} must be even-length hexadecimal data.");
        }
        return new BinaryValue((string) hex2bin($value));
    }
    return $value;
}

function scalar_export(mixed $value): string
{
    if ($value === null) return 'NULL';
    if ($value instanceof BinaryValue) return "X'" . bin2hex($value->bytes) . "'";
    if (is_bool($value)) return $value ? 'TRUE' : 'FALSE';
    if (is_int($value) || is_float($value)) return (string) $value;
    return "'" . str_replace("'", "''", (string) $value) . "'";
}

function format_bytes(int $bytes): string
{
    if ($bytes >= 1073741824) return sprintf('%.1f GiB', $bytes / 1073741824);
    if ($bytes >= 1048576) return sprintf('%.1f MiB', $bytes / 1048576);
    if ($bytes >= 1024) return sprintf('%.1f KiB', $bytes / 1024);
    return $bytes . ' B';
}

function build_create_table_sql(array $schema, string $tableName): string
{
    $definitions = [];
    foreach ($schema['columns'] as $column) {
        $definition = quote_identifier((string) $column['column']) . ' ' . (string) $column['type'];
        $definition .= ($column['nullable'] ? ' NULL' : ' NOT NULL');
        if ($column['auto_increment']) $definition .= ' AUTO_INCREMENT';
        $default = $column['default'];
        if ($default !== null && $default !== '') {
            if (in_array((string) $default, ['CURRENT_TIMESTAMP', 'UUID()'], true)) {
                $definition .= ' DEFAULT ' . $default;
            } else {
                $definition .= ' DEFAULT ' . scalar_export($default);
            }
        }
        $definitions[] = $definition;
    }
    $indexGroups = [];
    foreach ($schema['indexes'] as $index) {
        $indexGroups[(string) $index['index']][] = $index;
    }
    foreach ($indexGroups as $indexName => $parts) {
        $cols = implode(', ', array_map(static fn(array $part): string => quote_identifier((string) $part['column']), $parts));
        if ($parts[0]['primary']) $definitions[] = 'PRIMARY KEY (' . $cols . ')';
        else $definitions[] = ($parts[0]['unique'] ? 'UNIQUE INDEX ' : 'INDEX ') . quote_identifier((string) $indexName) . ' (' . $cols . ')';
    }
    return 'CREATE TABLE ' . quote_identifier($tableName) . ' (' . "\n  " . implode(",\n  ", $definitions) . "\n)";
}

function stash_result(QueryResult $result, string $sql): void
{
    $_SESSION['query_result'] = [
        'sql' => $sql, 'kind' => $result->kind, 'columns' => $result->columns,
        'rows' => $result->rows, 'affected' => $result->affectedRows,
        'insert_id' => $result->lastInsertId, 'metadata' => $result->metadata,
    ];
}
