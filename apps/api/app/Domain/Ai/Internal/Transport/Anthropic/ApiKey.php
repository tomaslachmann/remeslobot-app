<?php

namespace App\Domain\Ai\Internal\Transport\Anthropic;

use App\Domain\Ai\Internal\Transport\Http\Authentication;

final readonly class ApiKey implements Authentication
{
    public function __construct(private string $key) {}

    public function headers(): array
    {
        return ['x-api-key' => $this->key];
    }
}
