<?php

declare(strict_types=1);

/*
 * Keeps PHP's driver-specific PDO classes (PHP 8.4+) working with Swoole's PDO drivers.
 *
 * Swoole replaces PHP's pgsql and sqlite PDO drivers with coroutine-aware copies by
 * unregistering PHP's driver and registering its own. Unregistering also removes the
 * driver's class, so PDO::connect() returns plain PDO objects instead of Pdo\Pgsql or
 * Pdo\Sqlite, and methods such as Pdo\Pgsql::getNotify() (Symfony Messenger) are missing.
 *
 * Usage: php patch-swoole.php SOURCE_DIR
 *
 * SOURCE_DIR holds Swoole's PECL sources with their package.xml, as pecl install
 * expects for a local directory.
 */

$source = $argv[1] ?? null;
$manifest = $source.'/package.xml';
if (null === $source || !is_file($manifest)) {
    fwrite(STDERR, "Usage: php patch-swoole.php SOURCE_DIR\n");
    exit(1);
}

$patch = static function (string $file, string $search, string $replacement) use ($source, $manifest): void {
    $path = $source.'/'.$file;
    $code = file_get_contents($path);
    if (false === $code || 1 !== substr_count($code, $search)) {
        fwrite(STDERR, sprintf("Cannot patch %s: the expected code is not there exactly once.\n", $file));
        exit(1);
    }
    file_put_contents($path, str_replace($search, $replacement, $code));

    // Keep the package's checksum of the file in step for pecl install.
    $xml = file_get_contents($manifest);
    $pattern = sprintf('/(<file md5sum=")[0-9a-f]{32}(" name="%s")/', preg_quote($file, '/'));
    $xml = preg_replace($pattern, '${1}'.md5_file($path).'${2}', (string) $xml, -1, $count);
    if (1 !== $count) {
        fwrite(STDERR, sprintf("Cannot update the checksum of %s in package.xml.\n", $file));
        exit(1);
    }
    file_put_contents($manifest, $xml);
};

// PostgreSQL: register Pdo\Pgsql again for Swoole's driver. Its methods work on the
// database handle, which Swoole's copy of the driver defines exactly as PHP does.
$patch(
    'ext-src/swoole_pgsql.cc',
    <<<'C'
        php_pdo_unregister_driver(&swoole_pdo_pgsql_driver);
        php_pdo_register_driver(&swoole_pdo_pgsql_driver);
    }
    C,
    <<<'C'
        php_pdo_unregister_driver(&swoole_pdo_pgsql_driver);
        php_pdo_register_driver(&swoole_pdo_pgsql_driver);
    #if PHP_VERSION_ID >= 80400
        // Unregistering PHP's driver also removed its Pdo\Pgsql class.
        zend_class_entry *pgsql_ce = (zend_class_entry *) zend_hash_str_find_ptr(CG(class_table), ZEND_STRL("pdo\\pgsql"));
        if (pgsql_ce) {
            php_pdo_register_driver_specific_ce(&swoole_pdo_pgsql_driver, pgsql_ce);
        }
    #endif
    }
    C,
);

// SQLite: keep PHP's own driver. Pdo\Sqlite needs fields that Swoole's copy of the
// database handle lacks, and SQLite's local file I/O stays blocking under coroutines.
$patch(
    'ext-src/swoole_sqlite.cc',
    <<<'C'
        php_pdo_unregister_driver(&swoole_pdo_sqlite_driver);
        php_pdo_register_driver(&swoole_pdo_sqlite_driver);
    }

    void php_swoole_sqlite_mshutdown() {
        php_pdo_unregister_driver(&swoole_pdo_sqlite_driver);
    }
    C,
    <<<'C'
        // PHP's own SQLite driver stays registered (see patch-swoole.php).
    }

    void php_swoole_sqlite_mshutdown() {
    }
    C,
);

echo "Patched Swoole's PDO driver registration.\n";
