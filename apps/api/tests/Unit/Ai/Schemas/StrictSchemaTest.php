<?php

use App\Domain\Ai\Schemas\StrictSchema;

/*
 * Sdílený stavitel striktních schémat pro model (review sloučení #460, L1): krystalizace, bloky
 * rozhovoru i nástroje tahu staví objekt jedním místem. Objekt má všechny vlastnosti povinné
 * a žádné další, i když je vnořený.
 */

it('objekt má všechny vlastnosti povinné v pořadí vlastností a nic navíc', function () {
    expect(StrictSchema::object(['b' => ['type' => 'string'], 'a' => ['type' => 'integer']]))->toBe([
        'type' => 'object',
        'properties' => ['b' => ['type' => 'string'], 'a' => ['type' => 'integer']],
        'required' => ['b', 'a'],
        'additionalProperties' => false,
    ]);
});

it('vnořený objekt je striktní stejně jako vnější', function () {
    $schema = StrictSchema::object(['parts' => ['type' => 'array', 'items' => StrictSchema::object(['start' => ['type' => 'string']])]]);

    expect($schema['properties']['parts']['items'])
        ->toBe(['type' => 'object', 'properties' => ['start' => ['type' => 'string']], 'required' => ['start'], 'additionalProperties' => false])
        ->and($schema['additionalProperties'])->toBeFalse();
});

it('JSON varianta vloží schémata vlastností beze změny tvaru (prázdný objekt zůstane objektem)', function () {
    $json = StrictSchema::objectJson(['day' => '{"type":"string","pattern":"^\\\\d{4}$"}', 'meta' => '{"type":"object","properties":{}}', 'note' => '{"type":"string","description":"Čas/den"}']);

    expect($json)->toBe('{"type":"object","properties":{"day":{"type":"string","pattern":"^\\\\d{4}$"},"meta":{"type":"object","properties":{}},'
        .'"note":{"type":"string","description":"Čas/den"}},"required":["day","meta","note"],"additionalProperties":false}');
});
