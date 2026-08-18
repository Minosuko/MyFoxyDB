<?php

declare(strict_types=1);

function nav_icon(string $name): string
{
    return '<span class="icon icon-' . h($name) . '" aria-hidden="true"></span>';
}

function render_header(string $title, array $config, array $navigation, ?string $database, ?string $table, string $page): void
{
    $app = (string) ($config['app_name'] ?? 'MyFoxyDB');
    $server = $_SESSION['connection']['host'] . ':' . $_SESSION['connection']['port'];
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . strip_tags(h($title)) . ' - ' . h($app) . '</title><link rel="stylesheet" href="assets/app.css"><link rel="stylesheet" href="assets/tables.css"></head><body>';
    echo '<header class="mobile-header"><button class="tree-toggle" type="button" data-tree-toggle aria-controls="database-navigation" aria-expanded="false">Menu</button><a href="index.php" class="mobile-brand">' . h($app) . '</a></header>';
    echo '<button class="nav-backdrop" type="button" data-tree-backdrop aria-label="Close navigation"></button>';
    echo '<aside class="navigation" id="database-navigation" data-tree><div class="logo"><a href="index.php"><span class="fox">F</span><strong>MyFoxy</strong><em>DB</em></a></div>'
        . '<div class="tree-tools"><a href="index.php" title="Home" aria-label="Home">' . nav_icon('home') . '</a><button type="button" data-tree-collapse title="Collapse all" aria-label="Collapse all databases">' . nav_icon('collapse') . '</button></div>'
        . '<div class="filter"><input type="search" placeholder="Filter databases" aria-label="Filter databases" data-tree-filter></div><nav class="db-tree" aria-label="Databases">';
    foreach ($navigation as $databaseName => $tables) {
        $open = $database === $databaseName;
        echo '<section class="tree-database' . ($open ? ' open' : '') . '" data-tree-item data-name="' . h($databaseName) . '"><div><button type="button" class="tree-expander" aria-label="Toggle ' . h($databaseName) . ' tables" aria-expanded="' . ($open ? 'true' : 'false') . '">+</button>'
            . '<a href="' . h(context_url('database', $databaseName)) . '">' . nav_icon('database') . '<span>' . h($databaseName) . '</span></a></div><ul>';
        foreach ($tables as $tableName) {
            echo '<li data-tree-item data-name="' . h($databaseName . ' ' . $tableName) . '"><a class="' . ($table === $tableName ? 'active' : '') . '" href="' . h(context_url('browse', $databaseName, $tableName)) . '">' . nav_icon('table') . h($tableName) . '</a></li>';
        }
        echo '</ul></section>';
    }
    echo '</nav></aside><div class="workspace"><header class="server-bar"><div class="breadcrumbs"><a href="index.php">' . nav_icon('server') . h($server) . '</a>';
    if ($database !== null) echo '<span>/</span><a href="' . h(context_url('database', $database)) . '">' . nav_icon('database') . h($database) . '</a>';
    if ($table !== null) echo '<span>/</span><a href="' . h(context_url('browse', $database, $table)) . '">' . nav_icon('table') . h($table) . '</a>';
    echo '</div><div class="account"><span>' . h($_SESSION['connection']['username']) . '</span><form method="post"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><button name="action" value="logout" class="link-button">Log out</button></form></div></header>';
    render_tabs($database, $table, $page);
    echo '<main class="main"><div class="title-row"><div><h1>' . h($title) . '</h1><p>' . ($table !== null ? 'Table administration' : ($database !== null ? 'Database administration' : 'Server administration')) . '</p></div></div>';
    foreach (flashes() as $flash) echo '<div class="notice ' . h($flash['type']) . '"><strong>' . ($flash['type'] === 'error' ? 'Error' : 'Success') . '</strong><span>' . h($flash['message']) . '</span></div>';
}

function render_tabs(?string $database, ?string $table, string $page): void
{
    $tabs = $table !== null ? [
        'browse' => ['Browse', 'browse'], 'structure' => ['Structure', 'structure'], 'sql' => ['SQL', 'sql'],
        'search' => ['Search', 'search'], 'insert' => ['Insert', 'insert'], 'export' => ['Export', 'export'],
        'operations' => ['Operations', 'operations'],
    ] : ($database !== null ? [
        'database' => ['Structure', 'structure'], 'sql' => ['SQL', 'sql'], 'create_table' => ['Create table', 'insert'],
        'export' => ['Export', 'export'], 'operations' => ['Operations', 'operations'],
    ] : [
        'server' => ['Databases', 'database'], 'sql' => ['SQL', 'sql'], 'variables' => ['Variables', 'variables'],
    ]);
    echo '<nav class="tabs">';
    foreach ($tabs as $route => [$label, $icon]) {
        echo '<a class="' . ($page === $route ? 'active' : '') . '"' . ($page === $route ? ' aria-current="page"' : '') . ' href="' . h(context_url($route, $database, $table)) . '">' . nav_icon($icon) . h($label) . '</a>';
    }
    echo '</nav>';
}

function render_footer(): void
{
    echo '</main><footer>MyFoxyDB &middot; FoxyDB web administration</footer></div><script src="assets/app.js"></script></body></html>';
}

function render_login(array $config, ?string $error = null): void
{
    $app = (string) ($config['app_name'] ?? 'MyFoxyDB');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Welcome - ' . h($app) . '</title><link rel="stylesheet" href="assets/app.css"></head><body class="login-page">'
        . '<main class="login-box"><div class="login-logo"><span class="fox">F</span><div><strong>MyFoxy</strong><em>DB</em><small>FoxyDB administration</small></div></div><h1>Welcome to MyFoxyDB</h1><p>Sign in to your FoxyDB server.</p>';
    if ($error !== null) echo '<div class="notice error"><strong>Connection failed</strong><span>' . h($error) . '</span></div>';
    echo '<form method="post" class="login-form"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="login">'
        . '<label>Server<div class="joined"><input name="host" value="' . h($_POST['host'] ?? $config['host']) . '" required><input name="port" type="number" min="1" max="65535" value="' . h($_POST['port'] ?? $config['port']) . '" required></div></label>'
        . '<label>Username<input name="username" value="' . h($_POST['username'] ?? '') . '" autocomplete="username" required autofocus></label>'
        . '<label>Password<input name="password" type="password" autocomplete="current-password" required></label><label>SSL mode<select name="ssl_mode">';
    foreach (['DISABLED', 'REQUIRED', 'VERIFY_CA', 'VERIFY_IDENTITY'] as $mode) {
        $label = $mode === 'DISABLED' ? 'DISABLED (plaintext)' : $mode;
        echo '<option value="' . $mode . '"' . ($mode === ($_POST['ssl_mode'] ?? $config['ssl_mode']) ? ' selected' : '') . '>' . $label . '</option>';
    }
    echo '</select></label><button class="primary-button">Log in</button></form><p class="login-help">PHP-FPM connects to FoxyDB using the official PHP library.</p></main></body></html>';
}

function render_result(array $result): void
{
    echo '<section class="card query-result"><header><h2>Query result</h2><code>' . h($result['sql']) . '</code></header>';
    if ($result['kind'] === 'rows') {
        echo '<div class="result-summary">Showing ' . count($result['rows']) . ' row(s)</div>';
        render_data_table($result['columns'], $result['rows']);
    } else {
        echo '<div class="result-summary success-text">Query completed. ' . h($result['affected']) . ' row(s) affected.';
        if ($result['insert_id'] !== null) echo ' Last insert ID: ' . h($result['insert_id']) . '.';
        echo '</div>';
    }
    echo '</section>';
}

function render_data_table(array $columns, array $rows): void
{
    echo '<div class="table-scroll"><table class="data-table"><thead><tr>';
    foreach ($columns as $column) echo '<th>' . h($column) . '</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr>'; foreach ($columns as $column) echo '<td>' . h($row[$column] ?? null) . '</td>'; echo '</tr>';
    }
    if ($rows === []) echo '<tr><td colspan="' . max(1, count($columns)) . '" class="empty-cell">No rows found.</td></tr>';
    echo '</tbody></table></div>';
}
