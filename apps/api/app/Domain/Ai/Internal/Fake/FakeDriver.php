<?php

namespace App\Domain\Ai\Internal\Fake;

use App\Domain\Ai\Effort;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\Driver;
use App\Domain\Ai\Model;
use App\Domain\Ai\Thinking;

/**
 * Pevné odpovědi pro testy, žádná síť. Vrací sdílený {@see FakeModel}, který si test připraví.
 */
final readonly class FakeDriver implements Driver
{
    public function __construct(private FakeModel $model) {}

    public function name(): string
    {
        return 'fake';
    }

    public function model(?string $id = null): Model
    {
        return $this->model;
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort, ?string $id = null): void
    {
        $this->model->assertSupports($thinking, $effort);
    }
}
