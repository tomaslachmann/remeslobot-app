<?php

namespace App\Domain\Assistant\Tools\ResendUndelivered;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\OpenItems\Undelivered\UndeliveredItems;
use App\Domain\Assistant\Tools\ChannelWish\ChannelWish;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\Undelivered\UndeliveredMessages;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

/**
 * Nový pokus o zprávu, která zákazníkovi nedošla, jiným kanálem `resend_undelivered(person_id | name, channel)` (#1592,
 * story #37 UC-6): Bára řekne řemeslníkovi, co nedošlo, a dá mu kartu „poslala bych ji znovu e-mailem“. Že zpráva nedošla
 * a kudy jde člověku teď napsat, má ve složce ({@see UndeliveredItems}); co s tím, rozhodne ona. Kód jen vezme jeho
 * nedoručenou zprávu ({@see UndeliveredMessages}), ověří kanál proti nabídce kanálů člověka ({@see ChannelWish},
 * {@see PersonContact::offer()}, adresu model nedodává) a založí kartu se zněním té zprávy bez úvodu, který jí přidalo
 * převzetí. Po souhlasu odejde jako nová zpráva (`customer_reply` s kanálem, #1593); nedoručená zůstane v historii se stavem.
 * Původ nové zprávy je původ nedoručené, omezený tahem karty jako u každé karty se zprávou ({@see CustomerReplyCommand}).
 *
 * Nástroj vždy jen založí kartu, zákazníkovi z něj nic neodejde (třída rizika je založení návrhu), v rozhovoru
 * s řemeslníkem (na jeho pokyn) i v přemýšlení. Zpráva s odkazem do portálu (doklad, nabídka) kartou nejde: text nese jen
 * zástupné místo odkazu. Zákazník se zákazem kontaktu kartu nedostane.
 */
final readonly class ResendUndeliveredTool implements TurnTool
{
    public const string NAME = 'resend_undelivered';

    /** Kolik lidí se stejným jménem model dostane na výběr (stejně jako `draft_customer_message`). */
    private const int CANDIDATES = 5;

    /** TODO(#746): text pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi poslat zprávu, která zákazníkovi nedošla, znovu jiným kanálem: založí kartu se zněním té zprávy a odejde až po jeho souhlasu. '
        .'V přemýšlení ji máš ve složce v '.UndeliveredItems::NAME.' i s důvodem a kanály, kterými jde člověku teď napsat (reachable_channels): pošli její person_id a kanál z reachable_channels. V rozhovoru s řemeslníkem urči člověka jménem nebo person_id. '
        .'Když v reachable_channels jiný kanál není, nevolej to a zeptej se řemeslníka na jiný kontakt. '
        .'Zprávu, kterou psal řemeslník sám (initiated_by tradesman), mu jen oznam; kartu dej, až když ti řekne, ať ji pošleš. Když nový pokus už jednou odmítl, znovu ho nenabízej. '
        .'Dokud kartu neschválí, neříkej, že zpráva odešla.';

    private const string PERSON_DESCRIPTION = 'ID člověka z '.UndeliveredItems::NAME.' ve složce nebo z výsledku, tohoto tahu i dřívějšího.';

    private const string NAME_DESCRIPTION = 'Celé jméno člověka v 1. pádě, když person_id nemáš.';

    private const string CHANNEL_DESCRIPTION = 'Kanál, kterým zprávu poslat znovu (SMS je sms, e-mail email).';

    /** TODO(#746): text pro model bez evalu. */
    public const string NOTHING = 'Tomuhle člověku teď žádná zpráva nedošla, karta nevznikla.';

    /** TODO(#746): text pro model bez evalu. */
    public const string LINKED = 'Nedoručená zpráva nese odkaz do portálu (doklad nebo nabídku), takhle ji znovu neposílám. Karta nevznikla. Řekni řemeslníkovi, že nedošla.';

    /** TODO(#746): text pro model bez evalu. */
    public const string REFUSED = 'Zákazník řekl, ať mu nepíšeme, takže mu zprávu znovu neposílám. Karta nevznikla. Řekni to řemeslníkovi.';

    /** Co dál, když kanál nejde ({@see ChannelWish::refusal()}). TODO(#746): text pro model bez evalu. */
    public const string OTHER_CHANNEL = 'Karta nevznikla. Nabídni řemeslníkovi kanál, který jde, nebo se ho zeptej na jiný kontakt.';

    /** TODO(#746): text pro model bez evalu. */
    public const string AFTER_CANDIDATES = 'Karta nevznikla. Sedí-li to na jediného kandidáta, pošli to znovu s jeho person_id; jinak se zeptej řemeslníka, koho myslí.';

    /** Věta karty: komu, kudy zpráva nedošla a kudy půjde; ženský, mužský tvar. TODO(#746): text pro řemeslníka bez evalu. */
    private const array CARD = [
        'Komu: %s. Zpráva poslaná %s nedošla, poslala bych ji znovu %s. Můžu ji poslat?',
        'Komu: %s. Zpráva poslaná %s nedošla, poslal bych ji znovu %s. Můžu ji poslat?',
    ];

    private const string FAILED = 'Karta s novým pokusem o zprávu nešla založit';

    public function __construct(private CommandCards $cards, private ChannelWish $wish, private Channels $channels) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'person_id' => ['type' => 'string', 'description' => self::PERSON_DESCRIPTION],
                'name' => ['type' => 'string', 'maxLength' => 120, 'description' => self::NAME_DESCRIPTION],
                ChannelWish::FIELD => $this->wish->schema(self::CHANNEL_DESCRIPTION),
            ],
            'required' => [ChannelWish::FIELD],
        ], StrictSchema::JSON_FLAGS));
    }

    /** Nástroj jen zakládá kartu; zprávu pošle až příkaz po souhlasu. */
    public function riskType(): string
    {
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn (): ?string => PersonTargets::certain($call, 1)[0]?->id);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman, AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return $this->cards->raise($call, $run, fn (): Deferral|ToolOutcome => $this->card($call, $run), self::FAILED, cardInResult: true);
    }

    /** Karta s novým pokusem, nebo proč nevznikla. Běží ve firmě tahu. */
    private function card(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        [$person, $candidates] = PersonTargets::certain($call, self::CANDIDATES);
        if ($person === null) {
            return PersonTargets::unresolved(self::NAME, $candidates, self::AFTER_CANDIDATES)->touching(...PersonTargets::addresses($candidates));
        }
        $room = RoomCustomer::roomIdOfPerson($person->id);
        // Kontakt a nedoručené zprávy z kontejneru až při volání: registr nástrojů žije celý běh workeru.
        $undelivered = app(UndeliveredMessages::class);
        $message = $room === null ? null : $undelivered->latest(RoomRedirect::merged($room), CarbonImmutable::now());
        $refusal = match (true) {
            $room === null || $message === null => self::NOTHING,
            $message->link_kind !== null => self::LINKED,
            RoomCustomer::personRefused($person->id) => self::REFUSED,
            default => $this->wish->refusal($call, app(PersonContact::class)->offer($person->id), self::OTHER_CHANNEL),
        };
        $channel = ChannelWish::of($call);
        if ($refusal !== null || $room === null || $message === null || $channel === null) {
            return (new ToolOutcome($refusal ?? self::OTHER_CHANNEL))->touching(...PersonTargets::addresses([$person]));
        }

        return new Deferral(
            new SubjectRef(RoomSubject::NAME, $room),
            $this->sentence($run, $person, $message, $call),
            CustomerReplyCommand::call($message->initiated_by ?? InitiatedBy::Assistant, ['text' => $undelivered->text($message)], null, channel: $channel),
        );
    }

    /** Věta karty s celým jménem a kontaktem, kam zpráva odejde ({@see ChannelWish::contact()}), a oběma kanály. */
    private function sentence(ToolRun $run, Person $person, RoomMessage $message, ToolCall $call): string
    {
        $gender = app(AssistantPersonas::class)->of($run->turn->companyId)->gender;
        $recipient = implode(', ', array_filter([$person->display_name, $this->wish->contact($call, $person)], fn (?string $part) => $part !== null && $part !== ''));

        return sprintf($gender->pick(...self::CARD), $recipient === '' ? 'zákazník' : $recipient, $this->channels->get($message->channel)->viaWords(), (string) $this->wish->words($call));
    }
}
