<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposals;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Skutečné předání z tahu (#645): odkazy, které založí tah, vedou ke zprávě zákazníka, kterou
 * dostane řemeslník na kartě.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

it('předání z tahu, který selhal, řekne, kdo a co chtěl: všechny vstupy tahu vzal, text je poslední', function () {
    $company = Companies::create('Hájek instalatérství');
    People::create($company, 'Jana Horáková', '+420777123456');
    Rooms::sms($company, '+420777123456', 'Dobrý den.');
    $room = (string) Rooms::sms($company, '+420777123456', 'Kape mi baterie.')->roomId;
    FakeModel::swap([fn () => throw ModelFailed::because('Anthropic nedostupný.')]);

    expect(fn () => dispatch(new RunAssistantTurn($company->id, 'room', $room, AssistantMode::Customer)))->toThrow(TurnFailed::class);

    /** @var list<OpenProposal> $open */
    $open = CompanyContext::run($company->id, fn () => app(Proposals::class)->waiting());

    expect($open)->toHaveCount(1)
        ->and($open[0]->customerMessage?->customer)->toBe('Jana Horáková')
        ->and($open[0]->customerMessage?->text)->toBe('Kape mi baterie.');
});
