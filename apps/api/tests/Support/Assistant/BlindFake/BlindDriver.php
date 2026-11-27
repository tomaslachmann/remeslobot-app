<?php

namespace Tests\Support\Assistant\BlindFake;

use App\Domain\Ai\Effort;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\Driver;
use App\Domain\Ai\Model;
use App\Domain\Ai\Thinking;

/**
 * Ovladač `fake` v testech: stejný sdílený {@see FakeModel}, jen obalený {@see BlindModel}.
 * Nahrazuje `FakeDriver` v kontejneru ({@see BlindFake::install()}), takže ho dostane každý test bez úprav.
 */
final readonly class BlindDriver implements Driver
{
    public function __construct(private FakeModel $model) {}

    public function name(): string
    {
        return 'fake';
    }

    public function model(?string $id = null): Model
    {
        return new BlindModel($this->model);
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort, ?string $id = null): void
    {
        $this->model->assertSupports($thinking, $effort);
    }
}
