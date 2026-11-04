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
        ->and($budget->violations())->toBe([]);
})->with(registeredKinds());

test('rozpočet schémat: Router má 0 volitelných a nejvýš 3 union parametry', function () {
    $budget = SchemaBudget::of([], app(Router::class)->schema());

    expect($budget->optionalParameters)->toBe(0)
        ->and($budget->unionParameters)->toBeLessThanOrEqual(SENTENCE_SCHEMA_MAX_UNIONS);
});

test('<Druh>Delta je seznam změn s novými řádky, opravami, nejasnostmi a zbytkem', function () {
    $invoice = schemaOf(app(DeltaSchema::class)->for(app(SentenceKinds::class)->get('invoice')));
    $appointment = schemaOf(app(DeltaSchema::class)->for(app(SentenceKinds::class)->get('appointment')));

    expect(array_keys($invoice['properties']))->toBe(['sentence_kind', 'changes', 'new_rows', 'corrections', 'questions', 'remainder'])
        ->and(array_keys($invoice['properties']['corrections']['items']['properties']))->toBe(['slots', 'segment_id', 'from', 'to'])
        ->and($invoice['properties']['new_rows']['items']['properties']['values']['items']['properties']['field']['enum'])->toBe(['item', 'quantity', 'unit', 'price'])
        ->and(array_column($invoice['$defs']['value']['anyOf'], 'properties'))->each->toHaveKey('kind')
        // Termín řádky nemá, takže mu schéma nové řádky ani nenabídne.
        ->and(array_keys($appointment['properties']))->toBe(['sentence_kind', 'changes', 'corrections', 'questions', 'remainder'])
        ->and(array_map(fn (array $value) => $value['properties']['kind']['enum'][0], $appointment['$defs']['value']['anyOf']))->toBe(['person', 'time', 'clear']);
});

test('blok bez druhu věty dostane Router, jinak schéma druhu, který model vrátil naposledy', function () {
    $schemas = app(WindowSchemas::class);

    expect($schemas->next(new Block)->name)->toBe('Router')
        ->and($schemas->next(new Block(sentenceKind: 'invoice'))->name)->toBe('InvoiceDelta')
        ->and($schemas->next(new Block(sentenceKind: 'appointment'))->name)->toBe('AppointmentDelta');
});

test('modul druhu věty smí nabídnout jen registrované druhy hodnot', function (string $name) {
    $kind = app(SentenceKinds::class)->get($name);
    assert($kind instanceof SentenceKind);

    expect(array_diff($kind->valueKinds(), app(ValueKinds::class)->names()))->toBe([]);
})->with(registeredKinds());
