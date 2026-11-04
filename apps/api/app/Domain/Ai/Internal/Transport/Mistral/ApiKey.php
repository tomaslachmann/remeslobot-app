<?php

namespace App\Domain\Ai\Internal\Transport\Mistral;

use App\Domain\Ai\Internal\Transport\Http\Authentication;

final readonly class ApiKey implements Authentication
{
    public function __construct(private string $key) {}

    public function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->key];
    }
}
