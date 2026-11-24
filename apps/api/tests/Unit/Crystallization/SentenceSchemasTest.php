<?php

use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Schemas\DeltaSchema;
use App\Domain\Crystallization\Schemas\Router;
use App\Domain\Crystallization\Schemas\WindowSchemas;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Values\ValueKinds;
use Tests\Support\Crystallization\FakeSentenceKind;
use Tests\TestCase;

/*
 * Druhy vět jsou moduly v registru (ADR 0042): pilot má právě fakturu, položku a termín, Router
 * i každé `<Druh>Delta` nabízí jen registrované druhy a každé schéma se vejde do rozpočtu
 * (návrh §3.2: 0 volitelných, nejvýš 3 union parametry, nullable pole včetně).
 */

uses(TestCase::class);

/** Nejvýš tolik union parametrů smí mít jedno `<Druh>Delta` i Router (návrh §3.2). */
const SENTENCE_SCHEMA_MAX_UNIONS = 3;

/** Původní rozpočet samostatného schématu krystalizace, které se neposílá s katalogem tahu (#1458). */
const SENTENCE_SCHEMA_MAX_SIZE = 99;

/** @return array<string, mixed> */
function schemaOf(OutputSchema $schema): array
{
    return json_decode($schema->schema, true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, array{string}> */
function registeredKinds(): array
{
    return ['faktura' => ['invoice'], 'položka' => ['item'], 'termín' => ['appointment']];
}

test('registrované jsou právě moduly Invoice, Item a Appointment', function () {
    $names = app(SentenceKinds::class)->names();
    sort($names);

    expect($names)->toBe(['appointment', 'invoice', 'item']);
});

test('Router nabízí právě registrované druhy vět', function () {
    $router = schemaOf(app(Router::class)->schema());

    expect($router['properties']['sentence_kind']['enum'])->toBe(app(SentenceKinds::class)->names())
        ->and(array_keys($router['properties']))->toBe(['sentence_kind', 'who']);
});

test('Router nabízí jen druhy z registru, ne pevný seznam', function () {
    $router = new Router(new SentenceKinds([new FakeSentenceKind('memo')]), app(ValueKinds::class));

    expect(schemaOf($router->schema())['properties']['sentence_kind']['enum'])->toBe(['memo']);
});

test('každé <Druh>Delta nabízí v sentence_kind registrované druhy, aby šel druh přepnout', function (string $name) {
    $schema = app(DeltaSchema::class)->for(app(SentenceKinds::class)->get($name));

    expect(schemaOf($schema)['properties']['sentence_kind']['enum'])->toBe(app(SentenceKinds::class)->names());
})->with(registeredKinds());

test('rozpočet schémat: každé <Druh>Delta má 0 volitelných a nejvýš 3 union parametry', function (string $name) {
    $schema = app(DeltaSchema::class)->for(app(SentenceKinds::class)->get($name));
    $budget = SchemaBudget::of([], $schema);

    expect($schema->name)->toBe(ucfirst($name).'Delta')
        ->and($budget->optionalParameters)->toBe(0)
        ->and($budget->unionParameters)->toBeLessThanOrEqual(SENTENCE_SCHEMA_MAX_UNIONS)
        ->and($budget->violations(maxSchemaSize: SENTENCE_SCHEMA_MAX_SIZE))->toBe([]);
})->with(registeredKinds());

test('rozpočet schémat: Router má 0 volitelných a nejvýš 3 union parametry', function () {
    $budget = SchemaBudget::of([], app(Router::class)->schema());

    expect($budget->optionalParameters)->toBe(0)
        ->and($budget->unionParameters)->toBeLessThanOrEqual(SENTENCE_SCHEMA_MAX_UNIONS);
});

test('hodnota je jediná definice: každé schéma má dnes právě 1 union parametr', function () {
    $schemas = [app(Router::class)->schema(), ...array_map(fn (SentenceKind $kind) => app(DeltaSchema::class)->for($kind), app(SentenceKinds::class)->all())];

    expect(array_map(fn (OutputSchema $schema) => SchemaBudget::of([], $schema)->unionParameters, $schemas))->toBe([1, 1, 1, 1]);
});

/** @return list<string> druhy hodnot ve `$defs.value` schématu */
function offeredValueKinds(array $schema): array
{
    return array_map(fn (array $value) => $value['properties']['kind']['enum'][0], $schema['$defs']['value']['anyOf']);
}

test('<Druh>Delta je seznam změn s novými řádky, opravami, nejasnostmi a zbytkem', function () {
    $invoice = schemaOf(app(DeltaSchema::class)->for(app(SentenceKinds::class)->get('invoice')));
    $item = schemaOf(app(DeltaSchema::class)->for(app(SentenceKinds::class)->get('item')));
    $appointment = schemaOf(app(DeltaSchema::class)->for(app(SentenceKinds::class)->get('appointment')));
    $rowField = fn (array $schema) => $schema['properties']['new_rows']['items']['properties']['values']['items']['properties']['field']['enum'];

    expect(array_keys($invoice['properties']))->toBe(['sentence_kind', 'changes', 'new_rows', 'corrections', 'questions', 'remainder'])
        ->and(array_keys($invoice['properties']['corrections']['items']['properties']))->toBe(['slots', 'segment_id', 'from', 'to'])
        ->and($rowField($invoice))->toBe(['item', 'unit', 'price', 'quantity'])
        ->and(offeredValueKinds($invoice))->toBe(['person', 'new_person', 'item', 'free_item', 'unit', 'price', 'number', 'clear'])
        // Položka ceníku: jen řádky s položkou, jednotkou a cenou, bez komu a množství.
        ->and($rowField($item))->toBe(['item', 'unit', 'price'])
        ->and(offeredValueKinds($item))->toBe(['item', 'free_item', 'unit', 'price', 'clear'])
        // Termín řádky nemá, takže mu schéma nové řádky ani nenabídne.
        ->and(array_keys($appointment['properties']))->toBe(['sentence_kind', 'changes', 'corrections', 'questions', 'remainder'])
        ->and(offeredValueKinds($appointment))->toBe(['person', 'new_person', 'appointment_kind', 'time', 'day', 'text', 'clear']);
});

test('popis slotu říká modelu, které druhy hodnot slot bere', function () {
    $appointment = schemaOf(app(DeltaSchema::class)->for(app(SentenceKinds::class)->get('appointment')));

    expect($appointment['properties']['changes']['items']['properties']['slot']['description'])
        ->toContain('who (person|new_person)', 'kind (appointment_kind)', 'time (time|day)', 'end (time|day)', 'about (text)');
});

test('Router bere who ze stejné definice jako druhy vět: člověk z kontextu, nový člověk, nebo nic', function () {
    $who = schemaOf(app(Router::class)->schema())['properties']['who']['anyOf'];

    expect(array_map(fn (array $value) => $value['properties']['kind']['enum'][0] ?? $value['type'], $who))->toBe(['person', 'new_person', 'null']);
});

test('blok bez druhu věty dostane Router, jinak schéma druhu, který model vrátil naposledy', function () {
    $schemas = app(WindowSchemas::class);

    expect($schemas->next(new Block)->name)->toBe('Router')
        ->and($schemas->next(new Block(sentenceKind: 'invoice'))->name)->toBe('InvoiceDelta')
        ->and($schemas->next(new Block(sentenceKind: 'appointment'))->name)->toBe('AppointmentDelta');
});

test('sloty druhu věty berou jen registrované druhy hodnot', function (string $name) {
    expect(array_diff(app(SentenceKinds::class)->get($name)->slots()->valueKinds(), app(ValueKinds::class)->names()))->toBe([]);
})->with(registeredKinds());
