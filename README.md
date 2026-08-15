# MyFoxyDB

MyFoxyDB is a PHP-FPM web administration interface for FoxyDB, inspired by the workflow of phpMyAdmin. It connects through `../library` and does not start, embed, or manage the FoxyDB daemon.

## Deploy

1. Copy `config/config.sample.php` to `config/config.php` and set the endpoint and TLS CA if using certificate verification.
2. Point an Nginx server block's `root` at this directory and pass `.php` files to PHP-FPM.
3. Make sure PHP 8.2+, `json`, `openssl`, and `mbstring` are enabled. The PHP-FPM user needs no FoxyDB data-directory access.

The default login endpoint is `127.0.0.1:2002`. The login password is held in the server-side PHP session for the duration of the session and is never written to the application configuration.

Example Nginx location:

```nginx
root /var/www/myfoxydb;
location / { try_files $uri $uri/ /index.php?$query_string; }
location ~ \.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass unix:/run/php/php8.2-fpm.sock;
}
location ~ /(?:config|includes)/ { deny all; }
```

The application includes CSRF protection, escaped output, identifier validation, TLS-only defaults, and server-side result limits. Use an HTTPS reverse proxy and restrict access to trusted administrators.

## Local Test Server

From this directory, run:

```console
php -S 127.0.0.1:8080 route.php
```

Then open `http://127.0.0.1:8080/`. This router is only for local testing; production deployments should use Nginx with PHP-FPM.

Current features include:

- phpMyAdmin-style database tree, breadcrumbs, and server/database/table tabs
- database and table creation and removal
- paginated row browsing, sorting, searching, inserting, editing, and deleting
- schema and index inspection and index creation/removal
- SQL execution and single-statement file import
- FoxyDB-native SQL export for databases and tables
- global variable inspection, table compaction, truncation, and dropping

FoxyDB accepts one SQL statement per request and does not support MySQL-only features such as `ALTER TABLE`, joins, transactions, views, or stored procedures. MyFoxyDB intentionally does not display controls for unsupported operations.
