<?php

namespace App\Domain\Assistant\Tools\DraftCustomerMessage;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\ChannelWish\ChannelWish;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationCheck;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationRoom;
use App\Domain\Assistant\Tools\OwnAttemptLimit;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zpráva zákazníkovi na pokyn řemeslníka `draft_customer_message(name, person_id, room_id, text, claims)` (#631):
 * řemeslník řekne „Napiš Novákové, že přijdu později“, Bára připraví znění, on ho na kartě schválí
 * a ona ho odešle. Nástroj vždy jen založí návrh, zákazníkovi z něj nic neodejde; třída rizika je
 * založení návrhu (invariant §1.3, `TradesmanModeTest`). Po schválení zprávu předá odložený příkaz
 * `customer_reply` stejnou hranicí jako každou jinou schválenou odpověď.
 *
 * Příjemce je vždy z databáze: člověk z firmy tahu, kterého volání určuje jistě ({@see PersonTargets}),
 * nebo zákazník místnosti `room_id` z rozhovoru, a jeho místnost; model žádnou adresu ani kanál nedodává
 * a cizí člověk dopadne jako neexistující. Kanál na přání („pošli mu to SMS“, `channel`, #1593) ověří {@see ChannelWish}
 * proti nabídce kanálů člověka ({@see PersonContact::offer()}) a karta ho nese i ukáže. Jméno potřeba není (#1183): zákazníka známého jen číslem
 * a místností určí jeho ID, které model najde přes zakázku nebo adresu ve šuplíku, číslo nebo místnost.
 * Řemeslník diktující z místnosti zákazníka (#1212) pošle `room_id` už se zprávou v rozhovoru ({@see TextUserKind::ROOM}),
 * parťák ho dostane vedle jejího textu a pošle ho sem. Zpráva odejde jako zpráva řemeslníka (`ApprovedReply::author()`, #1211), oznámení AI jí převzetí nepřidá. Bára proto píše bez představení a rovnou věcí; krátký pozdrav jen po delším tichu podle `last_message_age` (#795).
 *
 * Diktuju (návrh §2.2 V2, #181): je to varianta `reply_customer` pro stranu řemeslníka. Zpráva stojí na tvrzeních
 * strany řemeslníka (`tradesman_said`: jeho zpráva v rozhovoru) a kontrolní volání ji porovná s tím, co řekl
 * ({@see DictationCheck}); co neřekl, kartu nezaloží. Kontrola proti scénáři tu neběží (zakladatel 9. 11. 2026
 * k #631: „Bez kontrolního volání (Recommended)“). Zákazník dostane jen schválený text karty; diktát v kartě ani
 * v příkazu není, zůstává v rozhovoru řemeslníka.
 *
 * Řemeslník a zákazník nesdílejí nástroje (zakladatel, #707; hlídá `ToolModeSidesTest`), proto
 * samostatný modul vedle `reply_customer`. Tah po založení karty pokračuje a řemeslníkovo
 * rozhodnutí ho navazujícím tahem vrátí Báře (#761).
 */
final readonly class DraftCustomerMessageTool implements OwnAttemptLimit, TurnTool
{
    public const string NAME = 'draft_customer_message';

    /** Kolik lidí se stejným jménem model dostane na výběr (stejně jako `list_visits`). */
    private const int CANDIDATES = 5;

    private const string DESCRIPTION = 'Když ti řemeslník řekne, ať někomu napíšeš („napiš Novákové, že přijdu později“), připrav tu zprávu tímhle. '
        .'Na jeho pokyn ji připrav rovnou, i s cenou nebo odpovědí, kterou ti řekl: neptej se ho předem, jestli to máš napsat, schválí to na kartě se zprávou. '
        .'Zpráva odejde pod jeho jménem jako jeho vlastní, zákazník nepozná, že ji připravila AI. Piš ji proto jeho slovy v 1. osobě, tak jak by ji napsal on sám („přijdu později“), ne o něm ve 3. osobě. Zpráva navazuje na rozhovor, který řemeslník se zákazníkem už vede, a jeho slova obsahují jen vzkaz a představení bys mu vkládala do úst. Výchozí je začít rovnou věcí. Krátkým pozdravem, třeba „Dobrý den,“, začni jen tehdy, když máš v tomto tahu last_message_age z get_person_contact a ukazuje delší ticho (posuď sama); bez last_message_age začni rovnou věcí. '
        .'Krátce a slušně, jen to, co chce vzkázat. Nic k tomu nepřidávej, žádnou cenu, termín ani jiný údaj, které neřekl. '
        .'Do claims dej, o co se zpráva opírá: jeho zprávy, ve kterých ti to řekl. Před kartou se zpráva porovná s jeho slovy a co neřekl, kartu nezaloží. '
        .'Neodejde hned: řemeslník ji uvidí na kartě i s tím, komu jde, a pošle se, až ji schválí. '
        .'Komu to jde, urči jistě: person_id (ID z výsledku dřívějšího tahu použij rovnou, bez nového hledání), room_id, číslo nebo celé jméno v 1. pádě s háčky a čárkami (Jana Nováková, ne Novákové ani Novakova); podle části jména dostaneš kandidáty. '
        .'Zákazník bez jména je v pořádku, jméno po řemeslníkovi nechtěj: najdi ho přes zakázku, adresu nebo poptávku (search_records, get_record) a pošli jeho person_id, nebo jeho číslo či room_id z rozhovoru. Zákazníka pak jménem neoslovuj. '
        .'Zpráva řemeslníka, která nese room_id, je psaná z místnosti zákazníka: „napiš mu“ a „řekni mu“ míří na něj, tak pošli ten room_id a nic dalšího. Jiné určení v jeho slovech (jiný člověk, číslo) má přednost a room_id vynech. '
        .'Pošli jen jedno určení, nebo taková, která ukazují na téhož člověka: když se rozcházejí, karta nevznikne. '
        .'Když řemeslník řekne, kudy to poslat („pošli mu to SMS“), nebo že si zákazník přál jiný kanál, dej ho do channel, jinak channel vynech. Přání zákazníka, kudy mu psát, si zapamatuj přes remember k jeho člověku, bez adresy a čísla.';

    private const string NAME_DESCRIPTION = 'Celé jméno člověka v 1. pádě, nebo tolik z něj, kolik řemeslník řekl. Když řekl číslo nebo e-mail, ten. U zákazníka bez jména sem dej jeho číslo, nebo pole vynech a pošli person_id či room_id.';

    private const string PERSON_DESCRIPTION = 'ID člověka z výsledku s kandidáty, tohoto tahu i dřívějšího, nebo jeho adresa people/… z řádku či záznamu šuplíku.';

    private const string ROOM_DESCRIPTION = 'ID místnosti zákazníka (room_id), jak ho máš u zprávy řemeslníka nebo v rozhovoru. Diktuje-li z místnosti, jde zpráva jejímu zákazníkovi, i když nemá jméno.';

    private const string TEXT_DESCRIPTION = 'Zpráva pro zákazníka, jen to, co řemeslník vzkázal. Začni rovnou věcí; krátký pozdrav jen tehdy, když máš v tomto tahu last_message_age z get_person_contact a ukazuje delší ticho. Odejde přesně takhle, jako zpráva řemeslníka.';

    private const string CLAIMS_DESCRIPTION = 'O co se zpráva opírá, aspoň jedno tvrzení.';

    public const string READY = 'Karta je u něj. Bez jeho souhlasu zákazníkovi nic neodejde, tak neříkej, že už to odešlo. Řekni mu jednou větou, že to má ke schválení.';

    private const string FAILED = 'Kartu se nepodařilo založit';

    public const string NO_TEXT = 'Bez znění není co poslat. Napiš, co má zákazník dostat.';

    public const string AFTER_CANDIDATES = 'Karta nevznikla. Sedí-li jeho věta na jediného kandidáta, i jen příjmením, pošli to hned znovu s jeho person_id, na kartě uvidí celé jméno a číslo. Když je jich víc nebo věta nesedí, zeptej se ho, koho myslí.';

    /** Pro model, když volání nikoho neurčuje: zákazník bez jména se hledá ve šuplíku, ne u řemeslníka (#1183). */
    public const string NOBODY = PersonTargets::NO_MATCH.' Karta nevznikla. Když je to zákazník bez jména, najdi ho přes zakázku, adresu nebo poptávku (search_records, get_record) a pošli jeho person_id, nebo jeho číslo či room_id z rozhovoru. Řemeslníka se zeptej, koho myslí, jen když ho tak nenajdeš.';

    /** Pro model, když `room_id` a člověk podle `person_id` nebo `name` nejsou tentýž jistý člověk (#1183). */
    public const string CONFLICT = 'Karta nevznikla: room_id a person_id nebo jméno neukazují na téhož člověka. Pošli to znovu jen s jedním z nich, s tím, které sedí na to, koho myslí řemeslník.';

    /** Co dál, když kanál na přání nejde ({@see ChannelWish::refusal()}). */
    public const string OTHER_CHANNEL = 'Karta nevznikla. Řekni to řemeslníkovi a nabídni mu kanál, který jde, nebo ať zapíše kontakt.';

    public const string UNREACHABLE = 'Tomuhle člověku teď nemáš kam napsat. Karta nevznikla. Řekni to řemeslníkovi a nabídni mu, co jde, třeba číslo přes get_person_contact.';

    /** Věta karty: komu to půjde a jestli to takhle může odejít; ženský, mužský tvar. */
    private const array CARD = ['Komu: %s. Napsala bych takhle. Můžu to poslat?', 'Komu: %s. Napsal bych takhle. Můžu to poslat?'];

    /** Člověk bez jména i identifikátoru; v kartě stojí samostatně. */
    private const string UNNAMED = 'zákazník';

    public function __construct(private Actions $actions, private Proposals $proposals, private ClaimKinds $kinds) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 120, 'description' => self::NAME_DESCRIPTION],
                'person_id' => ['type' => 'string', 'description' => self::PERSON_DESCRIPTION],
                'room_id' => ['type' => 'string', 'description' => self::ROOM_DESCRIPTION],
                'text' => ['type' => 'string', 'minLength' => 1, 'description' => self::TEXT_DESCRIPTION],
                ChannelWish::FIELD => app(ChannelWish::class)->schema('Kanál, kterým to poslat, jen když ho řemeslník nebo zákazník řekl (SMS je sms, e-mail email).'),
                'claims' => [
                    'type' => 'array',
                    'minItems' => 1,
                    // Každé tvrzení stojí čtení opory a zvětší data kontroly; diktát krátké zprávy se vejde (moje rozhodnutí, #181).
                    'maxItems' => 10,
                    'description' => self::CLAIMS_DESCRIPTION,
                    'items' => ['anyOf' => array_map(fn (ClaimKind $kind) => $kind->schema(), $this->kinds->side(tradesman: true))],
                ],
            ],
            'required' => ['text', 'claims'],
        ], StrictSchema::JSON_FLAGS));
    }

    /** Třída rizika je typ akce (ADR 0041): nástroj jen založí návrh, odešle až schválení. */
    public function riskType(): string
    {
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Obnovený tah: karta pod tímto klíčem už je, druhá nevznikne a příjemce se znovu nehledá.
        $raised = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($raised !== null) {
            return $this->cardRaised($run, $raised);
        }
        $input = $call->input['text'] ?? null;
        $text = is_string($input) ? trim($input) : '';
        if ($text === '') {
            return ToolOutcome::error(self::NO_TEXT);
        }
        // Místnost jiná než ta, ze které se diktovalo, zprávu nepošle ani zákazníkovi bez jména, kterého karta nerozliší (#1212).
        $elsewhere = app(DictationRoom::class)->mismatch($call, $run);
        if ($elsewhere !== null) {
            return $elsewhere;
        }
        $target = CompanyContext::run($run->turn->companyId, fn (): Deferral|ToolOutcome => $this->card($call, $run, $text));
        if ($target instanceof ToolOutcome) {
            return $target;
        }

        // Kontrola proti diktátu až nad jistým příjemcem: kandidáti ani nedosažitelný člověk volání modelu nestojí.
        // Z kontejneru až při volání: registr rozhodnutí brány, který kontrola čte, závisí na nástrojích.
        return app(DictationCheck::class)->refusal($call, $run, $text)
            ?? $this->cardRaised($run, $this->proposals->raise($run->actor(), $run->approval($call, $target)));
    }

    /** Výsledek založení karty, který se týká jejího příjemce; co o něm Bára ví, přiloží jádro tahu (#933). */
    private function cardRaised(ToolRun $run, Result $raised): ToolOutcome
    {
        $outcome = ToolOutcome::ofProposal($raised, self::READY, self::FAILED);

        return $outcome->proposalId === null ? $outcome : $outcome->touching(...$this->recipient($run, $outcome->proposalId));
    }

    /**
     * Komu karta jde, podle karty samotné: obnovený tah příjemce znovu nehledá.
     *
     * @return list<RecordAddress>
     */
    private function recipient(ToolRun $run, string $proposalId): array
    {
        return CompanyContext::run($run->turn->companyId, function () use ($proposalId): array {
            $card = Proposal::query()->find($proposalId);
            $customer = $card === null ? null : ($this->proposals->customerRoomsOf([$card])[$card->id]['customer'] ?? null);

            return $customer === null ? [] : PersonTargets::addresses([$customer]);
        });
    }

    /** Karta se zněním pro člověka, kterého volání určuje jistě, nebo co s voláním dál. */
    private function card(ToolCall $call, ToolRun $run, string $text): Deferral|ToolOutcome
    {
        $target = $this->target($call);
        if ($target instanceof ToolOutcome) {
            return $target;
        }
        [$person, $candidates] = $target;

        if ($person === null) {
            return $candidates === [] ? new ToolOutcome(self::NOBODY)
                : PersonTargets::unresolved(self::NAME, $candidates, self::AFTER_CANDIDATES)->touching(...PersonTargets::addresses($candidates));
        }
        $wish = app(ChannelWish::class)->refusal($call, app(PersonContact::class)->offer($person->id), self::OTHER_CHANNEL);
        if ($wish !== null) {
            return (new ToolOutcome($wish))->touching(...PersonTargets::addresses([$person]));
        }
        // Kdo ještě nenapsal, dostane zprávu na zapsaný kontakt a místnost (předmět karty) se mu založí tady (#1926); neprojde-li pak kontrola diktátu nebo karta, další pokus použije tutéž. První zpráva nese na kartě podpis (#1591).
        $room = app(ReachableRoom::class)->open($run->actor(), $person->id, $run->idempotencyKey);

        return $room === null ? (new ToolOutcome(self::UNREACHABLE))->touching(...PersonTargets::addresses([$person])) : new Deferral(
            new SubjectRef(RoomSubject::NAME, $room),
            $this->sentence($run, $person, $call),
            CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => app(FirstContact::class)->signed($room, $run->actor()->id, $text)], null, channel: ChannelWish::of($call)),
        );
    }

    /**
     * Koho volání určuje jistě: zákazník místnosti `room_id` (i přesměrované), jinak člověk podle
     * {@see PersonTargets::certain()}. Místnost, která ve firmě není nebo nemá člověka, neurčuje nikoho.
     * Nese-li volání vedle `room_id` i `person_id` nebo `name`, musí obojí dát téhož jistého člověka;
     * jinak selže zavřeně a karta nevznikne nikomu. Platí i pro místnost, která nikoho neurčuje: rozpor, ne „nikdo“.
     *
     * @return array{0: ?Person, 1: list<Person>}|ToolOutcome
     */
    private function target(ToolCall $call): array|ToolOutcome
    {
        $room = self::given($call, 'room_id');
        if ($room === null) {
            return PersonTargets::certain($call, self::CANDIDATES);
        }
        try {
            $personId = RoomCustomer::of($room);
        } catch (ModelNotFoundException) {
            $personId = null;
        }
        $customer = $personId === null ? null : Person::query()->find($personId);
        if (self::given($call, 'person_id') === null && self::given($call, 'name') === null) {
            return [$customer, []];
        }
        if ($customer === null) {
            return ToolOutcome::error(self::CONFLICT);
        }

        return PersonTargets::certain($call, self::CANDIDATES)[0]?->id === $customer->id ? [$customer, []] : ToolOutcome::error(self::CONFLICT);
    }

    /** Neprázdný textový argument volání, jinak `null`. */
    private static function given(ToolCall $call, string $argument): ?string
    {
        $value = $call->input[$argument] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Věta karty s celým jménem i kontaktem z databáze, ať stejná příjmení rozezná dřív, než ťukne; s kanálem na přání
     * ukáže kontakt, kam zpráva tím kanálem odejde ({@see ChannelWish::contact()}), a kanál.
     *
     * TODO(#296): věta je kopie osobních údajů v obsahu návrhu a ve vstupu `RaiseProposal` v `action_invocations`; výmaz člověka je musí smazat.
     */
    private function sentence(ToolRun $run, Person $person, ToolCall $call): string
    {
        $gender = app(AssistantPersonas::class)->of($run->turn->companyId)->gender;
        $wish = app(ChannelWish::class);
        $recipient = array_filter([$person->display_name, $wish->contact($call, $person)], fn (?string $part) => $part !== null);

        return sprintf($gender->pick(...self::CARD), implode(', ', array_filter([$recipient === [] ? self::UNNAMED : implode(', ', $recipient), $wish->words($call)])));
    }
}
