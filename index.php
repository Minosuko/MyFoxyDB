<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

$page = (string) ($_GET['page'] ?? 'server');
$database = context_database();
$table = context_table();
$loginError = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verify_csrf();
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'login') {
            $settings = [
                'host' => trim((string) ($_POST['host'] ?? '')),
                'port' => (int) ($_POST['port'] ?? 0),
                'ssl_mode' => strtoupper((string) ($_POST['ssl_mode'] ?? 'REQUIRED')),
                'ssl_ca' => $config['ssl_ca'],
                'username' => trim((string) ($_POST['username'] ?? '')),
                'password' => (string) ($_POST['password'] ?? ''),
                'timeout' => (float) $config['timeout'],
                'result_rows' => (int) $config['result_rows'],
            ];
            $client = connect_foxy($settings);
            $client->close();
            session_regenerate_id(true);
            $_SESSION['connection'] = $settings;
            flash('You are now connected to FoxyDB.');
            redirect();
        }
        if ($action === 'logout') {
            $_SESSION = [];
            session_regenerate_id(true);
            redirect();
        }
        $db = active_connection($config);
        if ($db === null) redirect();
        if ($database !== null) $db->selectDatabase($database);
        $return = (string) ($_POST['return'] ?? context_url($page, $database, $table));
        if (preg_match('/^index\.php(?:\?|$)/', $return) !== 1) $return = 'index.php';

        if ($action === 'create_database') {
            $name = require_identifier($_POST['name'] ?? '', 'Database name');
            $db->query('CREATE DATABASE ' . quote_identifier($name));
            flash("Database {$name} was created.");
            redirect(context_url('database', $name));
        }
        if ($action === 'drop_database') {
            $name = require_identifier($_POST['db'] ?? '', 'Database name');
            if ($name === 'foxydb') throw new RuntimeException('The FoxyDB system database cannot be dropped.');
            $db->query('DROP DATABASE ' . quote_identifier($name));
            flash("Database {$name} was dropped.");
            redirect();
        }
        if ($action === 'run_sql' || $action === 'import_sql') {
            $sql = $action === 'import_sql'
                ? (string) file_get_contents((string) ($_FILES['sql_file']['tmp_name'] ?? ''))
                : trim((string) ($_POST['sql'] ?? ''));
            if ($sql === '') throw new RuntimeException('Enter one SQL statement to execute.');
            if (strlen($sql) > 1_048_576) throw new RuntimeException('SQL input exceeds the 1 MiB FoxyDB limit.');
            stash_result($db->query($sql), $sql);
            $_SESSION['sql_text'] = $sql;
            flash('The SQL statement was executed.');
            redirect($return);
        }
        if ($action === 'create_table') {
            if ($database === null) throw new RuntimeException('Select a database first.');
            $name = require_identifier($_POST['name'] ?? '', 'Table name');
            $allowedTypes = ['TINYINT', 'INT', 'BIGINT', 'FLOAT', 'DOUBLE', 'REAL', 'BOOLEAN', 'VARCHAR', 'TEXT', 'LONGTEXT', 'BINARY', 'BLOB', 'TIMESTAMP', 'DATETIME', 'UUID'];
            $definitions = [];
            foreach ((array) ($_POST['column'] ?? []) as $index => $columnName) {
                if (trim((string) $columnName) === '') continue;
                $column = require_identifier($columnName, 'Column name');
                $type = strtoupper((string) ($_POST['type'][$index] ?? 'VARCHAR'));
                if (!in_array($type, $allowedTypes, true)) throw new RuntimeException("Unsupported column type: {$type}.");
                $length = trim((string) ($_POST['length'][$index] ?? ''));
                if ($length !== '') {
                    if (!in_array($type, ['VARCHAR', 'BINARY'], true) || filter_var($length, FILTER_VALIDATE_INT) === false || (int) $length < 1 || (int) $length > 65535) {
                        throw new RuntimeException("Invalid length for {$column}.");
                    }
                    $type .= '(' . (int) $length . ')';
                }
                $definition = quote_identifier($column) . ' ' . $type;
                $definition .= isset($_POST['nullable'][$index]) ? ' NULL' : ' NOT NULL';
                if (isset($_POST['primary'][$index])) $definition .= ' PRIMARY KEY';
                elseif (isset($_POST['unique'][$index])) $definition .= ' UNIQUE';
                elseif (isset($_POST['indexed'][$index])) $definition .= ' INDEX';
                if (isset($_POST['auto'][$index])) $definition .= ' AUTO_INCREMENT';
                $defaultMode = (string) ($_POST['default_mode'][$index] ?? 'none');
                if ($defaultMode === 'null') $definition .= ' DEFAULT NULL';
                elseif ($defaultMode === 'current') $definition .= ' DEFAULT CURRENT_TIMESTAMP';
                elseif ($defaultMode === 'uuid') $definition .= ' DEFAULT UUID()';
                elseif ($defaultMode === 'value') $definition .= ' DEFAULT ' . scalar_export((string) ($_POST['default'][$index] ?? ''));
                $definitions[] = $definition;
            }
            if ($definitions === []) throw new RuntimeException('Define at least one column.');
            $db->query('CREATE TABLE ' . quote_identifier($name) . ' (' . implode(', ', $definitions) . ')');
            flash("Table {$name} was created.");
            redirect(context_url('structure', $database, $name));
        }
        if (in_array($action, ['insert_row', 'update_row'], true)) {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $schema = table_schema($db, $table);
            $names = [];
            $parameters = [];
            foreach ($schema['columns'] as $column) {
                $name = (string) $column['column'];
                if ($action === 'insert_row' && isset($_POST['default'][$name])) continue;
                $names[] = $name;
                $parameters[] = posted_value($column);
            }
            if ($action === 'insert_row') {
                $sql = $names === []
                    ? 'INSERT INTO ' . quote_identifier($table) . ' DEFAULT VALUES'
                    : 'INSERT INTO ' . quote_identifier($table) . ' (' . implode(', ', array_map('quote_identifier', $names)) . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')';
                $result = $db->query($sql, $parameters);
                flash('One row was inserted' . ($result->lastInsertId !== null ? ' with ID ' . $result->lastInsertId : '') . '.');
            } else {
                $identity = identity_columns($schema);
                $locator = decode_locator((string) ($_POST['locator'] ?? ''), $identity);
                [$where, $whereParameters] = locator_where($locator);
                $assignments = implode(', ', array_map(static fn(string $name): string => quote_identifier($name) . ' = ?', $names));
                $result = $db->query('UPDATE ' . quote_identifier($table) . ' SET ' . $assignments . ' WHERE ' . $where, array_merge($parameters, $whereParameters));
                flash($result->affectedRows . ' row(s) were updated.');
            }
            redirect(context_url('browse', $database, $table));
        }
        if ($action === 'delete_row') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $identity = identity_columns(table_schema($db, $table));
            $locator = decode_locator((string) ($_POST['locator'] ?? ''), $identity);
            [$where, $parameters] = locator_where($locator);
            $result = $db->query('DELETE FROM ' . quote_identifier($table) . ' WHERE ' . $where, $parameters);
            flash($result->affectedRows . ' row(s) were deleted.');
            redirect(context_url('browse', $database, $table));
        }
        if ($action === 'search_rows') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $column = require_identifier($_POST['column'] ?? '', 'Column');
            $operator = (string) ($_POST['operator'] ?? '=');
            if (!in_array($operator, ['=', '!=', '<', '<=', '>', '>=', 'LIKE'], true)) throw new RuntimeException('Unsupported search operator.');
            $sql = 'SELECT * FROM ' . quote_identifier($table) . ' WHERE ' . quote_identifier($column) . ' ' . $operator . ' ? LIMIT 250';
            stash_result($db->query($sql, [(string) ($_POST['search'] ?? '')]), $sql);
            redirect(context_url('search', $database, $table));
        }
        if ($action === 'create_index') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $name = require_identifier($_POST['name'] ?? '', 'Index name');
            $columns = array_values(array_filter(array_map(static fn(mixed $value): string => require_identifier($value, 'Column'), (array) ($_POST['columns'] ?? []))));
            if ($columns === []) throw new RuntimeException('Choose at least one index column.');
            $sql = 'CREATE ' . (isset($_POST['unique']) ? 'UNIQUE ' : '') . 'INDEX ' . quote_identifier($name) . ' ON ' . quote_identifier($table) . ' (' . implode(', ', array_map('quote_identifier', $columns)) . ')';
            $db->query($sql);
            flash("Index {$name} was created.");
            redirect(context_url('structure', $database, $table));
        }
        if ($action === 'drop_index') {
            $name = require_identifier($_POST['index'] ?? '', 'Index name');
            $db->query('DROP INDEX ' . quote_identifier($name) . ' ON ' . quote_identifier((string) $table));
            flash("Index {$name} was dropped.");
            redirect(context_url('structure', $database, $table));
        }
        if ($action === 'add_column') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $name = require_identifier($_POST['name'] ?? '', 'Column name');
            $allowedTypes = ['TINYINT', 'INT', 'BIGINT', 'FLOAT', 'DOUBLE', 'REAL', 'BOOLEAN', 'VARCHAR', 'TEXT', 'LONGTEXT', 'BINARY', 'BLOB', 'TIMESTAMP', 'DATETIME', 'UUID'];
            $type = strtoupper((string) ($_POST['type'] ?? 'VARCHAR'));
            if (!in_array($type, $allowedTypes, true)) throw new RuntimeException("Unsupported column type: {$type}.");
            $length = trim((string) ($_POST['length'] ?? ''));
            if ($length !== '') {
                if (!in_array($type, ['VARCHAR', 'BINARY'], true) || filter_var($length, FILTER_VALIDATE_INT) === false || (int) $length < 1 || (int) $length > 65535) throw new RuntimeException("Invalid length.");
                $type .= '(' . (int) $length . ')';
            }
            $def = quote_identifier($name) . ' ' . $type;
            $def .= isset($_POST['nullable']) ? ' NULL' : ' NOT NULL';
            if (isset($_POST['primary'])) $def .= ' PRIMARY KEY';
            elseif (isset($_POST['unique'])) $def .= ' UNIQUE';
            elseif (isset($_POST['indexed'])) $def .= ' INDEX';
            if (isset($_POST['auto'])) $def .= ' AUTO_INCREMENT';
            $db->query('ALTER TABLE ' . quote_identifier($database) . '.' . quote_identifier($table) . ' ADD COLUMN ' . $def);
            flash("Column {$name} was added.");
            redirect(context_url('structure', $database, $table));
        }
        if ($action === 'drop_column') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $col = require_identifier($_POST['col'] ?? '', 'Column name');
            $db->query('ALTER TABLE ' . quote_identifier($database) . '.' . quote_identifier($table) . ' DROP COLUMN ' . quote_identifier($col));
            flash("Column {$col} was dropped.");
            redirect(context_url('structure', $database, $table));
        }
        if ($action === 'rename_column') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $col = require_identifier($_POST['col'] ?? '', 'Old column name');
            $newName = require_identifier($_POST['new_name'] ?? '', 'New column name');
            $db->query('ALTER TABLE ' . quote_identifier($database) . '.' . quote_identifier($table) . ' RENAME COLUMN ' . quote_identifier($col) . ' TO ' . quote_identifier($newName));
            flash("Column {$col} was renamed to {$newName}.");
            redirect(context_url('structure', $database, $table));
        }
        if ($action === 'rename_index') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $oldName = require_identifier($_POST['old_name'] ?? '', 'Old index name');
            $newName = require_identifier($_POST['new_name'] ?? '', 'New index name');
            $db->query('ALTER TABLE ' . quote_identifier($database) . '.' . quote_identifier($table) . ' RENAME INDEX ' . quote_identifier($oldName) . ' TO ' . quote_identifier($newName));
            flash("Index {$oldName} was renamed to {$newName}.");
            redirect(context_url('structure', $database, $table));
        }
        if ($action === 'copy_table') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $newName = require_identifier($_POST['new_name'] ?? '', 'New table name');
            $copyData = isset($_POST['copy_data']);
            if ($copyData) {
                $db->query('COPY TABLE ' . quote_identifier($database) . '.' . quote_identifier($table) . ' TO ' . quote_identifier($database) . '.' . quote_identifier($newName));
            } else {
                $schema = table_schema($db, $table);
                $db->query(build_create_table_sql($schema, $newName));
            }
            flash("Table {$table} was copied to {$newName}.");
            redirect(context_url('structure', $database, $newName));
        }
        if ($action === 'rename_table') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $newName = require_identifier($_POST['new_name'] ?? '', 'New table name');
            $db->query('RENAME TABLE ' . quote_identifier($database) . '.' . quote_identifier($table) . ' TO ' . quote_identifier($newName));
            flash("Table {$table} was renamed to {$newName}.");
            redirect(context_url('structure', $database, $newName));
        }
        if ($action === 'move_table') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $target = require_identifier($_POST['target_db'] ?? '', 'Target database');
            if ($target === $database) throw new RuntimeException('Source and target databases must differ.');
            $db->query('MOVE TABLE ' . quote_identifier($database) . '.' . quote_identifier($table) . ' TO ' . quote_identifier($target));
            flash("Table {$table} was moved to {$target}.");
            redirect(context_url('database', $database));
        }
        if ($action === 'set_auto_increment') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $newValue = filter_var($_POST['value'] ?? '', FILTER_VALIDATE_INT);
            if ($newValue === false || $newValue < 1) throw new RuntimeException('AUTO_INCREMENT must be a positive integer.');
            $db->query('ALTER TABLE ' . quote_identifier($database) . '.' . quote_identifier($table) . ' AUTO_INCREMENT = ' . $newValue);
            flash("AUTO_INCREMENT was set to {$newValue}.");
            redirect(context_url('operations', $database, $table));
        }
        if ($action === 'set_collation') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $desired = (string) ($_POST['collation'] ?? 'utf8mb4_general_ci');
            $db->query('ALTER TABLE ' . quote_identifier($database) . '.' . quote_identifier($table) . ' COLLATE ' . quote_identifier($desired));
            flash("Collation set to {$desired}.");
            redirect(context_url('operations', $database, $table));
        }
        if ($action === 'optimize_table') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $db->query('OPTIMIZE TABLE ' . quote_identifier($database) . '.' . quote_identifier($table));
            flash("Table {$table} was optimized.");
            redirect(context_url('operations', $database, $table));
        }
        if ($action === 'defragment_table') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $db->query('DEFRAGMENT TABLE ' . quote_identifier($database) . '.' . quote_identifier($table));
            flash("Table {$table} was defragmented.");
            redirect(context_url('operations', $database, $table));
        }
        if ($action === 'analyze_table') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $result = $db->query('ANALYZE TABLE ' . quote_identifier($database) . '.' . quote_identifier($table));
            $info = $result->metadata;
            flash("Table {$table} analyzed. " . ($info['message'] ?? ''));
            redirect(context_url('operations', $database, $table));
        }
        if ($action === 'check_table') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $result = $db->query('CHECK TABLE ' . quote_identifier($database) . '.' . quote_identifier($table));
            $info = $result->metadata;
            flash("Table {$table} checked. " . ($info['message'] ?? 'Integrity verified.'));
            redirect(context_url('operations', $database, $table));
        }
        if ($action === 'checksum_table') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $result = $db->query('CHECKSUM TABLE ' . quote_identifier($database) . '.' . quote_identifier($table));
            $checksum = $result->metadata['checksum'] ?? 'N/A';
            flash("Table {$table} checksum: {$checksum}.");
            redirect(context_url('operations', $database, $table));
        }
        if ($action === 'flush_table') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $db->query('FLUSH TABLE ' . quote_identifier($database) . '.' . quote_identifier($table));
            flash("Table {$table} cache flushed.");
            redirect(context_url('operations', $database, $table));
        }
        if ($action === 'truncate_table' || $action === 'drop_table') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $verb = match ($action) { 'truncate_table' => 'TRUNCATE TABLE ', default => 'DROP TABLE ' };
            $result = $db->query($verb . quote_identifier($table));
            flash(ucfirst(str_replace('_table', '', $action)) . " completed for {$table}.");
            redirect($action === 'drop_table' ? context_url('database', $database) : $return);
        }
        if ($action === 'begin_transaction') {
            $db->query('BEGIN');
            flash('Transaction started.');
            redirect($return);
        }
        if ($action === 'commit_transaction') {
            $db->query('COMMIT');
            flash('Transaction committed.');
            redirect($return);
        }
        if ($action === 'rollback_transaction') {
            $db->query('ROLLBACK');
            flash('Transaction rolled back.');
            redirect($return);
        }
        if ($action === 'create_role') {
            $name = require_identifier($_POST['role'] ?? '', 'Role name');
            $db->query('CREATE ROLE ' . quote_identifier($name));
            flash("Role {$name} was created.");
            redirect($return);
        }
        if ($action === 'drop_role') {
            $name = require_identifier($_POST['role'] ?? '', 'Role name');
            $db->query('DROP ROLE ' . quote_identifier($name));
            flash("Role {$name} was dropped.");
            redirect($return);
        }
        if ($action === 'grant_privilege') {
            $privilege = strtoupper((string) ($_POST['privilege'] ?? ''));
            $privDb = (string) ($_POST['priv_db'] ?? '*');
            $grantee = require_identifier($_POST['grantee'] ?? '', 'Grantee');
            $db->query('GRANT ' . $privilege . ' ON ' . quote_identifier($privDb) . '.* TO ' . quote_identifier($grantee));
            flash("Privilege {$privilege} was granted to {$grantee}.");
            redirect($return);
        }
        if ($action === 'grant_role') {
            $role = require_identifier($_POST['role'] ?? '', 'Role name');
            $grantee = require_identifier($_POST['grantee'] ?? '', 'Grantee');
            $db->query('GRANT ' . quote_identifier($role) . ' TO ' . quote_identifier($grantee));
            flash("Role {$role} was granted to {$grantee}.");
            redirect($return);
        }
        if ($action === 'revoke_role') {
            $role = require_identifier($_POST['role'] ?? '', 'Role name');
            $grantee = require_identifier($_POST['grantee'] ?? '', 'Grantee');
            $db->query('REVOKE ' . quote_identifier($role) . ' FROM ' . quote_identifier($grantee));
            flash("Role {$role} was revoked from {$grantee}.");
            redirect($return);
        }
        if ($action === 'create_policy') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $name = require_identifier($_POST['policy'] ?? '', 'Policy name');
            $operation = strtoupper((string) ($_POST['operation'] ?? 'ALL'));
            $expression = (string) ($_POST['expression'] ?? 'TRUE');
            $db->query('CREATE POLICY ' . quote_identifier($name) . ' ON ' . quote_identifier($database) . '.' . quote_identifier($table) . ' FOR ' . $operation . ' USING (' . $expression . ')');
            flash("Policy {$name} was created.");
            redirect(context_url('structure', $database, $table));
        }
        if ($action === 'drop_policy') {
            if ($table === null) throw new RuntimeException('Select a table first.');
            $name = require_identifier($_POST['policy'] ?? '', 'Policy name');
            $db->query('DROP POLICY ' . quote_identifier($name) . ' ON ' . quote_identifier($database) . '.' . quote_identifier($table));
            flash("Policy {$name} was dropped.");
            redirect(context_url('structure', $database, $table));
        }
        throw new RuntimeException('Unknown action.');
    } catch (Throwable $exception) {
        if (($_POST['action'] ?? '') === 'login') $loginError = error_message($exception);
        else {
            flash(error_message($exception), 'error');
            $return = (string) ($_POST['return'] ?? context_url($page, $database, $table));
            redirect(str_starts_with($return, 'index.php') ? $return : 'index.php');
        }
    } finally {
        if (isset($db)) $db->close();
    }
}

if (!isset($_SESSION['connection'])) {
    render_login($config, $loginError);
    exit;
}

$db = null;
try {
    $db = active_connection($config);
    if ($db === null) redirect();
    if ($database !== null) $db->selectDatabase($database);

    [, $databaseRows] = query_rows($db, 'SHOW DATABASES');
    $navigation = [];
    foreach ($databaseRows as $row) {
        $name = (string) $row['database'];
        try {
            [, $tableRows] = query_rows($db, 'SHOW TABLES FROM ' . quote_identifier($name));
            $navigation[$name] = array_map(static fn(array $item): string => (string) $item['table'], $tableRows);
        } catch (Throwable) {
            $navigation[$name] = [];
        }
    }

    if ($page === 'export') {
        $targets = $table !== null ? [$table] : ($database !== null ? ($navigation[$database] ?? []) : []);
        if ($database === null || $targets === []) throw new RuntimeException('Select a database or table to export.');
        $db->selectDatabase($database);
        $dump = ["-- MyFoxyDB export", "-- Database: {$database}", ''];
        foreach ($targets as $target) {
            $schema = table_schema($db, $target);
            $definitions = [];
            foreach ($schema['columns'] as $column) {
                $definition = quote_identifier((string) $column['column']) . ' ' . $column['type'];
                $definition .= $column['nullable'] ? ' NULL' : ' NOT NULL';
                if ($column['auto_increment']) $definition .= ' AUTO_INCREMENT';
                if ($column['default'] !== null) $definition .= ' DEFAULT ' . (in_array($column['default'], ['CURRENT_TIMESTAMP', 'UUID()'], true) ? $column['default'] : scalar_export($column['default']));
                $definitions[] = $definition;
            }
            $indexGroups = [];
            foreach ($schema['indexes'] as $index) $indexGroups[$index['index']][] = $index;
            foreach ($indexGroups as $indexName => $parts) {
                $columns = implode(', ', array_map(static fn(array $part): string => quote_identifier((string) $part['column']), $parts));
                if ($parts[0]['primary']) $definitions[] = 'PRIMARY KEY (' . $columns . ')';
                else $definitions[] = ($parts[0]['unique'] ? 'UNIQUE INDEX ' : 'INDEX ') . quote_identifier((string) $indexName) . ' (' . $columns . ')';
            }
            $dump[] = 'CREATE TABLE ' . quote_identifier($target) . " (\n  " . implode(",\n  ", $definitions) . "\n);";
            $total = (int) ($db->query('SELECT COUNT(*) AS total FROM ' . quote_identifier($target))->rows[0]['total'] ?? 0);
            for ($offset = 0; $offset < $total; $offset += 1000) {
                [, $rows] = query_rows($db, 'SELECT * FROM ' . quote_identifier($target) . ' LIMIT ? OFFSET ?', [1000, $offset]);
                foreach ($rows as $row) {
                    $dump[] = 'INSERT INTO ' . quote_identifier($target) . ' (' . implode(', ', array_map('quote_identifier', array_keys($row))) . ') VALUES (' . implode(', ', array_map('scalar_export', array_values($row))) . ');';
                }
            }
            $dump[] = '';
        }
        header('Content-Type: application/sql; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $database . ($table !== null ? '-' . $table : '') . '.sql"');
        echo implode("\n", $dump);
        exit;
    }

    $title = $table ?? $database ?? 'Databases';
    render_header($title, $config, $navigation, $database, $table, $page);

    if ($page === 'server') {
        echo '<section class="card"><header><h2>Databases</h2><span>' . count($databaseRows) . ' database(s)</span></header><div class="table-scroll"><table class="data-table"><thead><tr><th>Database</th><th>Tables</th><th>Actions</th></tr></thead><tbody>';
        foreach ($databaseRows as $row) {
            $name = (string) $row['database'];
            echo '<tr><td><a class="object-link" href="' . h(context_url('database', $name)) . '">' . nav_icon('database') . h($name) . '</a></td><td>' . count($navigation[$name]) . '</td><td class="actions"><a href="' . h(context_url('database', $name)) . '">Structure</a><a href="' . h(context_url('sql', $name)) . '">SQL</a></td></tr>';
        }
        echo '</tbody></table></div></section><section class="card form-card"><header><h2>Create database</h2></header><form method="post" class="inline-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input name="name" placeholder="Database name" required><button class="primary-button" name="action" value="create_database">Create</button></form></section><section class="card"><header><h2>Roles</h2></header><div class="table-scroll"><table class="data-table"><thead><tr><th>Role</th><th>Action</th></tr></thead><tbody>';
        try {
            $roleRows = $db->query('SELECT role_name FROM foxydb.roles')->rows;
            foreach ($roleRows as $r) {
                $rn = h((string) $r['role_name']);
                echo '<tr><td>' . $rn . '</td><td class="row-actions"><form method="post" data-confirm="Drop role ' . $rn . '?"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="role" value="' . $rn . '"><input type="hidden" name="return" value="' . h(context_url('server')) . '"><button class="danger-link" name="action" value="drop_role">Drop</button></form></td></tr>';
            }
        } catch (Throwable) {}
        echo '</tbody></table></div></section><section class="card form-card"><header><h2>Create role</h2></header><form method="post" class="inline-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="return" value="' . h(context_url('server')) . '"><input name="role" placeholder="Role name" required><button class="primary-button" name="action" value="create_role">Create</button></form></section><section class="card form-card"><header><h2>Grant privilege</h2></header><form method="post" class="inline-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="return" value="' . h(context_url('server')) . '"><select name="privilege"><option>ALL</option><option>SELECT</option><option>INSERT</option><option>UPDATE</option><option>DELETE</option><option>CREATE</option><option>DROP</option><option>ALTER</option><option>INDEX</option><option>CONNECT</option><option>SHOW</option><option>TRUNCATE</option></select><input name="priv_db" placeholder="Database" value="*" style="width:100px"><input name="grantee" placeholder="Grantee" required><button class="primary-button" name="action" value="grant_privilege">Grant</button></form></section><section class="card form-card"><header><h2>Grant role</h2></header><form method="post" class="inline-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="return" value="' . h(context_url('server')) . '"><input name="role" placeholder="Role name" required><input name="grantee" placeholder="Grantee" required><button class="primary-button" name="action" value="grant_role">Grant</button></form></section>';
    } elseif ($page === 'variables') {
        [$columns, $rows] = query_rows($db, 'SHOW GLOBAL VARIABLES');
        echo '<section class="card"><header><h2>Global variables</h2><span>Runtime and persistent settings</span></header>'; render_data_table($columns, $rows); echo '</section>';
    } elseif ($page === 'database') {
        $tables = $navigation[$database] ?? [];
        $infoByName = [];
        if ($tables !== []) {
            $db->selectDatabase('foxydb');
            try {
                $allRows = $db->query(
                    'SELECT * FROM information_schema WHERE table_schema = ?',
                    [$database]
                )->rows;
            } finally {
                $db->selectDatabase($database);
            }
            foreach ($allRows as $info) {
                $name = (string) $info['table_name'];
                if (!isset($infoByName[$name])) $infoByName[$name] = $info;
            }
        }
        echo '<section class="card"><header><h2>Tables</h2><span>' . count($tables) . ' table(s)</span></header><div class="table-scroll"><table class="data-table database-tables"><thead><tr><th>Table</th><th>Action</th><th>Rows</th><th>Type</th><th>Collation</th><th>Size</th></tr></thead><tbody>';
        foreach ($tables as $name) {
            $info = $infoByName[$name] ?? null;
            $rows = $info ? (int) $info['table_rows'] : 0;
            $engine = $info ? (string) $info['engine'] : 'FoxyDB';
            $collation = $info ? (string) $info['table_collation'] : 'utf8mb4_general_ci';
            $size = $info ? format_bytes((int) $info['data_length'] + (int) $info['index_length']) : '0 B';
            echo '<tr><td><a class="object-link" href="' . h(context_url('browse', $database, $name)) . '">' . nav_icon('table') . h($name) . '</a></td><td class="actions">'
                . '<a href="' . h(context_url('browse', $database, $name)) . '">Browse</a>'
                . '<a href="' . h(context_url('structure', $database, $name)) . '">Structure</a>'
                . '<a href="' . h(context_url('search', $database, $name)) . '">Search</a>'
                . '<a href="' . h(context_url('insert', $database, $name)) . '">Insert</a>'
                . '<form method="post" data-confirm="Empty table ' . h($name) . '? This cannot be undone."><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($name) . '"><input type="hidden" name="return" value="' . h(context_url('database', $database)) . '"><button class="danger-link" name="action" value="truncate_table">Empty</button></form>'
                . '<form method="post" data-confirm="Drop table ' . h($name) . ' permanently?"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($name) . '"><input type="hidden" name="return" value="' . h(context_url('database', $database)) . '"><button class="danger-link" name="action" value="drop_table">Drop</button></form>'
                . '</td><td>' . h($rows) . '</td><td>' . h($engine) . '</td><td>' . h($collation) . '</td><td>' . h($size) . '</td></tr>';
        }
        if ($tables === []) echo '<tr><td colspan="6" class="empty-cell">No tables in this database.</td></tr>';
        echo '</tbody></table></div></section>';
    } elseif ($page === 'create_table') {
        echo '<section class="card form-card"><header><h2>Create table</h2><span>Define up to eight columns, then add indexes from Structure.</span></header><form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="return" value="' . h(context_url('create_table', $database)) . '"><div class="form-section"><label class="field narrow">Table name<input name="name" required></label></div><div class="table-scroll"><table class="definition-table"><thead><tr><th>Name</th><th>Type</th><th>Length</th><th>Null</th><th>Primary</th><th>Unique</th><th>Index</th><th>A_I</th><th>Default</th><th>Value</th></tr></thead><tbody>';
        for ($i = 0; $i < 8; $i++) {
            echo '<tr><td><input name="column[' . $i . ']"' . ($i === 0 ? ' required' : '') . '></td><td><select name="type[' . $i . ']">';
            foreach (['BIGINT','INT','TINYINT','VARCHAR','TEXT','LONGTEXT','BOOLEAN','FLOAT','DOUBLE','REAL','TIMESTAMP','DATETIME','UUID','BINARY','BLOB'] as $type) echo '<option' . ($type === ($i === 0 ? 'BIGINT' : 'VARCHAR') ? ' selected' : '') . '>' . $type . '</option>';
            echo '</select></td><td><input name="length[' . $i . ']" inputmode="numeric"></td><td><input type="checkbox" name="nullable[' . $i . ']"' . ($i > 0 ? ' checked' : '') . '></td><td><input type="checkbox" name="primary[' . $i . ']"' . ($i === 0 ? ' checked' : '') . '></td><td><input type="checkbox" name="unique[' . $i . ']"></td><td><input type="checkbox" name="indexed[' . $i . ']"></td><td><input type="checkbox" name="auto[' . $i . ']"' . ($i === 0 ? ' checked' : '') . '></td><td><select name="default_mode[' . $i . ']"><option value="none">None</option><option value="null">NULL</option><option value="value">Value</option><option value="current">CURRENT_TIMESTAMP</option><option value="uuid">UUID()</option></select></td><td><input name="default[' . $i . ']"></td></tr>';
        }
        echo '</tbody></table></div><div class="form-actions"><button class="primary-button" name="action" value="create_table">Save</button></div></form></section>';
    } elseif ($page === 'sql') {
        $sql = (string) ($_SESSION['sql_text'] ?? ($table !== null ? 'SELECT * FROM ' . quote_identifier($table) . ' LIMIT 100' : ($database !== null ? 'SHOW TABLES' : 'SHOW DATABASES')));
        echo '<section class="card sql-card"><header><h2>Run SQL query</h2><span>FoxyDB accepts one statement per request.</span></header><form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database ?? '') . '"><input type="hidden" name="table" value="' . h($table ?? '') . '"><input type="hidden" name="return" value="' . h(context_url('sql', $database, $table)) . '"><textarea name="sql" spellcheck="false">' . h($sql) . '</textarea><div class="form-actions"><span>Press Ctrl+Enter to run</span><button class="primary-button" name="action" value="run_sql">Go</button></div></form></section><section class="card form-card"><header><h2>Transactions</h2></header><div class="form-section" style="display:flex;gap:10px"><form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database ?? '') . '"><input type="hidden" name="table" value="' . h($table ?? '') . '"><input type="hidden" name="return" value="' . h(context_url('sql', $database, $table)) . '"><button class="secondary-button" name="action" value="begin_transaction">BEGIN</button></form><form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database ?? '') . '"><input type="hidden" name="table" value="' . h($table ?? '') . '"><input type="hidden" name="return" value="' . h(context_url('sql', $database, $table)) . '"><button class="secondary-button" name="action" value="commit_transaction">COMMIT</button></form><form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database ?? '') . '"><input type="hidden" name="table" value="' . h($table ?? '') . '"><input type="hidden" name="return" value="' . h(context_url('sql', $database, $table)) . '"><button class="danger-button" name="action" value="rollback_transaction">ROLLBACK</button></form></div></section>';
        $result = $_SESSION['query_result'] ?? null; unset($_SESSION['query_result']); if (is_array($result)) render_result($result);
        echo '<section class="card form-card"><header><h2>Import SQL</h2><span>Upload one FoxyDB SQL statement, maximum 1 MiB.</span></header><form method="post" enctype="multipart/form-data" class="inline-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database ?? '') . '"><input type="hidden" name="table" value="' . h($table ?? '') . '"><input type="hidden" name="return" value="' . h(context_url('sql', $database, $table)) . '"><input type="file" name="sql_file" accept=".sql,text/plain" required><button class="secondary-button" name="action" value="import_sql">Import</button></form></section>';
    } elseif ($table !== null) {
        $schema = table_schema($db, $table);
        $identity = identity_columns($schema);
        if ($page === 'browse') {
            $limit = min(250, max(10, (int) ($_GET['limit'] ?? 50)));
            $offset = max(0, (int) ($_GET['offset'] ?? 0));
            $columnNames = array_column($schema['columns'], 'column');
            $sort = (string) ($_GET['sort'] ?? ($identity[0] ?? $columnNames[0]));
            if (!in_array($sort, $columnNames, true)) $sort = $columnNames[0];
            $direction = strtoupper((string) ($_GET['direction'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
            $total = (int) ($db->query('SELECT COUNT(*) AS total FROM ' . quote_identifier($table))->rows[0]['total'] ?? 0);
            [, $rows] = query_rows($db, 'SELECT * FROM ' . quote_identifier($table) . ' ORDER BY ' . quote_identifier($sort) . ' ' . $direction . ' LIMIT ? OFFSET ?', [$limit, $offset]);
            echo '<section class="card"><header><h2>Browse rows</h2><span>Showing ' . ($rows === [] ? 0 : $offset + 1) . '-' . min($offset + count($rows), $total) . ' of ' . $total . '</span></header><div class="browse-tools"><form method="get"><input type="hidden" name="page" value="browse"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><label>Sort <select name="sort">';
            foreach ($columnNames as $column) echo '<option' . ($sort === $column ? ' selected' : '') . '>' . h($column) . '</option>';
            echo '</select></label><select name="direction"><option' . ($direction === 'ASC' ? ' selected' : '') . '>ASC</option><option' . ($direction === 'DESC' ? ' selected' : '') . '>DESC</option></select><label>Rows <select name="limit">'; foreach ([25,50,100,250] as $size) echo '<option' . ($limit === $size ? ' selected' : '') . '>' . $size . '</option>'; echo '</select></label><button class="secondary-button">Go</button></form></div><div class="table-scroll"><table class="data-table browse-table"><thead><tr>';
            if ($identity !== []) echo '<th>Actions</th>';
            foreach ($columnNames as $column) echo '<th><a href="' . h(context_url('browse', $database, $table, ['sort' => $column, 'direction' => $sort === $column && $direction === 'ASC' ? 'DESC' : 'ASC'])) . '">' . h($column) . '</a></th>';
            echo '</tr></thead><tbody>';
            foreach ($rows as $row) {
                echo '<tr>';
                if ($identity !== []) {
                    $locator = encode_locator($row, $identity);
                    echo '<td class="row-actions">';
                    if ($locator !== '') echo '<a href="' . h(context_url('edit', $database, $table, ['row' => $locator])) . '">Edit</a><a href="' . h(context_url('copy', $database, $table, ['row' => $locator])) . '">Copy</a><form method="post" data-confirm="Delete this row permanently?"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><input type="hidden" name="locator" value="' . h($locator) . '"><button name="action" value="delete_row" class="danger-link">Delete</button></form>';
                    else echo '<span class="muted">Not identifiable</span>';
                    echo '</td>';
                }
                foreach ($columnNames as $column) echo '<td>' . h($row[$column] ?? null) . '</td>';
                echo '</tr>';
            }
            if ($rows === []) echo '<tr><td colspan="' . (count($columnNames) + ($identity !== [] ? 1 : 0)) . '" class="empty-cell">This table has no rows.</td></tr>';
            echo '</tbody></table></div><div class="pagination">';
            if ($offset > 0) echo '<a class="secondary-button" href="' . h(context_url('browse', $database, $table, ['sort'=>$sort,'direction'=>$direction,'limit'=>$limit,'offset'=>max(0,$offset-$limit)])) . '">Previous</a>';
            if ($offset + $limit < $total) echo '<a class="secondary-button" href="' . h(context_url('browse', $database, $table, ['sort'=>$sort,'direction'=>$direction,'limit'=>$limit,'offset'=>$offset+$limit])) . '">Next</a>';
            echo '</div></section>';
            if ($identity === []) echo '<div class="notice warning"><strong>Row editing disabled</strong><span>Add a primary or unique index to identify individual rows safely.</span></div>';
        } elseif ($page === 'structure') {
            echo '<section class="card"><header><h2>Columns</h2><span>' . count($schema['columns']) . ' column(s)</span></header><div class="table-scroll"><table class="data-table"><thead><tr><th>Name</th><th>Type</th><th>Nullable</th><th>Key</th><th>Default</th><th>Auto</th><th>Action</th></tr></thead><tbody>';
            foreach ($schema['columns'] as $col) {
                echo '<tr><td>' . h($col['column']) . '</td><td>' . h($col['type']) . '</td><td>' . h($col['nullable']) . '</td><td>' . h($col['key'] ?? '') . '</td><td>' . h($col['default']) . '</td><td>' . h($col['auto_increment']) . '</td><td class="row-actions">';
                echo '<form method="post" data-confirm="Drop column ' . h($col['column']) . '?"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><input type="hidden" name="col" value="' . h($col['column']) . '"><button class="danger-link" name="action" value="drop_column">Drop</button></form>';
                echo '<form method="post" style="display:inline-flex;gap:4px"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><input type="hidden" name="col" value="' . h($col['column']) . '"><input name="new_name" placeholder="rename" size="8" required style="padding:2px 4px;width:80px"><button class="link-button" name="action" value="rename_column">Rename</button></form>';
                echo '</td></tr>';
            }
            echo '</tbody></table></div></section><section class="card form-card"><header><h2>Add column</h2></header><form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><div class="form-section" style="display:flex;flex-wrap:wrap;gap:10px;align-items:end"><label class="field">Name<input name="name" required></label><label class="field">Type<select name="type">';
            foreach (['BIGINT','INT','TINYINT','VARCHAR','TEXT','LONGTEXT','BOOLEAN','FLOAT','DOUBLE','REAL','TIMESTAMP','DATETIME','UUID','BINARY','BLOB'] as $t) echo '<option>' . $t . '</option>';
            echo '</select></label><label class="field" style="max-width:80px">Length<input name="length" inputmode="numeric" style="width:70px"></label><label class="check"><input type="checkbox" name="nullable" checked> Null</label><label class="check"><input type="checkbox" name="primary"> Pri</label><label class="check"><input type="checkbox" name="unique"> Uni</label><label class="check"><input type="checkbox" name="indexed"> Idx</label><label class="check"><input type="checkbox" name="auto"> A_I</label></div><div class="form-actions"><button class="primary-button" name="action" value="add_column">Add</button></div></form></section><section class="card"><header><h2>Indexes</h2></header><div class="table-scroll"><table class="data-table"><thead><tr><th>Name</th><th>Column</th><th>Sequence</th><th>Unique</th><th>Primary</th><th>Action</th></tr></thead><tbody>';
            foreach ($schema['indexes'] as $index) {
                echo '<tr><td>' . h($index['index']) . '</td><td>' . h($index['column']) . '</td><td>' . h($index['sequence']) . '</td><td>' . h($index['unique']) . '</td><td>' . h($index['primary']) . '</td><td class="row-actions">';
                if (!$index['primary'] && (int) $index['sequence'] === 1) {
                    echo '<form method="post" data-confirm="Drop this index?"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><input type="hidden" name="index" value="' . h($index['index']) . '"><button class="danger-link" name="action" value="drop_index">Drop</button></form>';
                    echo '<form method="post" style="display:inline-flex;gap:4px"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><input type="hidden" name="old_name" value="' . h($index['index']) . '"><input name="new_name" placeholder="rename" size="8" required style="padding:2px 4px;width:80px"><button class="link-button" name="action" value="rename_index">Rename</button></form>';
                }
                echo '</td></tr>';
            }
            echo '</tbody></table></div></section><section class="card form-card"><header><h2>Create index</h2></header><form method="post" class="index-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><label class="field">Name<input name="name" required></label><fieldset><legend>Columns</legend>';
            foreach ($schema['columns'] as $column) echo '<label class="check"><input type="checkbox" name="columns[]" value="' . h($column['column']) . '"> ' . h($column['column']) . '</label>';
            echo '</fieldset><label class="check"><input type="checkbox" name="unique"> Unique</label><button class="primary-button" name="action" value="create_index">Create index</button></form></section><section class="card"><header><h2>Policies</h2></header><div class="table-scroll"><table class="data-table"><thead><tr><th>Name</th><th>Operation</th><th>Expression</th><th>Action</th></tr></thead><tbody>';
        try {
            $policyRows = $db->query('SELECT policy_name, operation, expression_sql FROM foxydb.policies WHERE database_name = ? AND table_name = ?', [$database, $table])->rows;
            foreach ($policyRows as $p) {
                $pn = h((string) $p['policy_name']);
                echo '<tr><td>' . $pn . '</td><td>' . h($p['operation']) . '</td><td>' . h($p['expression_sql']) . '</td><td class="row-actions"><form method="post" data-confirm="Drop policy ' . $pn . '?"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><input type="hidden" name="policy" value="' . $pn . '"><button class="danger-link" name="action" value="drop_policy">Drop</button></form></td></tr>';
            }
        } catch (Throwable) {}
        echo '</tbody></table></div></section><section class="card form-card"><header><h2>Create policy</h2></header><form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><div class="form-section" style="display:flex;flex-wrap:wrap;gap:10px;align-items:end"><label class="field">Name<input name="policy" required></label><label class="field">Operation<select name="operation"><option>ALL</option><option>SELECT</option><option>INSERT</option><option>UPDATE</option><option>DELETE</option></select></label><label class="field grow" style="flex:1;min-width:200px">Expression<input name="expression" value="TRUE" placeholder="column = value" required></label></div><div class="form-actions"><button class="primary-button" name="action" value="create_policy">Create</button></div></form></section>';
        } elseif (in_array($page, ['insert', 'edit', 'copy'], true)) {
            $row = [];
            $locator = '';
            if ($page === 'edit' || $page === 'copy') {
                if ($identity === []) throw new RuntimeException('This table has no primary or unique row identifier.');
                $locator = (string) ($_GET['row'] ?? '');
                $values = decode_locator($locator, $identity);
                [$where, $parameters] = locator_where($values);
                $row = $db->query('SELECT * FROM ' . quote_identifier($table) . ' WHERE ' . $where . ' LIMIT 1', $parameters)->rows[0] ?? throw new RuntimeException('The row no longer exists.');
            }
            $inserting = $page !== 'edit';
            $heading = $page === 'edit' ? 'Edit row' : ($page === 'copy' ? 'Copy row' : 'Insert row');
            echo '<section class="card form-card"><header><h2>' . $heading . '</h2><span>Binary fields accept hexadecimal data.</span></header><form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><input type="hidden" name="locator" value="' . h($locator) . '"><div class="table-scroll"><table class="edit-table"><thead><tr><th>Column</th><th>Type</th><th>Null</th>' . ($inserting ? '<th>Default</th>' : '') . '<th>Value</th></tr></thead><tbody>';
            foreach ($schema['columns'] as $column) {
                $name = (string) $column['column']; $value = $row[$name] ?? null;
                echo '<tr><th>' . h($name) . '</th><td>' . h($column['type']) . '</td><td><input type="checkbox" name="null[' . h($name) . ']"' . ($value === null && $page !== 'insert' ? ' checked' : '') . ($column['nullable'] ? '' : ' disabled') . '></td>';
                if ($inserting) echo '<td><input type="checkbox" name="default[' . h($name) . ']"' . ($column['auto_increment'] || ($page === 'insert' && $column['default'] !== null) ? ' checked' : '') . '></td>';
                echo '<td>';
                if ($column['type'] === 'BOOLEAN') echo '<select name="value[' . h($name) . ']"><option value="1"' . ($value === true ? ' selected' : '') . '>true</option><option value="0"' . ($value === false ? ' selected' : '') . '>false</option></select>';
                elseif (in_array($column['type'], ['TEXT','LONGTEXT','BLOB'], true)) echo '<textarea name="value[' . h($name) . ']">' . hv($value) . '</textarea>';
                else echo '<input name="value[' . h($name) . ']" value="' . hv($value) . '">';
                echo '</td></tr>';
            }
            echo '</tbody></table></div><div class="form-actions"><a class="secondary-button" href="' . h(context_url('browse', $database, $table)) . '">Cancel</a><button class="primary-button" name="action" value="' . ($page === 'edit' ? 'update_row' : 'insert_row') . '">Go</button></div></form></section>';
        } elseif ($page === 'search') {
            echo '<section class="card form-card"><header><h2>Search table</h2><span>Build a single-column condition.</span></header><form method="post" class="search-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><label class="field">Column<select name="column">'; foreach ($schema['columns'] as $column) echo '<option>' . h($column['column']) . '</option>'; echo '</select></label><label class="field">Operator<select name="operator">'; foreach (['=','!=','<','<=','>','>=','LIKE'] as $operator) echo '<option>' . h($operator) . '</option>'; echo '</select></label><label class="field grow">Value<input name="search"></label><button class="primary-button" name="action" value="search_rows">Go</button></form></section>';
            $result = $_SESSION['query_result'] ?? null; unset($_SESSION['query_result']); if (is_array($result)) render_result($result);
        } elseif ($page === 'operations') {
            $count = $db->query('SELECT COUNT(*) AS total FROM ' . quote_identifier($table))->rows[0]['total'] ?? 0;
            echo '<section class="card"><header><h2>Table operations</h2><span>' . h($count) . ' row(s)</span></header><div class="operation-list">'
                . '<div><h3>Copy table</h3><p>Create a new table with the same structure.</p><form method="post" class="copy-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><input name="new_name" placeholder="new_table_name" required><label class="check"><input type="checkbox" name="copy_data" checked> Copy data</label><button class="primary-button" name="action" value="copy_table">Go</button></form></div>'
                . '<div><h3>Rename table</h3><p>Rename this table in the database.</p><form method="post" class="copy-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><input name="new_name" placeholder="new_name" required><button class="primary-button" name="action" value="rename_table">Go</button></form></div>'
                . '<div><h3>Move table</h3><p>Move table to another database.</p><form method="post" class="copy-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><input name="target_db" placeholder="target_database" required><button class="primary-button" name="action" value="move_table">Go</button></form></div>'
                . '<div><h3>Set AUTO_INCREMENT</h3><p>Change the next auto-increment value.</p><form method="post" class="copy-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><input name="value" type="number" min="1" placeholder="1" required><button class="primary-button" name="action" value="set_auto_increment">Go</button></form></div>'
                . '<div><h3>Set Collation</h3><p>Change the table character set and collation.</p><form method="post" class="copy-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><select name="collation"><option>utf8mb4_general_ci</option></select><button class="primary-button" name="action" value="set_collation">Go</button></form></div>'
                . '</div></section>'
                . '<section class="card"><header><h2>Maintenance</h2></header><div class="operation-list">'
                . '<div><h3>Optimize table</h3><p>Reclaim unused space and reorganize data.</p><form method="post" data-confirm="Optimize this table?"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><button class="secondary-button" name="action" value="optimize_table">Optimize</button></form></div>'
                . '<div><h3>Defragment table</h3><p>Rebuild indexes and reclaim space.</p><form method="post" data-confirm="Defragment this table now?"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><button class="secondary-button" name="action" value="defragment_table">Defragment</button></form></div>'
                . '<div><h3>Analyze table</h3><p>Update index distribution statistics.</p><form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><button class="secondary-button" name="action" value="analyze_table">Analyze</button></form></div>'
                . '<div><h3>Check table</h3><p>Verify table integrity.</p><form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><button class="secondary-button" name="action" value="check_table">Check</button></form></div>'
                . '<div><h3>Checksum table</h3><p>Compute a table checksum over all rows.</p><form method="post" data-confirm="Compute checksum for this table?"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><button class="secondary-button" name="action" value="checksum_table">Checksum</button></form></div>'
                . '<div><h3>Flush table</h3><p>Flush the table cache.</p><form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><button class="secondary-button" name="action" value="flush_table">Flush</button></form></div>'
                . '</div></section>'
                . '<section class="card"><header><h2>Destructive</h2></header><div class="operation-list">'
                . '<div><h3>Empty table</h3><p>Delete every row and reset auto-increment values.</p><form method="post" data-confirm="Empty this table permanently?"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><button class="danger-button" name="action" value="truncate_table">Empty table</button></form></div>'
                . '<div><h3>Remove table</h3><p>Drop the table, its rows, and all indexes.</p><form method="post" data-confirm="Drop this table permanently?"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><input type="hidden" name="table" value="' . h($table) . '"><button class="danger-button" name="action" value="drop_table">Drop table</button></form></div>'
                . '</div></section>';
        }
    } elseif ($page === 'operations' && $database !== null) {
        echo '<section class="card"><header><h2>Database operations</h2></header><div class="operation-list"><div><h3>Remove database</h3><p>Drop every table and all stored data in this database.</p>';
        if ($database === 'foxydb') echo '<span class="muted">The system database is protected.</span>'; else echo '<form method="post" data-confirm="Drop this database permanently?"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="db" value="' . h($database) . '"><button class="danger-button" name="action" value="drop_database">Drop database</button></form>';
        echo '</div></div></section>';
    }
    render_footer();
} catch (Throwable $exception) {
    if ($db !== null) {
        try { [, $databaseRows] = query_rows($db, 'SHOW DATABASES'); } catch (Throwable) { $databaseRows = []; }
    }
    render_header('Error', $config, $navigation ?? [], $database, $table, $page);
    echo '<div class="notice error"><strong>Request failed</strong><span>' . h(error_message($exception)) . '</span></div><a class="secondary-button" href="index.php">Return to server</a>';
    render_footer();
} finally {
    if ($db !== null) $db->close();
}
