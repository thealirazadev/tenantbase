<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in('Feature');
uses(TestCase::class)->in('Unit');

/**
 * The database cache store runs on its own connection, outside the
 * RefreshDatabase transaction, so its rows outlive a test. Tests that use it
 * clear its tables before and after.
 */
function clearDatabaseCache(): void
{
    $connection = Cache::store('database')->getStore()->getConnection();
    $connection->table('cache')->delete();
    $connection->table('cache_locks')->delete();
}
