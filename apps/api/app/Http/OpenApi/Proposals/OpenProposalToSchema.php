<?php

namespace App\Http\OpenApi\Proposals;

use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Proposals\Types\Question\Contents\AppointmentRequest\RequestContent;
use App\Domain\Proposals\Types\Question\Contents\CustomerNote\CustomerNoteContent;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\Contents\InitiatedLimit\InitiatedLimitContent;
use App\Domain\Proposals\Types\Question\Contents\Text\TextContent;
use App\Domain\Proposals\Types\Question\Contents\WeekendReminders\WeekendRemindersContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Http\OpenApi\Json\JsonObject;
use App\Http\OpenApi\Json\RawSchema;
use App\Http\Resources\Proposals\OpenProposalResource;
use Dedoc\Scramble\Extensions\TypeToSchemaExtension;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Support\Str;

/**
 * Tvary uložených návrhů pro výpis v aplikaci: společná pole v `OpenProposalBase`, `type` a
 * `payload` ve větvi druhu. Větve `allOf` jsou otevřené, protože `additionalProperties: false`
 * nevidí do sousedních větví; druh návrhu celek uzavírá přes `unevaluatedProperties: false`.
 *
 * TODO(#558): tvary `payload` patří do modulů druhů a obsahů, tady se jen iteruje přes registry.
 */
final class OpenProposalToSchema extends TypeToSchemaExtension
{
    private const string NAME = 'OpenProposal';

    private const string BASE = 'OpenProposalBase';

    public function shouldHandle(Type $type): bool
    {
        return $type instanceof ObjectType && $type->name === OpenProposalResource::class;
    }

    public function toSchema(Type $type): Reference
    {
        $reference = new Reference('schemas', self::NAME, $this->components);
        if ($this->components->hasSchema(self::NAME)) {
            return $reference;
        }

        /** @var array<string, mixed> $jsonObject odkaz na schéma registrované JsonObjectToSchema */
        $jsonObject = $this->openApiTransformer->transform(new ObjectType(JsonObject::class))->toArray();
        /** @var array<string, mixed> $appointments */
        $appointments = json_decode(ScheduleSlots::appointments(), true, flags: JSON_THROW_ON_ERROR);
        $this->add(self::BASE, self::shape([
            'id' => ['type' => 'string', 'format' => 'uuid'],
            'status' => self::names(...array_column(ProposalStatus::open(), 'value')),
            'appointments' => [...$appointments, 'description' => 'Termíny, na které návrh odkazuje, ve tvaru termínu z bloku kalendáře. Termín, který ve firmě není, chybí.'],
            'answer_options' => self::listOf($jsonObject),
            'free_text_field' => ['type' => ['string', 'null']],
            'requires_signature' => ['type' => 'boolean'],
            'created_at' => ['type' => 'string'],
            'room_id' => ['type' => ['string', 'null'], 'format' => 'uuid'],
        ], [
            // TODO(#651): až mobil doplní fixtury, přesunout do povinných
            'turn_id' => ['type' => ['string', 'null'], 'format' => 'uuid'],
            'customer_message' => [
                ...self::object(
                    ['customer' => ['type' => ['string', 'null']], 'text' => ['type' => 'string'], 'truncated' => ['type' => 'boolean']],
                    ['customer_short' => ['type' => 'string']],
                ),
                'description' => 'Kdo a co chtěl: zákazník (člověk místnosti, i když za něj píše kontaktní osoba) a text poslední zprávy z rozsahu vstupů. `truncated`: text je zkrácený, celá zpráva je v historii místnosti. Chybí, když na ni návrh neodkazuje nebo když zpráva v místnosti návrhu není.',
            ],
        ]));
        $mapping = [];
        foreach (self::payloads($jsonObject) as $kind => $payload) {
            $name = 'Open'.Str::studly($kind).'Proposal';
            $this->add($name, [
                'allOf' => [
                    ['$ref' => '#/components/schemas/'.self::BASE],
                    self::shape(['type' => self::names($kind), 'payload' => $payload]),
                ],
                'unevaluatedProperties' => false,
            ]);
            $mapping[$kind] = "#/components/schemas/{$name}";
        }
        $this->add(self::NAME, [
            'oneOf' => array_map(fn (string $ref) => ['$ref' => $ref], array_values($mapping)),
            'discriminator' => ['propertyName' => 'type', 'mapping' => $mapping],
        ]);

        return $reference;
    }

    /** @param array<string, mixed> $jsonObject
     * @return array<string, array<string, mixed>>
     */
    private static function payloads(array $jsonObject): array
    {
        $text = ['type' => 'string'];
        // Eloquent čte prázdný vstup příkazu jako pole; API jej serializuje jako [].
        $command = self::object([
            'type' => $text,
            'input' => ['anyOf' => [$jsonObject, ['type' => 'array', 'const' => []]]],
        ]);

        return [
            NoticeType::NAME => self::object(['text' => $text]),
            QuestionType::NAME => ['oneOf' => self::questions()],
            ApprovalType::NAME => self::object(['command' => $command], ['text' => $text]),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function questions(): array
    {
        $text = ['type' => 'string'];
        $id = ['type' => 'string', 'format' => 'uuid'];
        $count = ['type' => 'integer', 'minimum' => 0];
        $appointment = ['appointment_id' => $id, 'version' => $count];
        $alternatives = self::listOf(self::object([
            'starts_at' => ['type' => 'string', 'format' => 'date-time'],
            'ends_at' => ['type' => 'string', 'format' => 'date-time'],
        ]));
        $pendingTools = self::listOf(self::object(['reply_seq' => $count, 'tool_index' => $count, 'tool_name' => $text]));

        return [
            self::object(['kind' => self::names(TextContent::NAME), 'text' => $text], ['options' => self::listOf($text)]),
            self::object(['kind' => self::names(CustomerNoteContent::NAME), 'text' => $text]),
            self::object(['kind' => self::names(WeekendRemindersContent::NAME)]),
            self::object(['kind' => self::names(InitiatedLimitContent::NAME), 'local_date' => ['type' => 'string', 'format' => 'date'], 'limit' => $count]),
            self::object([
                'kind' => self::names(HandoffContent::NAME),
                'reason' => $text,
                'after_input_id' => ['type' => ['string', 'null'], 'format' => 'uuid'],
                'last_input_id' => $id,
                'pending_tools' => $pendingTools,
                'customer_notified' => ['type' => 'boolean'],
            ]),
            self::object(['kind' => self::names(RequestContent::NAME, 'appointment_unconfirmed'), ...$appointment]),
            self::object([
                'kind' => self::names('appointment_collision', 'appointment_offer_collision'),
                ...$appointment,
                'kept_appointment_id' => $id,
                'kept_version' => $count,
                'alternatives' => $alternatives,
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $required
     * @param  array<string, mixed>  $optional
     * @return array<string, mixed>
     */
    private static function object(array $required, array $optional = []): array
    {
        return [...self::shape($required, $optional), 'additionalProperties' => false];
    }

    /**
     * Objekt bez uzavření, jako větev `allOf`.
     *
     * @param  array<string, mixed>  $required
     * @param  array<string, mixed>  $optional
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>}
     */
    private static function shape(array $required, array $optional = []): array
    {
        return ['type' => 'object', 'properties' => [...$required, ...$optional], 'required' => array_keys($required)];
    }

    /** @param array<string, mixed> $items
     * @return array{type: 'array', items: array<string, mixed>}
     */
    private static function listOf(array $items): array
    {
        return ['type' => 'array', 'items' => $items];
    }

    /** @return array{type: 'string', enum: list<string>} */
    private static function names(string ...$names): array
    {
        return ['type' => 'string', 'enum' => array_values($names)];
    }

    /** @param array<string, mixed> $data */
    private function add(string $name, array $data): void
    {
        /** @var Schema $schema */
        $schema = Schema::fromType(new RawSchema(json_encode($data, JSON_THROW_ON_ERROR)));
        $this->components->addSchema($name, $schema);
    }
}
