<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\EnquiryOfTurn\EnquiryOfTurn;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\TurnKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\CleanDatabase;

/*
 * Sdílené místo poptávky (#1188) samo hlídá, že zakládá jen novou poptávku (review #1206, L2): s vybranou
 * otevřenou zakázkou nebo s otevřenými zakázkami, kvůli kterým nová nevzniká, je založení chyba volajícího,
 * ne druhá poptávka na tutéž práci.
 */

uses(CleanDatabase::class);

function enquiryRun(Appointments $scene): ToolRun
{
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Customer, RoomTurnSubject::NAME, HoldTurns::room($scene), null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    return new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($scene->company->id, $scene->workerId));
}

it('s jedinou otevřenou zakázkou sdílené místo poptávku nezaloží ani na přímé volání', function () {
    $scene = Appointments::scene();
    $run = enquiryRun($scene);
    $enquiry = EnquiryOfTurn::of($run, 'enquiry-key', null);
    assert($enquiry instanceof EnquiryOfTurn);

    expect(fn () => $enquiry->open($run, 'Výměna baterie', 'enquiry-key'))->toThrow(LogicException::class)
        ->and(HoldTurns::enquiries($scene))->toBe([]);
});

it('nová práce bez separate_job u zákazníka s otevřenou zakázkou: sdílené místo poptávku nezaloží', function () {
    $scene = Appointments::scene();
    $run = enquiryRun($scene);
    $enquiry = EnquiryOfTurn::forNewWork($run, 'enquiry-key', false);
    assert($enquiry instanceof EnquiryOfTurn);

    expect(fn () => $enquiry->open($run, 'Výměna baterie', 'enquiry-key'))->toThrow(LogicException::class)
        ->and(HoldTurns::enquiries($scene))->toBe([]);
});
