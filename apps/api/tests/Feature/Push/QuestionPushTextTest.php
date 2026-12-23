<?php

use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\Question\Contents\AppointmentTime\TimeContent;
use App\Domain\Push\Categories\PushCategories;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/*
 * Znění oznámení o otázce (#1235): řemeslník vidí lidské znění z obsahu karty, ne ISO časy a pokyn pro Báru.
 */

/** @param array<string, mixed> $payload */
function questionPushText(array $payload): string
{
    $proposal = new Proposal(['type' => 'question', 'subject_type' => 'room', 'subject_id' => (string) Str::uuid7(), 'payload' => $payload, 'status' => 'pending']);
    $proposal->id = (string) Str::uuid7();
    $proposal->created_at = CarbonImmutable::now();

    return app(PushCategories::class)->get('question')->text(new OpenProposal($proposal, new AnswerOptions([]), [], null, null, null));
}

it('karta jiného času: oznámení říká čas česky a bez pokynu pro Báru', function () {
    $text = questionPushText(['kind' => 'appointment_time', 'appointment_id' => (string) Str::uuid7(), 'version' => 2, 'parts' => [['starts_at' => '2026-11-26T09:00:00+01:00', 'ends_at' => '2026-11-26T11:00:00+01:00']], 'held_parts' => [['starts_at' => '2026-11-25T09:00:00+01:00', 'ends_at' => '2026-11-25T10:00:00+01:00']]]);

    expect($text)->toBe('Místo podrženého času středa 25. 11. od 9:00 do 10:00, který ti nevyhovoval, navrhuji zákazníkovi jiný čas: čtvrtek 26. 11. od 9:00 do 11:00. Potvrdíš ho, nebo napíšeš jiný?')
        ->not->toContain('2026-11-26')->not->toContain('appointment')->not->toContain('řekni');
});

it('karta s časem, který řekl řemeslník, ale nestihne na něj cestu: oznámení upozorní, tah se zákazníkem o cestě neví', function () {
    $payload = ['kind' => 'appointment_time', 'appointment_id' => (string) Str::uuid7(), 'version' => 2, 'parts' => [['starts_at' => '2026-11-26T09:00:00+01:00', 'ends_at' => '2026-11-26T11:00:00+01:00']], 'held_parts' => [['starts_at' => '2026-11-25T09:00:00+01:00', 'ends_at' => '2026-11-25T10:00:00+01:00']], 'misses_travel' => true];

    expect(questionPushText($payload))->toEndWith('od 9:00 do 11:00. Podle výpočtu v tomhle čase nestihneš cestu k zákazníkovi nebo od něj. Potvrdíš ho, nebo napíšeš jiný?')
        ->and(app(TimeContent::class)->relayedQuestion($payload))->not->toBeNull()->not->toContain('cestu');
});

it('podržení čeká na řemeslníka: oznámení neříká názvy možností', function () {
    $text = questionPushText(['kind' => 'appointment_request', 'appointment_id' => (string) Str::uuid7(), 'version' => 1]);

    expect($text)->toBe('Zákazník si podržel termín a čeká na tvoje potvrzení. Potvrdíš ho, mám mu navrhnout jiný čas, nebo ho odmítneš?');
});

it('otázka větou: oznámení říká její text', function () {
    expect(questionPushText(['kind' => 'text', 'text' => 'Kolik to bude stát?']))->toBe('Kolik to bude stát?');
});
