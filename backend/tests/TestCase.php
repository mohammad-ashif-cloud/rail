<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Hard stop before RefreshDatabase can touch a real database (e.g. when the suite runs inside
     * the Docker app container, whose environment points at the development MySQL server).
     */
    protected function setUpTraits()
    {
        $connection = config('database.default');
        $database = config("database.connections.{$connection}.database");

        if ($connection !== 'sqlite' || $database !== ':memory:') {
            throw new RuntimeException("Refusing to run tests against [{$connection}:{$database}]. Tests must use in-memory SQLite.");
        }

        return parent::setUpTraits();
    }
}
