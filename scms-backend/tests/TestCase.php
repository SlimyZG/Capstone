<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUpTraits()
    {
        // Hard safety guard BEFORE RefreshDatabase or any DB trait can run.
        if (
            config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
        ) {
            throw new \RuntimeException(
                'Unsafe test database configuration detected (' . config('database.default') . '). Automated tests must run exclusively against sqlite :memory:.'
            );
        }

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Prevent any unmocked external HTTP calls during automated test runs.
        Http::preventStrayRequests();
    }
}
