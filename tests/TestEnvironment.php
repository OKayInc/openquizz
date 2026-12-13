<?php

namespace Tests;

use Illuminate\Foundation\Application;
use RuntimeException;

final class TestEnvironment
{
    public static function verify(Application $app, bool $concurrency = false): void
    {
        $config = $app['config'];
        if ($app->configurationIsCached() || ! $app->environment('testing')
            || $config->get('app.env') !== 'testing'
            || $config->get('cache.default') !== 'array'
            || $config->get('session.driver') !== 'array'
            || $config->get('mail.default') !== 'array'
            || $config->get('queue.default') !== 'sync') {
            throw new RuntimeException('Refusing to run tests without isolated Laravel test settings. Use a separate development checkout or CI.');
        }

        // Check the resolved config without opening a connection. A URL or
        // read/write override can replace a seemingly safe database name.
        $name = $config->get('database.default');
        $db = $config->get("database.connections.$name", []);
        $sqlite = $name === 'sqlite' && ($db['database'] ?? null) === ':memory:';
        $maria = $concurrency && getenv('TRIVIA_MARIADB_CONCURRENCY') === '1'
            && $name === 'mariadb' && ($db['database'] ?? null) === 'trivia_test_m3_concurrency'
            && ($db['host'] ?? null) === '127.0.0.1' && ($db['unix_socket'] ?? '') === '';

        if ((! $sqlite && ! $maria) || ($db['driver'] ?? null) !== $name
            || ($db['url'] ?? '') !== '' || isset($db['read']) || isset($db['write'])) {
            throw new RuntimeException('Refusing to run tests on this database. Use in-memory SQLite or the dedicated MariaDB concurrency job.');
        }
    }
}
