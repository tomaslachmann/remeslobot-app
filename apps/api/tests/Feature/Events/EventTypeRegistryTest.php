<?php

use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Events\EventType;
use App\Domain\Events\EventTypes;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\Schema\ForbiddenFields;
use Tests\Support\Events\RecordingConsumer;
use Tests\Support\Events\TestEvent;

/**
 * @param  array<string, Field>  $payload
 */
function eventType(string $name, array $payload): EventType
{
    return new class($name, $payload) implements EventType
    {
        /**
         * @param  array<string, Field>  $schema
         */
        public function __construct(private string $typeName, private array $schema) {}

        public function name(): string
        {
            return $this->typeName;
        }

        public function version(): int
        {
            return 1;
        }

        public function aggregate(): string
        {
            return 'test';
        }

        public function payload(): array
        {
            return $this->schema;
        }
    };
}

it('žádný registrovaný typ události nemá v payloadu pole ze seznamu zakázaných', function () {
    $types = app(EventTypes::class)->all();

    expect(array_map(fn (EventType $type) => $type->name(), $types))->toContain('company.created', 'company.renamed', 'member.added', 'person.created', 'person.role_added', 'person.identifier_added');

    foreach ($types as $type) {
        expect(ForbiddenFields::in($type))->toBe([], "{$type->name()}: payload obsahuje osobní údaje (ADR 0040)");
    }
});

it('pole ze seznamu zakázaných test registru shodí a registr typ odmítne', function (string $field) {
    $type = eventType('test.personal_data', [$field => Field::integer(), 'job_id' => Field::id()]);

    expect(ForbiddenFields::in($type))->toBe([$field])
        ->and(fn () => new EventTypes([$type]))->toThrow(LogicException::class, "nesmí obsahovat osobní údaje (ADR 0040): {$field}");
})->with(['phone', 'customer_name', 'emailAddress', 'note', 'street', 'ico', 'IBAN', 'customerIBANNumber', 'phone2', 'emails', 'customer-phone', 'username', 'comments']);

it('odkaz na záznam projde, i když se jmenuje jako zakázané pole: nese jen UUID', function () {
    $type = eventType('test.message', ['message_id' => Field::id(), 'channel' => Field::oneOf('sms', 'email')]);

    expect(ForbiddenFields::in($type))->toBe([])
        ->and((new EventTypes([$type]))->all())->toBe([$type]);
});

it('registr odmítne dva typy se stejným jménem', function () {
    expect(fn () => new EventTypes([new TestEvent, eventType('test.happened', [])]))
        ->toThrow(LogicException::class, 'test.happened je registrovaný dvakrát');
});

it('neregistrovaný typ do logu nepustí', function () {
    expect(fn () => app(EventTypes::class)->get(TestEvent::class))
        ->toThrow(LogicException::class, 'není registrovaný');
});

it('payload pustí jen přesně podle schématu', function (array $payload, ?string $error) {
    $types = new EventTypes([eventType('test.schema', [
        'job_id' => Field::id(),
        'count' => Field::integer(),
        'paid' => Field::boolean()->nullable(),
        'channel' => Field::oneOf('sms', 'email'),
        'starts_at' => Field::instant(),
    ])]);
    [$type] = $types->all();
    $valid = ['job_id' => '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0d', 'count' => 2, 'paid' => null, 'channel' => 'sms', 'starts_at' => '2026-11-12T08:00:00+01:00'];
    $check = fn () => $types->assertPayload($type, [...$valid, ...$payload]);

    $error === null
        ? expect($check())->toBeNull()
        : expect($check)->toThrow(InvalidArgumentException::class, $error);
})->with([
    'platný' => [[], null],
    'pole navíc' => [['name' => 'Novák'], 'navíc [name]'],
    'ID, které není UUID' => [['job_id' => '+420777123456'], 'neplatné [job_id]'],
    'text místo čísla' => [['count' => '2'], 'neplatné [count]'],
    'hodnota mimo výčet' => [['channel' => 'pošta'], 'neplatné [channel]'],
    'okamžik bez posunu pásma' => [['starts_at' => '2026-11-12T08:00:00'], 'neplatné [starts_at]'],
    'okamžik, který neexistuje' => [['starts_at' => '2026-02-30T08:00:00+01:00'], 'neplatné [starts_at]'],
]);

it('payload bez pole ze schématu odmítne', function () {
    $types = new EventTypes([new TestEvent]);

    expect(fn () => $types->assertPayload(new TestEvent, []))->toThrow(InvalidArgumentException::class, 'chybí [value]');
});

it('dva konzumenti se stejným jménem kurzoru neprojdou', function () {
    expect(fn () => new EventConsumers([new RecordingConsumer, new RecordingConsumer], app(EventLog::class)))
        ->toThrow(LogicException::class, 'test.recording je registrovaný dvakrát');
});

it('registr typů se sestaví jednou za proces; vadný typ shodí už jeho první použití', function () {
    expect(app(EventTypes::class))->toBe(app(EventTypes::class));

    app()->bind('test.bad_type', fn () => eventType('test.bad', ['customer_phone' => Field::integer()]));
    app()->tag('test.bad_type', EventsServiceProvider::TYPES);
    app()->forgetInstance(EventTypes::class);

    expect(fn () => app(EventTypes::class))->toThrow(LogicException::class, 'nesmí obsahovat osobní údaje (ADR 0040): customer_phone');
});
