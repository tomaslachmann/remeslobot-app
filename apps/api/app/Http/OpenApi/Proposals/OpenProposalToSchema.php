<?php

namespace App\Http\OpenApi\Proposals;

use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Domain\People\Names\NameCase;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Http\OpenApi\Json\JsonObject;
use App\Http\OpenApi\Json\RawSchema;
use App\Http\OpenApi\Names\Registries\ChainStepName;
use App\Http\OpenApi\Names\Registries\CommandName;
use App\Http\OpenApi\Names\RegistryNames;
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
 * Tvar `payload` říká modul druhu ({@see ProposalType::payloadSchema()}); jádro druhy nezná,
 * nový modul se v kontraktu objeví sám.
 */
final class OpenProposalToSchema extends TypeToSchemaExtension
{
    private const string NAME = 'OpenProposal';

    private const string BASE = 'OpenProposalBase';

    /**
     * Jména na kartě schválení jako samostatné výčty (#1979): pole sama jsou řetězec nebo volný JSON, mobil výčty typuje
     * své registry. Jména dá registr na serveru, tady je jen popis.
     *
     * @var array<class-string<RegistryNames>, string>
     */
    private const array CARD_NAMES = [
        CommandName::class => 'Jména odložených příkazů karty schválení (`payload.command.type`). '
            .'Výčet je otevřený: novější server může poslat i jiný příkaz a aplikace pak ukáže jen větu návrhu.',
        ChainStepName::class => 'Jména kroků řetězu na kartě schválení (`payload.command.input.steps[].type` u příkazu `chain`); vstup příkazu je volný JSON. '
            .'Výčet je otevřený: novější server může poslat i jiný krok a aplikace ho přeskočí.',
    ];

    /** Jedna strana zápisu poptávky na kartě (#1580). */
    private const array BRIEF = ['type' => ['object', 'null'], 'properties' => ['about' => PayloadSchema::TEXT, 'open' => PayloadSchema::TEXT], 'required' => ['about', 'open'], 'additionalProperties' => false];

    /** Popis poptávky na kartě (#1198). */
    private const string ENQUIRY = 'Poptávka, kterou karta nese (CONTEXT: Karta poptávky): u karty poptávky (oznámení s `payload.job_id`) její zakázka, '
        .'u karty s termínem zakázka jejího prvního termínu, v jakémkoli stavu a z jakéhokoli zdroje, i ruční; karta termínu kartu poptávky zastupuje. '
        .'Nahoře fakta ze záznamů: kdo a kontakt jsou `customer`, '
        .'termín `appointments` karty, tady zakázka a místo realizace (`site` ve tvaru jako u zakázky v místnosti, `null` = adresa není). '
        .'Pod nimi zápis poptávky: část pro zákazníka (`brief`) a zápis firmy (`company_brief`, ten zákazník nevidí); `about` je, o co jde, `open`, co je otevřené a na kom to stojí (prázdný text = nic); `null`, dokud žádný není. '
        .'Zápis píše Bára z řeči zákazníka a může ho doplnit firma: aplikace ho ukáže jako podklad z rozhovoru, ne jako výrok Báry ani závazek. '
        .'Skládá se při každém čtení z dnešního stavu, takže se karta doplňuje na místě. Chybí u karty, která poptávku nenese.';

    /** Žádost o podpis karty (#1810). */
    private const string SIGNATURE_REQUEST = 'Karta žádá o podpis zařízení (#1810, zpráva streamu `signature_requested`): `requested_by` je uživatel, který o podpis žádá, '
        .'`requested_at` okamžik žádosti (ISO 8601 v UTC), `said` jeho slova, kterými s kartou v rozhovoru souhlasil (`null` u karty, která si o podpis řekla sama při vzniku z jeho pokynu). '
        .'Žádost není schválení: karta dál čeká, souhlas jde jen podepsanou odpovědí jako po ťuknutí a po zrušení podpisu karta čeká dál. '
        .'Platí jen pro obsah karty, ke kterému vznikla; chybí bez žádosti, po změně karty a u karty bez podpisu.';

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
        $this->add(self::BASE, PayloadSchema::shape([
            'id' => PayloadSchema::ID,
            // `answered` jen u oznámení, které starý klient vzal na vědomí: oznámení se nepotvrzuje a je vidět, dokud je čerstvé (#1822).
            'status' => PayloadSchema::names(...array_column([...ProposalStatus::open(), ProposalStatus::Answered], 'value')),
            'appointments' => [...$appointments, 'description' => 'Termíny, na které návrh odkazuje, ve tvaru termínu z bloku kalendáře. Termín, který ve firmě není, chybí.'],
            'answer_options' => PayloadSchema::listOf($jsonObject),
            'free_text_field' => ['type' => ['string', 'null']],
            'requires_signature' => ['type' => 'boolean'],
            'created_at' => ['type' => 'string'],
            'room_id' => [...PayloadSchema::NULLABLE_ID, 'description' => 'Aktuální místnost zákazníka, po přiřazení skrytého čísla místnost člověka; od karty do ní vede přechod: u návrhu v místnosti ona, u návrhu k termínu místnost zákazníka jeho zakázky. Null = návrh místnost nemá.'],
            'turn_id' => PayloadSchema::NULLABLE_ID,
        ], [
            'customer_message' => [
                ...PayloadSchema::object(
                    [
                        'customer' => ['type' => ['string', 'null']],
                        'text' => ['type' => 'string'],
                        'truncated' => ['type' => 'boolean'],
                        'channel' => ['type' => 'string'],
                        'received_at' => ['type' => 'string'],
                    ],
                    ['customer_short' => ['type' => 'string']],
                ),
                'description' => 'Kdo a co chtěl: zákazník (člověk místnosti, i když za něj píše kontaktní osoba) a text poslední zprávy z rozsahu vstupů. `truncated`: text je zkrácený, celá zpráva je v historii místnosti. `channel`: kanál, kterým zpráva přišla, stejný jako `channel` zprávy v historii místnosti. `received_at`: okamžik přijetí jako ISO 8601 v UTC, stejně jako `created_at` zprávy v historii místnosti. Chybí, když na ni návrh neodkazuje nebo když zpráva v místnosti návrhu není.',
            ],
            'customer' => [
                ...PayloadSchema::object([
                    'id' => PayloadSchema::ID,
                    'name' => ['type' => ['string', 'null']],
                    'short_name' => ['type' => ['string', 'null']],
                    'initial' => ['type' => ['string', 'null']],
                    'name_forms' => ['type' => ['object', 'null'], 'properties' => array_fill_keys(NameCase::values(), PayloadSchema::TEXT), 'required' => NameCase::values(), 'additionalProperties' => false],
                    'identifier' => ['type' => ['string', 'null']],
                ], ['contact_refused' => ['type' => 'boolean'], 'unverified_contacts' => ['type' => 'array', 'items' => PayloadSchema::object(['type' => ['type' => 'string'], 'value' => ['type' => 'string']])]]),
                'description' => 'Člověk místnosti `room_id`, ve stejném tvaru jako `person` u místnosti. Chybí u návrhu bez místnosti a u místnosti bez člověka: když `room_id` je a `customer` chybí, jde o neznámého ze skrytého čísla.',
            ],
            'job_sites' => [
                ...PayloadSchema::listOf(PayloadSchema::object([
                    'id' => PayloadSchema::ID,
                    'title' => PayloadSchema::TEXT,
                    'site' => PayloadSchema::object(['address' => PayloadSchema::TEXT, 'verified' => ['type' => 'boolean']]),
                ])),
                'description' => 'Zakázky, jejichž místo realizace karta ukáže. U návrhu s termínem (`appointments`) je to zakázka toho termínu v jakémkoli stavu, pokud místo má; poptávky zákazníka se k ní nepřidávají. U návrhu bez termínu jsou to poptávky člověka `customer`, které už místo realizace mají, od nejstarší. `site` je ve stejném tvaru jako u zakázky v místnosti: `address` je text, jak ho řekl zákazník nebo zapsal řemeslník, `verified` říká, jestli ho potvrdil návrh geocodingu. Chybí, když žádná taková zakázka není.',
            ],
            'enquiry' => [
                ...PayloadSchema::object([
                    'job_id' => PayloadSchema::ID,
                    'title' => PayloadSchema::TEXT,
                    'site' => ['type' => ['object', 'null'], 'properties' => ['address' => PayloadSchema::TEXT, 'verified' => ['type' => 'boolean']], 'required' => ['address', 'verified'], 'additionalProperties' => false],
                    'brief' => self::BRIEF,
                    'company_brief' => self::BRIEF,
                ]),
                'description' => self::ENQUIRY,
            ],
            'informs_only' => [
                'type' => 'boolean',
                'enum' => [true],
                'description' => 'Oznámení, které jen informuje (CONTEXT: Návrh, #1822): na nic nečeká, nemá odpověď „Dobře.“ a nepočítá se mezi čekající věci; aplikace ho ukáže jako zprávu Báry bez tlačítka a nepočítá do „čeká na tebe“. Platí pro každé oznámení, i pro kartu poptávky a oznámení o domluveném termínu. Chybí u návrhu, na kterém něco visí (otázka, schválení).',
            ],
            'supersedes_id' => [
                ...PayloadSchema::ID,
                'description' => 'Návrh, který tento návrh právě nahradil (CONTEXT: Nahrazení otázky). Když z výpisu zmizí návrh, na který jiný návrh takto ukazuje, řemeslník ho nerozhodl: patří mu stopa „staženo, nahrazeno novější otázkou“, ne „Už vyřízeno.“. Ukazuje jen o článek zpět; úplný seznam nahrazených otázek dne je v `superseded_proposals` u dne rozhovoru. Chybí, když návrh žádný nenahradil.',
            ],
            'signature_request' => [
                ...PayloadSchema::object(['requested_by' => PayloadSchema::ID, 'requested_at' => ['type' => 'string'], 'said' => ['type' => ['string', 'null']]]),
                'description' => self::SIGNATURE_REQUEST,
            ],
            'asks_because' => [
                'type' => 'string',
                'description' => 'Proč se Bára ptá, když se u karty kříží dvě dohody a žádná není přesnější (#2537): celá věta s oběma dohodami, kterou aplikace připojí za větu karty kteréhokoli druhu. U karty dohody, která by se s jinou platnou teprve křížila (#2470), je to otázka, co v místě střetu platí: `answer_options` pak místo prostého souhlasu nesou souhlas s odpovědí v `crossings` (`act` = „Jednej sama“, `ask` = „Ptej se dál“); u víc otázek souhlas chybí a skládá se z `agreements`. Vždy podle dnešních dohod, stejně jako volby „příště se neptat“ v `answer_options`; souhlas, který na dnešní střet neodpovídá, server odmítne (`rule_crossing_changed`). Chybí, když se žádné nekříží.',
            ],
            'agreements' => [
                ...PayloadSchema::object([
                    'text' => PayloadSchema::TEXT,
                    'parts' => PayloadSchema::listOf(PayloadSchema::object(['says' => PayloadSchema::TEXT, 'details' => PayloadSchema::listOf(PayloadSchema::TEXT), 'holds' => ['type' => 'boolean']])),
                    'notes' => PayloadSchema::listOf(PayloadSchema::TEXT),
                    'crossings' => PayloadSchema::listOf(PayloadSchema::object([
                        'between' => PayloadSchema::listOf(['type' => 'string']),
                        'question' => PayloadSchema::TEXT,
                        'decision' => ['type' => ['string', 'null'], 'enum' => ['act', 'ask', null]],
                    ])),
                    'basis' => PayloadSchema::TEXT,
                ]),
                'description' => 'Karta dohod (#2538) podle dnešních dohod, stejný tvar jako odpověď `GET …/proposals/{proposal}/preview`, kde se počítá znovu po odškrtnutí dohody nebo odpovědi na střet. Aplikace ukazuje tohle, ne uložený text. Chybí u karty, která žádné dohody nenavrhuje.',
            ],
            'send_time' => [
                ...PayloadSchema::object([
                    'later' => ['type' => ['object', 'null'], 'properties' => ['at' => ['type' => 'string'], 'spoken' => PayloadSchema::TEXT], 'required' => ['at', 'spoken'], 'additionalProperties' => false],
                    'night' => ['type' => 'boolean'],
                    'too_late' => ['type' => ['string', 'null']],
                ]),
                'description' => 'Kdy po souhlasu odejde zpráva zákazníkovi (#2550). Každý takový souhlas v `answer_options` nese `send_at`: `now` je hned, i v noci, okamžik je odklad na začátek doby zpráv; pořadí souhlasů je pořadí tlačítek (v noci je první odklad). `later` je ten odklad: `at` jako v odpovědi a `spoken` znění pro tlačítko („ráno v 8:00“, „v pondělí v 8:00“); null = jde jen hned. `night`: je noc (22:00–06:00 času firmy). `too_late`: odklad nejde, protože na tomhle začátku doby zpráv (znění jako `spoken`) by zpráva už neplatila; jinak null. Úkon karty proběhne hned, čeká jen zpráva a do té doby ji jde vrátit. Odklad, který by neodešel v čase z tlačítka, server odmítne (`send_time_changed`) a neprovede nic. Chybí, když není co vybírat: zpráva odejde hned, nebo po souhlasu žádná nejde.',
            ],
            'recipient' => [
                ...PayloadSchema::object(['channel' => PayloadSchema::TEXT], ['address' => PayloadSchema::TEXT, 'name' => PayloadSchema::TEXT]),
                'description' => 'Kudy a kam odejde zpráva, o které karta rozhoduje (#788): karta stropu zpráv a karta schválení zprávy zákazníkovi. `channel` je kanál, kterým zpráva půjde, `address` číslo nebo e-mail příjemce v něm (chybí u kanálu bez adresy). Vždy podle dnešního stavu a stejnou cestou jako odeslání, takže karta nelže o tom, kam zpráva půjde; při schválení se spočítá znovu a výjimečně může být jiná. `name` je jméno příjemce, jen když je to jiný člověk než zákazník místnosti (kontaktní osoba), ať adresa nestojí pod cizím jménem. Chybí u karty bez zprávy a tam, kam zpráva nepůjde (žádný kontakt, vlastní číslo, kanál nedoručuje); u karty schválení i tam, kde by schválení zprávu odmítlo (zákaz kontaktu, dohoda „nikdy nezahajuj“, režim „mluvím jen já“, obsah, o který se zpráva opírá, přestal platit).',
            ],
        ]));
        $mapping = [];
        foreach (app(ProposalTypes::class)->all() as $module) {
            $kind = $module->name();
            $name = 'Open'.Str::studly($kind).'Proposal';
            $payload = json_decode($module->payloadSchema(json_encode($jsonObject, JSON_THROW_ON_ERROR)), true, flags: JSON_THROW_ON_ERROR);
            $this->add($name, [
                'allOf' => [
                    ['$ref' => '#/components/schemas/'.self::BASE],
                    PayloadSchema::shape(['type' => PayloadSchema::names($kind), 'payload' => $payload]),
                ],
                'unevaluatedProperties' => false,
            ]);
            $mapping[$kind] = "#/components/schemas/{$name}";
        }
        foreach (self::CARD_NAMES as $names => $description) {
            $this->add(class_basename($names), [...PayloadSchema::names(...$names::names()), 'description' => $description]);
        }
        $this->add(self::NAME, [
            'oneOf' => array_map(fn (string $ref) => ['$ref' => $ref], array_values($mapping)),
            'discriminator' => ['propertyName' => 'type', 'mapping' => $mapping],
        ]);

        return $reference;
    }

    /** @param array<string, mixed> $data */
    private function add(string $name, array $data): void
    {
        /** @var Schema $schema */
        $schema = Schema::fromType(new RawSchema(json_encode($data, JSON_THROW_ON_ERROR)));
        $this->components->addSchema($name, $schema);
    }
}
