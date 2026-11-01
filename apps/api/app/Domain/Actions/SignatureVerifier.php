<?php

namespace App\Domain\Actions;

interface SignatureVerifier
{
    public function verify(Actor $actor, Action $action, ?string $signature): bool;
}
