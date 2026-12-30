<?php

namespace App\Domain\Assistant\Tools\CustomerCard;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckVerdict;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\InitiatedMessage\Writing\LiftableBan;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\ChannelWish\ChannelWish;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport\LostSupportRecheck;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\CardNote\OwnTextCardNote;
use App\Domain\Assistant\Tools\WriteCustomer\Paper\PaperAttachment;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Names\FillPersonNameForms;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\CustomerReply\ReplyRoute;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\ContactPerson\ContactThread;
use App\Domain\Rooms\Outbound\ReachableChannels;
use App\Domain\Rooms\Outbound\Route\MessageRoute;
use App\Domain\Rules\SaidAgreements;
use App\Domain\Users\Gender\AccountGender;
use App\Support\Tenancy\CompanyContext;

/**
 * Karta se zprávou zákazníkovi, kterou Bára napsala v rozhovoru s řemeslníkem nebo v zamyšlení (#1281 A4): věta, komu
 * zpráva půjde, a výsledek založení pro model. Jedno místo pro karty se zprávou zákazníkovi, ať zní a chovají se stejně; dnes vlastní text Báry ke schválení (`write_customer`,
 * #2072, od #2064 jediný nástroj zprávy z rozhovoru s řemeslníkem) a věta karty s odpovědí, kterou zastavila kontrola ({@see unsure()}, #2380).
 *
 * Vlastní text ke schválení ({@see ownText()}, návrh #2064 díl 1): když modul psaní řekne, že zpráva potřebuje souhlas
 * řemeslníka ({@see CustomerWriting::needsApproval()}), vznikne karta z textu, který už prošel kontrolou tvrzení. Druhé
 * volání modelu ani druhá kontrola není: řemeslník schvaluje přesně to znění. Zpráva je Bářina (obsah {@see OwnTextReply})
 * s původem podle režimu tahu ({@see TurnMode::proposalOrigin()}): z rozhovoru i ze zamyšlení `tradesman`, po souhlasu odejde
 * hned a v noci karta nabídne „Ráno v …“ (zakladatel 23. 12. 2026: „Odejde hned jako z rozhovoru (Doporučeno)“).
 * Model dostane výsledek, ne mechaniku:
 * nic neodešlo, a od jádra tahu, že zpráva čeká na ano řemeslníka. Obnovený tah druhou kartu nezaloží ({@see replayedOwnText()}).
 *
 * Bere se z kontejneru až při volání (`TurnTools` žije celý běh workeru).
 */
final readonly class CustomerCard
{
    /**
     * Fakt bez slovníku mechaniky (rozhodnutí zakladatele 9. 12. 2026). Na co zpráva čeká a id pro nástroje připojí jádro tahu
     * jako u každé čekající karty (`WaitingStepNote`, {@see raised()}), tady se to neopakuje (review #2153 S3). TODO(#746): bez evalu.
     */
    public const string PENDING = 'Zákazníkovi zatím nic neodešlo.';

    /**
     * Komu zpráva opravdu jde, jako fakt za výsledkem odeslání i karty (živá zkouška #2142: S3, zpráva šla zákazníkovi
     * místnosti a Bára tvrdila jiné jméno z věty řemeslníka). `%s` je {@see Person::shownName()}. TODO(#746): text pro model bez evalu.
     */
    public const string RECIPIENT = ' Příjemce: %s. Komu jsi napsala, řekni řemeslníkovi podle toho; když myslel někoho jiného, řekni mu to po pravdě.';

    /** Začátek výsledku, když karta s vlastním textem nevznikla; za ním je důvod. */
    public const string NOT_PENDING = 'Zprávu ke schválení se nepodařilo připravit, nic neodešlo';

    /** Věta karty: komu to půjde a jestli to takhle může odejít; ženský, mužský tvar. */
    private const array CARD = ['Komu: %s. Napsala bych takhle. Můžu to poslat?', 'Komu: %s. Napsal bych takhle. Můžu to poslat?'];

    /**
     * Otázka karty, která jde proti vlastní dohodě řemeslníka na jeho pokyn (scénář 24; zakladatel 27. a 29. 12. 2026): `%1$s`
     * je věta dohody v uvozovkách, `%2$s` zájmeno příjemce i s mezerou ({@see WHOM}). Ženský, mužský tvar.
     */
    private const array CARD_BAN = ['Podle naší dohody %1$s %2$ssama nepíšu. Mám poslat jen tuhle jednu zprávu?', 'Podle naší dohody %1$s %2$ssám nepíšu. Mám poslat jen tuhle jednu zprávu?'];

    /** Otázka karty, když se neví, jestli se zpráva zakázky s dohodou týká (scénář 14); dohodu řekne dovětek ({@see OwnTextCardNote}). */
    private const string CARD_UNCERTAIN = 'Mám poslat jen tuhle jednu zprávu?';

    /** Příjemce té otázky podle jeho rodu; bez známého rodu ho věta vynechá. */
    private const array WHOM = ['jí ', 'mu '];

    /** Za výsledkem pro model u karty proti dohodě; `%s` je věta dohody v uvozovkách. TODO(#746): nový text pro model bez evalu. */
    public const string BAN = ' Podle dohody %s tomuhle zákazníkovi sama nepíšeš, proto se řemeslníka ptáš, jestli má odejít jen tahle jedna zpráva. Dohoda platí dál.';

    /** Totéž, když se neví, jestli se zpráva zakázky s dohodou týká; `%s` je věta dohody v uvozovkách. TODO(#746): nový text pro model bez evalu. */
    public const string BAN_UNCERTAIN = ' U jedné ze zakázek tohohle zákazníka platí dohoda %s a není jisté, jestli se jí zpráva týká, proto se řemeslníka ptáš, jestli má odejít jen tahle jedna zpráva. Dohoda platí dál.';

    /** Totéž u obnoveného tahu; `%s` je věta karty, která dohodu cituje. TODO(#746): nový text pro model bez evalu. */
    public const string BAN_REPLAYED = ' Zpráva jde proti vaší dohodě, že zákazníkovi sama nepíšeš, a dohoda platí dál. Řemeslník má u sebe otázku: „%s“';

    /** Věta karty s dokumentem (#2288): `%2$s` je jeho název; ženský, mužský tvar. */
    private const array PAPER_CARD = ['Poslat dokument „%2$s“? Komu: %1$s. Napsala bych k němu takhle.', 'Poslat dokument „%2$s“? Komu: %1$s. Napsal bych k němu takhle.'];

    /** Začátek věty karty s dokumentem, ve které kontrola něco našla; za ním je věta s nálezem ({@see CARD_MARKED}, {@see CARD_UNSURE}). */
    private const string PAPER = 'Poslat dokument „%s“? ';

    /**
     * Věta karty se zněním, ve kterém kontrola něco našla (#2311; zakladatel 24. 12. 2026: „Ano, nález ukázat na kartě
     * (Doporučeno)“, znění „„jen si nejsem jistá tímhle“ (Doporučeno)“): druhé `%s` jsou místa zprávy, která kontrola
     * označila, doslova a v uvozovkách. Věta platí pro každý nález, i pro údaj, který patří jinému zákazníkovi: „nemám podle
     * čeho ověřit“ by řemeslníka u částky, kterou zná, svedlo kartu schválit. Důvody kontroly na kartě nejsou: psala je pro model.
     */
    private const array CARD_MARKED = ['Komu: %s. Napsala bych takhle, jen si nejsem jistá tímhle: %s. Můžu to i tak poslat?', 'Komu: %s. Napsal bych takhle, jen si nejsem jistý tímhle: %s. Můžu to i tak poslat?'];

    /** Totéž, když kontrola žádné místo neoznačila doslova ze zprávy. */
    private const array CARD_UNSURE = ['Komu: %s. Napsala bych takhle, jen si v tom nejsem vším jistá. Můžu to i tak poslat?', 'Komu: %s. Napsal bych takhle, jen si v tom nejsem vším jistý. Můžu to i tak poslat?'];

    /**
     * Za výsledkem pro model, když kontrola ve znění něco našla (že čeká na jeho ano, připojí jádro tahu): `%1$s` je přesné
     * znění, které čeká, `%2$s` nálezy kontroly s důvody. Živá zkouška k3: Bára navrhla v odpovědi jiné znění, než čekalo
     * (jeho „Ano.“ pak poslalo to čekající), a řemeslníkovi říkala „Kontrola ji zastavila“; proto znění jako fakt a nic
     * o kontrole (živá zkouška k6: i zákaz o ní mluvit ji jmenoval a Bára pak řekla „kontrola zprávy nechce, abych ji poslala“; text mluví jen o její nejistotě). Živá zkouška k4: celé znění opsala do odpovědi 12 z 20; má ho na kartě, proto ho neopakuje. Důvody mluví jmény podkladů, proto „svými slovy“. TODO(#746): text pro model bez evalu.
     */
    public const string UNSURE = ' Připravená zpráva zní přesně takhle: „%1$s“ Řemeslník to znění vidí u sebe celé, tak mu ho neopakuj a jiné mu nenavrhuj. Sama si v ní nejsi jistá tímhle: %2$s. Je to tvoje nejistota o věci, tak ji tak řekni: jednou větou a svými slovy, který údaj nevíš jistě a proč (hlavně když se týká jiného zákazníka), a zeptej se, jestli zprávu máš i tak poslat.';

    /** Znaky, ze kterých samotných místo zprávy není: citaci jen z nich karta neukáže. */
    private const string BLANK = " \t\n\r.,;:!?";

    /** Člověk bez jména i identifikátoru; v kartě stojí samostatně. */
    private const string UNNAMED = 'zákazník';

    public function __construct(private AssistantPersonas $personas, private Proposals $proposals, private Actions $actions) {}

    /**
     * Věta karty firmy `$companyId`: příjemce z částí `$recipient` (jméno, kontakt; chybějící vynechá, bez žádné
     * „zákazník“) a za ním `$via`, kudy zpráva půjde, když ji někdo určil. Znění s nálezem kontroly (`$marked` není `null`)
     * věta řekne i s označenými místy; bez nich jen to, že si ve zprávě není vším jistá.
     *
     * Zpráva proti dohodě `$ban` se ptá jen na tuhle jednu a příjemce rodu `$whose` jmenuje zájmenem ({@see CARD_BAN}).
     *
     * @param  list<string|null>  $recipient
     * @param  list<string>|null  $marked  místa zprávy, která kontrola označila; `null` = znění kontrolou prošlo
     */
    public function sentence(string $companyId, array $recipient, ?string $via = null, ?array $marked = null, ?PaperAttachment $paper = null, ?LiftableBan $ban = null, ?AccountGender $whose = null): string
    {
        $gender = $this->personas->of($companyId)->gender;
        $parts = array_filter($recipient, fn (?string $part) => $part !== null);
        $whom = implode(', ', array_filter([$parts === [] ? self::UNNAMED : implode(', ', $parts), $via]));
        $lift = match (true) {
            $ban === null => '',
            $ban->refusal === null => self::CARD_UNCERTAIN,
            default => sprintf($gender->pick(...self::CARD_BAN), SaidAgreements::quoted($ban->certain()), $whose?->pick(...self::WHOM)),
        };
        if ($marked === null && $ban !== null && $paper === null) {
            return "Komu: {$whom}. {$lift}";
        }
        if ($marked === null) {
            return sprintf($gender->pick(...($paper === null ? self::CARD : self::PAPER_CARD)), $whom, $paper?->title()).($lift === '' ? '' : " {$lift}");
        }

        $document = $paper === null ? '' : sprintf(self::PAPER, $paper->title());

        return $document.($marked === [] ? sprintf($gender->pick(...self::CARD_UNSURE), $whom)
            : sprintf($gender->pick(...self::CARD_MARKED), $whom, implode(', ', array_map(fn (string $place): string => "„{$place}“", $marked)))).($lift === '' ? '' : " {$lift}");
    }

    /**
     * Výsledek založení karty `$raised` firmy `$companyId`, který se týká jejího příjemce; co o něm Bára ví, přiloží jádro tahu
     * (#933), stejně jako na co karta čeká a její id (čekající karta, {@see ToolOutcome::waitingCard()}).
     */
    public function raised(string $companyId, Result $raised, string $ready, string $failed): ToolOutcome
    {
        $outcome = ToolOutcome::ofProposal($raised, $ready, $failed)->waitingCard();

        return $outcome->proposalId === null ? $outcome : $outcome->touching(...$this->recipient($companyId, $outcome->proposalId));
    }

    /**
     * Karta s vlastním textem Báry `$text` do místnosti `$room` příjemci `$personId`, který prošel kontrolou tvrzení;
     * `$writing` je modul psaní režimu, který dodá výsledek pro model; `$topic` je téma, které
     * u něj Bára označila (při schválení podle něj rozhodne dohoda „nikdy nezahajuj“, {@see OwnTextReply}).
     * Kanál z volání ({@see ChannelWish::of()}, #1592) jde do příkazu i do věty karty: text psaný s představením pro ten
     * kanál odejde jím, ne výchozím. Věta ukáže jméno i kontakt, kam zpráva odejde, obojí od příjemce trasy ({@see self::contact()}; kontaktní osoba, která
     * psala naposledy, místo zákazníka místnosti, #788), jak platí ve chvíli vzniku karty; dnešní adresu nese `recipient` karty, ať
     * řemeslník rozezná stejná jména a pozná zákazníka bez jména (#1996, #478); stejně jako dřív karta znění z věty řemeslníka.
     *
     * Tvrzení `$claims`, o která se text opírá (nedoručená zpráva s cenou nabídky), jdou s kartou k odeslané zprávě: změní-li
     * se mezitím cena, zpráva z fronty neodejde ({@see LostSupportRecheck}).
     *
     * Znění, ve kterém kontrola něco našla (`$found`, #2311), prošlo jen formálně: věta karty označí místa, která
     * kontrola opsala doslova ze zprávy ({@see marked()}), a model dostane nálezy i s důvody.
     *
     * S dokumentem `$paper` (#2288) karta nese i jeho verzi, pod textem místo na odkaz do portálu a kanál dokumentu ({@see PaperAttachment::$channel}); věta ho
     * slovy řekne, jen když si o něj řeklo volání, kam zpráva jde, je z adresy vidět vždy.
     *
     * `$jobId` je zakázka, o které zpráva mluví ({@see OwnTextReply::jobId()}, #137), `$jobConfirmed` čím je jistá
     * ({@see OwnTextReply::JOB_CONFIRMED}).
     *
     * Zprávu proti vlastní dohodě řemeslníka `$ban` ({@see LiftableBan}) jeho „ano“ pustí jen jednou
     * a jen proti dohodám, které karta řekla (`released` a `released_rules` obsahu {@see OwnTextReply}). Nezná-li aplikace rod příjemce (starší záznam), věta ho nejmenuje a rod se doplní na příště.
     *
     * `$note` je dovětek věty o zakázce zprávy a dohodách, na kterých závisí ({@see OwnTextCardNote}).
     *
     * TODO(#296): věta je kopie osobních údajů v obsahu návrhu a ve vstupu `RaiseProposal` v `action_invocations`; výmaz člověka je musí smazat.
     *
     * @param  list<array<string, mixed>>  $claims
     */
    public function ownText(ToolCall $call, ToolRun $run, string $room, ?string $personId, string $text, array $claims, ?string $topic, CustomerWriting $writing, ?CheckVerdict $found = null, ?PaperAttachment $paper = null, ?string $jobId = null, ?LiftableBan $ban = null, string $note = '', ?string $jobConfirmed = null): ToolOutcome
    {
        $companyId = $run->turn->companyId;
        $wish = app(ChannelWish::class);
        // Kontaktní osoba v místnosti zákazníka (#137): příjemce nese vstup, na který zpráva odpovídá, i po schválení.
        $replyTo = CompanyContext::run($companyId, fn (): ?string => app(ContactThread::class)->inputOf($room, $personId));
        $claims = [...$claims, ...($paper?->attached()->reply()['claims'] ?? [])];
        $command = CustomerReplyCommand::call(app(TurnModes::class)->of($run->turn->mode)->proposalOrigin(), ['text' => $paper === null ? $text : PaperAttachment::withLink($text), ...($topic === null ? [] : ['topic' => $topic]), ...($claims === [] ? [] : ['claims' => $claims]), ...($jobId === null ? [] : ['job_id' => $jobId, ...($jobConfirmed === null ? [] : [OwnTextReply::JOB_CONFIRMED => $jobConfirmed])]), ...($ban === null ? [] : ['released' => true, OwnTextReply::RELEASED_RULES => $ban->versions()])], $replyTo, OwnTextReply::NAME, $paper === null ? ChannelWish::of($call) : $paper->channel);
        [$recipientId, $recipient, $person] = $this->addressee($run->turn, $room, $personId, $command);
        $deferral = new Deferral(
            new SubjectRef(RoomSubject::NAME, $room),
            $this->sentence($companyId, $recipient, $wish->words($call), $found === null ? null : self::marked($text, $found), $paper, $ban, $person?->gender).$note,
            $command,
        );
        $why = $found === null ? '' : sprintf(self::UNSURE, $text, implode('; ', $found->findings));
        $lift = $ban === null ? '' : ($ban->refusal === null ? sprintf(self::BAN_UNCERTAIN, SaidAgreements::quoted($ban->possible())) : sprintf(self::BAN, SaidAgreements::quoted($ban->certain())));
        if ($ban?->refusal !== null && $person?->lacksGender() === true) {
            dispatch(FillPersonNameForms::forGender($companyId, $person->id));
        }

        return $this->raised($companyId, $this->proposals->raise($run->actor(), $run->approval($call, $deferral)), $writing->pending($run, $recipientId).$lift.$why, self::NOT_PENDING);
    }

    /**
     * Věta karty, na kterou jde zpráva `$text` příkazu `$command` s nálezem kontroly `$found` mimo {@see ownText()}: odpověď, která
     * zákazníkovi předává slova řemeslníka (`reply_customer`, #2380). Stejná věta, příjemce i označená místa jako u vlastního
     * textu (#2311); `$via` je kanál na přání slovy.
     */
    public function unsure(AssistantTurn $turn, string $room, CommandCall $command, string $text, CheckVerdict $found, ?string $via): string
    {
        return $this->sentence($turn->companyId, $this->addressee($turn, $room, null, $command)[1], $via, self::marked($text, $found));
    }

    /**
     * Komu by příkaz `$command` z tahu `$turn` zprávu do místnosti `$room` poslal: ID (jinak `$personId`) jméno s kontaktem pro větu karty a jeho záznam.
     *
     * @return array{string|null, list<string|null>, Person|null}
     */
    private function addressee(AssistantTurn $turn, string $room, ?string $personId, CommandCall $command): array
    {
        return CompanyContext::run($turn->companyId, function () use ($turn, $room, $personId, $command): array {
            $route = app(ReplyRoute::class)->chosen($command->input, $turn->companyId, $room, $turn->id, partOfConversation: false);
            $recipientId = $route?->recipient()->personId ?? $personId;
            $person = $recipientId === null ? null : Person::query()->find($recipientId);

            return [$recipientId, $person === null ? [] : [$person->display_name, $route === null ? null : $this->contact($route)], $person];
        });
    }

    /**
     * Místa zprávy `$text`, která kontrola označila: citace bez mezer okolo, každá jednou. Citaci, která ve zprávě doslova
     * není nebo je jen z mezer a interpunkce, karta neukáže (porovnání řetězců, text kód nečte).
     *
     * @return list<string>
     */
    private static function marked(string $text, CheckVerdict $found): array
    {
        return array_values(array_unique(array_filter(
            array_map(trim(...), $found->quotes),
            fn (string $quote): bool => trim($quote, self::BLANK) !== '' && str_contains($text, $quote),
        )));
    }

    /**
     * Kontakt, na který by zpráva trasou `$route` odešla, v zápisu pro čtení: trasa schválené karty ({@see ReplyRoute::chosen()})
     * a adresa z odeslání kanálu ({@see ReachableChannels::addressIn()}), stejně jako `recipient` karty v API (#788); žádné
     * druhé hledání kontaktu. `null`, když kanál adresu nemá (výloha). Ve firmě z kontextu volajícího.
     */
    private function contact(MessageRoute $route): ?string
    {
        $channel = app(Channels::class)->get($route->channel);
        $address = app(ReachableChannels::class)->addressIn($channel, $route->recipient())['address'] ?? null;
        $type = $channel->senderIdentifierType();

        return $address === null || $type === null ? $address : app(IdentifierTypes::class)->get($type)->shown($address);
    }

    /** {@see self::RECIPIENT} pro člověka `$personId` firmy `$companyId`; prázdné, když ho nejde pojmenovat. */
    public function recipientFact(string $companyId, ?string $personId): string
    {
        $name = $personId === null ? null : CompanyContext::run($companyId, fn (): ?string => Person::query()->find($personId)?->shownName());

        return $name === null ? '' : self::recipientNamed($name);
    }

    /** {@see self::RECIPIENT} pro příjemce jménem `$name`. */
    public static function recipientNamed(string $name): string
    {
        return sprintf(self::RECIPIENT, $name);
    }

    /**
     * Karta s vlastním textem, kterou toto volání už založilo (obnovený tah), nebo `null`. Nálezy kontroly výsledek už
     * nenese (kontrola se znovu nevolá); co si Bára není jistá, ukazuje karta.
     */
    public function replayedOwnText(ToolRun $run, CustomerWriting $writing): ?ToolOutcome
    {
        $raised = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);

        return $raised === null ? null : app(CardByAgreement::class)->resumed($run) ?? $this->raised($run->turn->companyId, $raised, $writing->pending($run, null).$this->liftFact($run->turn->companyId, $raised), self::NOT_PENDING);
    }

    /** {@see self::BAN_REPLAYED} karty `$raised`, která jde proti dohodě; jinak prázdné. */
    private function liftFact(string $companyId, Result $raised): string
    {
        $id = $raised->data['proposal_id'] ?? null;
        $payload = is_string($id) ? CompanyContext::run($companyId, fn () => Proposal::query()->find($id)?->payload) : null;
        $question = data_get($payload, 'text');

        return data_get($payload, 'command.input.reply.released') === true && is_string($question) ? sprintf(self::BAN_REPLAYED, $question) : '';
    }

    /**
     * Komu karta jde, podle karty samotné: obnovený tah příjemce znovu nehledá.
     *
     * @return list<RecordAddress>
     */
    private function recipient(string $companyId, string $proposalId): array
    {
        return CompanyContext::run($companyId, function () use ($proposalId): array {
            $card = Proposal::query()->find($proposalId);
            $customer = $card === null ? null : ($this->proposals->customerRoomsOf([$card])[$card->id]['customer'] ?? null);

            return $customer === null ? [] : PersonTargets::addresses([$customer]);
        });
    }
}
