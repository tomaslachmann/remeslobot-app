<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;

/** V pořádku: vrácený invokovatelný objekt nese odmítnutí v typu (`__invoke` s `@throws`). */
final class ReturnsInvokableRejecter
{
    /** @throws Rejection */
    public function check(): void
    {
        ($this->rejecting())();
    }

    private function rejecting(): InvokableRejecter
    {
        return new InvokableRejecter;
    }
}
