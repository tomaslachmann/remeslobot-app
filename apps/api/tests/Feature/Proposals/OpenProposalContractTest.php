<?php

use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\QuestionContents;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\ApiContract;
use Tests\Support\Contract\ContractFixture;
use Tests\Support\Contracts;

/*
 * Kontrakt výpisu návrhů proti registrům a uzavřenost variant složených přes `allOf`. Záměrně bez
 * `Proposals::registerTestModules()`: ty do registrů přidávají druhy, které kontrakt neuvádí.
 * TODO(#558): porovnání s registry odpadne, až kontrakt registry sám iteruje.
 */

const OPEN_PROPOSALS_PATH = '/companies/{company}/proposals';

/**
 * Výpis s jedním návrhem, který kontrakt přijímá; `$override` přepíše nebo doplní jeho pole, `$without` je vynechá.
 *
 * @param  array<string, mixed>  $override
 * @param  list<string>  $without
 */
function matchOpenProposal(array $override = [], array $without = []): void
{
    ApiContract::matches(ContractFixture::response(['proposals' => [array_diff_key([
        'id' => '00000000-0000-4000-8000-000000000001',
        'type' => 'notice',
        'status' => 'pending',
        'payload' => ['text' => 'Hotovo.'],
        'appointments' => [],
        'answer_options' => [],
        'free_text_field' => null,
        'requires_signature' => false,
        'created_at' => '2026-11-09T08:15:00Z',
        'room_id' => null,
        'turn_id' => '00000000-0000-4000-8000-000000000003',
        ...$override,
    ], array_flip($without))]]), 'GET', OPEN_PROPOSALS_PATH);
}

it('kontrakt uvádí právě druhy návrhů a obsahy otázky z registrů', function () {
    $schemas = json_decode(Contracts::read('openapi.json'), true)['components']['schemas'];
    $questions = $schemas['OpenQuestionProposal']['allOf'][1]['properties']['payload']['oneOf'];
    $kinds = array_merge(...array_map(fn (array $question) => $question['properties']['kind']['enum'], $questions));

    expect(array_keys($schemas['OpenProposal']['discriminator']['mapping']))->toEqualCanonicalizing(app(ProposalTypes::class)->names())
        ->and($kinds)->toEqualCanonicalizing(app(QuestionContents::class)->names());
});

it('přijme návrh, který odpovídá druhu', function () {
    matchOpenProposal();
    matchOpenProposal(['type' => 'question', 'payload' => ['kind' => 'weekend_reminders']]);
    matchOpenProposal(['customer_message' => ['customer' => null, 'text' => 'Kape mi baterie.', 'truncated' => false]]);
    matchOpenProposal(['customer_message' => ['customer' => 'Jana Horáková', 'customer_short' => 'Horáková', 'text' => 'Kape mi baterie.', 'truncated' => true]]);
    matchOpenProposal(['turn_id' => null]);
});

it('odmítne odpověď, která neodpovídá druhu návrhu', function (array $override) {
    expect(fn () => matchOpenProposal($override))->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
})->with([
    'neznámé pole návrhu' => [['extra' => 1]],
    'neznámé pole v obsahu' => [['payload' => ['text' => 'Hotovo.', 'extra' => 1]]],
    'obsah jiného druhu' => [['type' => 'question']],
    'neplatné společné pole' => [['id' => null]],
    'tah, který není ID' => [['turn_id' => 5]],
    'termín bez povinného údaje' => [['appointments' => [['appointment_id' => '00000000-0000-4000-8000-000000000002']]]],
    'zpráva zákazníka bez textu' => [['customer_message' => ['customer' => null, 'truncated' => false]]],
    'neznámé pole ve zprávě zákazníka' => [['customer_message' => ['customer' => null, 'text' => 'x', 'truncated' => false, 'extra' => 1]]],
]);

it('odmítne návrh bez `turn_id`: API ho posílá vždy, mimo tah jako null (#651)', function () {
    expect(fn () => matchOpenProposal(without: ['turn_id']))->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});
