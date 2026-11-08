<?php

use App\Domain\Proposals\Types\ProposalTypes;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\ApiContract;
use Tests\Support\Contract\ContractFixture;
use Tests\Support\Contracts;

/*
 * Kontrakt výpisu návrhů proti modulům druhů a uzavřenost variant složených přes `allOf`. Záměrně
 * bez `Proposals::registerTestModules()`: ty do registrů přidávají druhy, které kontrakt neuvádí.
 */

const OPEN_PROPOSALS_PATH = '/companies/{company}/proposals';

/** Povinné údaje o příjmu zprávy zákazníka (#674). */
const RECEIVED_VIA_SMS = ['channel' => 'sms', 'received_at' => '2026-11-09T08:14:59.123456Z'];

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

it('kontrakt má obsah každého druhu návrhu z registru přesně podle schématu modulu (#558)', function () {
    $schemas = json_decode(Contracts::read('openapi.json'), true, flags: JSON_THROW_ON_ERROR)['components']['schemas'];
    $object = json_encode(['$ref' => '#/components/schemas/JsonObject'], JSON_THROW_ON_ERROR);
    $mapping = [];

    foreach (app(ProposalTypes::class)->all() as $module) {
        $component = 'Open'.Str::studly($module->name()).'Proposal';
        $mapping[$module->name()] = "#/components/schemas/{$component}";

        expect($schemas[$component]['allOf'][1]['properties']['payload'] ?? null)
            ->toBe(json_decode($module->payloadSchema($object), true, flags: JSON_THROW_ON_ERROR), "{$component}: kontrakt se rozešel s modulem druhu návrhu, spusť pnpm contracts.");
    }

    expect($schemas['OpenProposal']['discriminator']['mapping'])->toBe($mapping);
});

it('přijme návrh, který odpovídá druhu', function () {
    matchOpenProposal();
    matchOpenProposal(['type' => 'question', 'payload' => ['kind' => 'weekend_reminders']]);
    matchOpenProposal(['customer_message' => ['customer' => null, 'text' => 'Kape mi baterie.', 'truncated' => false, ...RECEIVED_VIA_SMS]]);
    matchOpenProposal(['customer_message' => ['customer' => 'Jana Horáková', 'customer_short' => 'Horáková', 'text' => 'Kape mi baterie.', 'truncated' => true, ...RECEIVED_VIA_SMS]]);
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
    'zpráva zákazníka bez textu' => [['customer_message' => ['customer' => null, 'truncated' => false, ...RECEIVED_VIA_SMS]]],
    'neznámé pole ve zprávě zákazníka' => [['customer_message' => ['customer' => null, 'text' => 'x', 'truncated' => false, ...RECEIVED_VIA_SMS, 'extra' => 1]]],
    'zpráva zákazníka bez kanálu' => [['customer_message' => ['customer' => null, 'text' => 'x', 'truncated' => false, 'received_at' => RECEIVED_VIA_SMS['received_at']]]],
    'zpráva zákazníka bez času' => [['customer_message' => ['customer' => null, 'text' => 'x', 'truncated' => false, 'channel' => 'sms']]],
    'kanál zprávy zákazníka, který není text' => [['customer_message' => ['customer' => null, 'text' => 'x', 'truncated' => false, ...RECEIVED_VIA_SMS, 'channel' => null]]],
    'čas zprávy zákazníka, který není text' => [['customer_message' => ['customer' => null, 'text' => 'x', 'truncated' => false, ...RECEIVED_VIA_SMS, 'received_at' => 5]]],
]);

it('odmítne návrh bez `turn_id`: API ho posílá vždy, mimo tah jako null (#651)', function () {
    expect(fn () => matchOpenProposal(without: ['turn_id']))->toThrow(AssertionFailedError::class, 'neodpovídá kontraktu');
});
