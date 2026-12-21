<?php

// Loaded by the register() of a provider of the test app's own (tests/fixture/setup.sh),
// while Laravel does not know its deferred services yet. With
// CAIRO_LARAVEL_TEST_REDIS_REGISTER and the phpredis client (tests/PhpRedisTest.php): a
// service that a provider's register() made keeps a connection whose config asks for a
// persistent socket.

if (!getenv('CAIRO_LARAVEL_TEST_REDIS_REGISTER') || getenv('CAIRO_LARAVEL_TEST_REDIS_CLIENT') !== 'phpredis' || !extension_loaded('redis')) {
    return;
}

$server = [
    'host' => getenv('CAIRO_LARAVEL_TEST_REDIS_HOST'),
    'port' => getenv('CAIRO_LARAVEL_TEST_REDIS_PORT') ?: '6379',
    'database' => getenv('CAIRO_LARAVEL_TEST_REDIS_DB') ?: '15',
];
// The manager keeps the config it is made with: the routes' connection is in it too.
config([
    'database.redis.client' => 'phpredis',
    'database.redis.pooled' => $server,
    'database.redis.registered' => $server + ['options' => ['persistent' => true, 'persistent_id' => 'cairo-registered']],
]);
// As a package does that needs Redis in register(): Laravel's provider of it is deferred.
app()->register(Illuminate\Redis\RedisServiceProvider::class);
app()->instance('cairo-test.registered', app('redis')->connection('registered'));
