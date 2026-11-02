<?php

namespace Tests;

use App\Support\Tenancy\Connections;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /**
     * Záznamy volání modelu jdou vlastním spojením mimo transakci volajícího;
     * v testech se vrací stejně jako hlavní spojení.
     *
     * @var list<string>
     */
    protected array $connectionsToTransact = [Connections::APP, Connections::LOG];

    protected function setUp(): void
    {
        parent::setUp();

        // Testy nikdy nevolají síť; HTTP jen přes Http::fake.
        Http::preventStrayRequests();
    }
}
