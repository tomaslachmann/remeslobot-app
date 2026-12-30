<?php

namespace Tests\Support\Rules;

use App\Domain\Actions\Action;
use App\Domain\Rules\Activities\OptionalActivity;

/** Druhá volitelná činnost, dokud má aplikace jen jednu: dohody o různých činnostech platí vedle sebe (scénář 49). */
final readonly class TestActivity implements OptionalActivity
{
    public const string NAME = 'test_activity';

    public function name(): string
    {
        return self::NAME;
    }

    public function action(): string
    {
        return Action::class;
    }

    public function sentence(bool $enabled): string
    {
        return $enabled ? 'Zkušební činnost dělej.' : 'Zkušební činnost nedělej.';
    }
}
