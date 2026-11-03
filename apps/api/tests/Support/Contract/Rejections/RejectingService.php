<?php

namespace Tests\Support\Contract\Rejections;

use App\Domain\Actions\Rejection;

/** Doménová služba, která odmítnutí vyhodí uvnitř; kontroler ji jen zavolá. */
final class RejectingService
{
    /** @throws Rejection */
    public function check(): void
    {
        throw new Rejection('service_rejected', 'Odmítnutí ze služby.');
    }
}
