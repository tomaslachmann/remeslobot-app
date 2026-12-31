<?php

namespace Tests\Support\Rules;

use App\Domain\Actions\Action;
use App\Domain\Company\Persona\TradesmanAddress;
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

    public function staysOff(): string
    {
        return 'Tohle sama dělat nebudu.';
    }

    public function endedOff(TradesmanAddress $address): string
    {
        return 'Dohodu zruším.';
    }

    public function does(TradesmanAddress $address): string
    {
        return 'Zkušební činnost budu dělat.';
    }

    public function actsAlone(TradesmanAddress $address): string
    {
        return 'Zkušební činnost pošlu sama.';
    }

    public function staysSilent(TradesmanAddress $address): string
    {
        return 'O zkušební činnosti se neozvu.';
    }
}
