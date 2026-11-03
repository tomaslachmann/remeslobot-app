<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

/**
 * Chyba: invokovatelný objekt s odmítnutím vrácený jako `callable` nebo `mixed`. Takový návratový
 * typ `__invoke` s `@throws` nenese, takže volající o odmítnutí neví.
 */
final class ReturnsInvokableAsCallable
{
    public function check(): void
    {
        ($this->rejecting())();
        $this->anything();
    }

    private function rejecting(): callable
    {
        return new InvokableRejecter;
    }

    private function anything(): mixed
    {
        return new InvokableRejecter;
    }
}
