<?php

namespace App\Domain\Actions;

final readonly class ActionContext
{
    public function __construct(
        public Actor $actor,
        public string $invocationId,
    ) {}

    public function companyId(): string
    {
        return $this->actor->companyId;
    }
}
