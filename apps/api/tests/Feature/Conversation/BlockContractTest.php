<?php

use App\Domain\Calendar\AppointmentState;
use App\Domain\Conversation\Blocks\BlockTypes;
use App\Http\OpenApi\Blocks\ConversationBlockToSchema;
use Tests\Support\Contracts;

/*
 * Tvar bloků v kontraktu (#219, review S1): aplikace (#171) dostane pro každý druh bloku přesné
 * schéma slotů, totéž, proti kterému API sloty při zápisu ověřuje. Rozejdou-li se, spusť
 * `pnpm contracts`.
 */

it('kontrakt má blok každého druhu z registru se sloty přesně podle schématu modulu', function () {
    $schemas = json_decode(Contracts::read('openapi.json'), true, flags: JSON_THROW_ON_ERROR)['components']['schemas'];
    $modules = app(BlockTypes::class)->all();
    $mapping = [];

    foreach ($modules as $module) {
        $component = ConversationBlockToSchema::component($module->name());
        $mapping[$module->name()] = "#/components/schemas/{$component}";
        $hint = "{$component}: kontrakt se rozešel s modulem druhu bloku, spusť pnpm contracts.";

        expect($schemas[$component]['properties']['type'] ?? null)->toBe(['type' => 'string', 'enum' => [$module->name()]], $hint)
            ->and($schemas[$component]['properties']['slots'] ?? null)->toEqual(json_decode($module->schema(), true, flags: JSON_THROW_ON_ERROR), $hint)
            ->and($schemas[$component]['required'])->toBe(['type', 'slots']);
    }

    expect($modules)->not->toBeEmpty()
        ->and($schemas['ConversationBlock']['discriminator'])->toBe(['propertyName' => 'type', 'mapping' => $mapping])
        ->and($schemas['ConversationEntryResource']['properties']['block'])->toBe(['anyOf' => [['$ref' => '#/components/schemas/ConversationBlock'], ['type' => 'null']]])
        ->and($schemas['ConversationEntryResource']['properties']['turn_id'])->toBe(['type' => ['string', 'null']]);
});

it('termíny v návrhu a blocích mají v kontraktu všechny stavy z kalendáře', function () {
    $schemas = json_decode(Contracts::read('openapi.json'), true, flags: JSON_THROW_ON_ERROR)['components']['schemas'];
    $states = array_column(AppointmentState::cases(), 'value');
    $appointments = $schemas['OpenProposalBase']['properties']['appointments'];

    expect($appointments['items']['properties']['state']['enum'])->toBe($states);

    foreach (['ScheduleDayBlock', 'ScheduleWeekBlock', 'ScheduleMonthBlock', 'FreeTimeBlock', 'VisitsBlock'] as $block) {
        $slots = $schemas[$block]['properties']['slots']['properties'];
        $parts = $slots['appointments'] ?? $slots['visits'];
        expect($parts['items']['properties']['state']['enum'])->toBe($states, $block);
    }
});
