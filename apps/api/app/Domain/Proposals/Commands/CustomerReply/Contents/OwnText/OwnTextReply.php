<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText;

use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Job;
use App\Domain\Papers\Sending\AttachedPaper;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\GrantedContent;
use App\Domain\Proposals\Commands\CustomerReply\Contents\LiftsBans;
use App\Domain\Proposals\Commands\CustomerReply\ReplyRoute;
use App\Domain\Proposals\Commands\OffersAutonomy;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\Stops\StopPeople;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Authorization\Consent;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\RuleInEffect;

/**
 * Vlastní text Báry ke schválení (`write_customer`, když dohoda říká „zeptej se“, z rozhovoru s řemeslníkem #2072 i ze zamyšlení #1281): `text` je
 * zpráva, jak prošla kontrolou tvrzení a jak ji řemeslník na kartě viděl, nepovinné `topic` téma, které u ní Bára
 * označila. Zpráva je vždy Bářina, i na jeho pokyn (zakladatel 17. 12. 2026: „Vždy Bářina (Doporučeno)“): jde s původem
 * `tradesman` (po souhlasu hned, v noci „Ráno v …“; ze zamyšlení stejně, zakladatel 23. 12. 2026), ale autor je parťák, takže převzetí jí dá oznámení AI
 * a při prvním kontaktu i firmu. Model text po schválení znovu nekontroluje: kontrola proběhla před kartou a řemeslník
 * text schválil. Tvrzení, o která se opírá (`claims`, cena nabídky v nedoručené zprávě), ale jdou s ní a ověří je kód před odesláním
 * stejně jako u každé zprávy z fronty.
 *
 * Zákaz kontaktu, „nikdy nezahajuj“ a „mluvím jen já“ ale platí i při schválení, ať přišly kdykoli (zakladatel
 * 17. 12. 2026: zákaz se ruší změnou pravidla, ne schválením karty): stejná pravidla jako pro Bářin vlastní text při
 * volání ({@see CustomerStop::of()} s původem `assistant`, téma podle {@see CustomerStop::agreement()}). Původ
 * `tradesman` je kvůli tichým hodinám a stropu nedrží, proto je drží obsah: při schválení {@see refusal()} a ve frontě
 * až do odeslání zpráva zahajovaná Bárou ({@see delivery()}, `held_as_assistant`; zakladatel 17. 12. 2026 k #2064:
 * „Ano, zákaz ji zastaví (Doporučeno)“), takže zákaz, který přijde mezi schválením s „Ráno v …“ a ranním odesláním,
 * ji zastaví stejnými pravidly ({@see CustomerStop::rulesOrigin()}). Text o zakázce drží i dohody na jejím
 * rozsahu ({@see ReplyRoute::jobId()}, #137). U zprávy kontaktní osobě drží její zákazy i zákazy
 * zákazníka, za kterého píše ({@see StopPeople}, #137).
 *
 * Zprávu, kterou řemeslník sám chtěl proti vlastní dohodě „sama nepiš“, jeho „ano“ na kartě pustí (`released`,
 * scénář 24, #2537), i zprávu, u které se jen neví, jestli se zakázky se zákazem týká (scénář 14): dohody, které karta řekla,
 * ji nedrží při schválení ani ve frontě, pro ostatní zprávy platí dál. Dohodu, která přibyla po vzniku karty, karta řekne a
 * zeptá se znovu ({@see self::unseenBans()}).
 * Zákaz, který přibude až po jeho „ano“, ji ve frontě zastaví ({@see CustomerStop::forbidding()}, scénář 44). Zákaz kontaktu od
 * zákazníka a „mluvím jen já“ ji drží pořád.
 *
 * S textem může jít dokument ({@see AttachedPaper}, #2288): o kartě pak rozhoduje dohoda o posílání dokumentů a při
 * schválení se ověří, že je to pořád poslední verze dokumentu téhož zákazníka.
 */
final readonly class OwnTextReply implements GrantedContent, LiftsBans, OffersAutonomy
{
    public const string NAME = 'own_text';

    /** ID verzí zákazů, které karta řekla a „ano“ je pustí; s polem `released`, podle kterého aplikace popíše tlačítka. */
    public const string RELEASED_RULES = 'released_rules';

    /** Čím je zakázka textu jistá ({@see ReplyRoute::jobConfirmed()}): záznamem, nebo tím, že ji karta jmenuje. Bez pole ji jen navrhla Bára. */
    public const string JOB_CONFIRMED = 'job_confirmed';

    public const string BY_RECORD = 'record';

    public const string ON_CARD = 'card';

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $reply, ?string $replyTo): void
    {
        PayloadFields::only($reply, ['text'], ['topic', 'claims', 'job_id', self::JOB_CONFIRMED, 'released', self::RELEASED_RULES], 'invalid_payload');
        PayloadFields::text($reply, 'text', 'invalid_payload');
        if (array_key_exists('topic', $reply)) {
            PayloadFields::text($reply, 'topic', 'invalid_payload');
        }
        if (array_key_exists('job_id', $reply)) {
            PayloadFields::id($reply, 'job_id', 'invalid_payload');
        }
        if (array_key_exists(self::JOB_CONFIRMED, $reply)) {
            PayloadFields::oneOf($reply, self::JOB_CONFIRMED, [self::BY_RECORD, self::ON_CARD], 'invalid_payload');
        }
        if (array_key_exists('released', $reply) && $reply['released'] !== true) {
            throw new Rejection('invalid_payload', 'Puštění dohody je buď `true`, nebo v odpovědi není.');
        }
        if (array_key_exists(self::RELEASED_RULES, $reply)) {
            PayloadFields::texts($reply, self::RELEASED_RULES, 'invalid_payload');
        }
        AttachedPaper::validate($reply);
    }

    /** Pravidla se berou z kontejneru až tady: příkaz drží registr celý běh workeru. */
    public function refusal(ApprovedCommand $command, array $reply, ?string $replyTo): ?string
    {
        $topic = is_string($reply['topic'] ?? null) ? $reply['topic'] : null;

        $jobId = app(ReplyRoute::class)->jobId($command->input, Proposal::query()->find($command->proposalId)?->turn_id);

        $room = $command->subject->id;
        $assistant = app(MessageOrigins::class)->of(InitiatedBy::Assistant);
        $people = app(StopPeople::class)->ofText($room, $replyTo);
        $stop = self::liftsAgreement($reply)
            ? CustomerStop::refusal($room, $assistant, $people) ?? CustomerStop::silent($room, allowedWhenSilent: false, also: $people)
            : CustomerStop::of($room, $assistant, allowedWhenSilent: false, template: null, topic: $topic, also: $people, about: $jobId === null ? null : Job::ref($jobId));

        return $stop->text ?? AttachedPaper::in($reply)?->refusal($command->subject->id);
    }

    /** Bez těch, které karta řekla. Zákaz, který přibude až po souhlasu, zastaví zprávu ve frontě ({@see CustomerStop::forbidding()}). */
    public function unseenBans(array $input, string $roomId, ?string $turnId): array
    {
        /** @var array<string, mixed> $reply objekt hlídá validate() */
        $reply = $input['reply'];
        if (! self::liftsAgreement($reply)) {
            return [];
        }
        $jobId = app(ReplyRoute::class)->jobId($input, $turnId);
        $people = app(StopPeople::class)->ofText($roomId, is_string($input['reply_to_input_id'] ?? null) ? $input['reply_to_input_id'] : null);
        $act = app(MessageActs::class)->initiated($roomId, $people, null, is_string($reply['topic'] ?? null) ? $reply['topic'] : null, $jobId === null ? null : Job::ref($jobId), ownText: true, consent: Consent::Member, confirmed: ReplyRoute::jobConfirmed($input, Consent::Member));
        $told = (array) ($reply[self::RELEASED_RULES] ?? []);

        return array_values(array_filter(
            array_map(fn (Reason $ban): RuleInEffect => $ban->rule, CustomerStop::bans($act)),
            fn (RuleInEffect $rule): bool => ! in_array($rule->versionId, $told, true),
        ));
    }

    /** Dohoda smí pustit jen text s dokumentem; samotný text a zpráva proti dohodě čekají vždy na řemeslníka. */
    public function grantedActions(array $reply): array
    {
        $paper = AttachedPaper::in($reply);

        return $paper === null || self::liftsAgreement($reply) ? [] : [$paper->release()];
    }

    /** S dokumentem nese zpráva odkaz do portálu; vydá se až tady, po souhlasu, a za řemeslníka, který ho dal. */
    public function released(ApprovedCommand $command, array $reply): array
    {
        $paper = AttachedPaper::in($reply);
        if ($paper === null) {
            return $reply;
        }
        $customer = RoomCustomer::of($command->subject->id) ?? throw new Rejection('no_customer', 'Zákazník už tu není, tak dokument neodešel.');
        $link = app(PortalLinks::class)->issueLinked(Actor::onBehalfOfTradesman($command->companyId, $command->approvedBy), $paper->jobId(), $customer, "{$command->idempotencyKey}:paper-link");

        return [...$reply, 'link' => ['kind' => PortalMessageLink::NAME, 'ref' => $link]];
    }

    /** Vlastní text jde pod klíčem příkazu, platí stále a zahajuje ho Bára: pravidla zákazníka ho drží až do odeslání. */
    public function delivery(ApprovedCommand $command, array $reply): array
    {
        return ['key' => $command->idempotencyKey, 'valid_until' => null, 'held_as_assistant' => true, ...(self::liftsAgreement($reply) ? ['consent' => Consent::MemberException] : [])];
    }

    /**
     * S dohodou o zprávách by Bára vlastní text poslala bez karty, ledaže se má ptát v jeho tématu (#488). Šablony ji nemají:
     * dohoda je nepouští (zakladatel 14. 12. 2026: „Jen vlastní zprávy Báry (Doporučeno)“). Karta proti dohodě se ptá jen na
     * jednu zprávu, trvalé povolení nenabízí.
     */
    public function offeredAutonomy(array $input): ?array
    {
        if (self::liftsAgreement($input)) {
            return null;
        }
        $paper = AttachedPaper::in($input);
        if ($paper !== null) {
            return ['area' => 'papers', 'topic' => null, 'action' => $paper->release()];
        }

        return ['area' => 'messages', 'topic' => is_string($input['topic'] ?? null) ? $input['topic'] : null, 'action' => null];
    }

    /** @param  array<string, mixed>  $reply */
    private static function liftsAgreement(array $reply): bool
    {
        return ($reply['released'] ?? false) === true;
    }

    /** Zakázka termínu, dokumentu nebo znovu posílané zprávy, o které text je; dodal ji kód, který kartu založil. */
    public function jobId(array $reply): ?string
    {
        return is_string($reply['job_id'] ?? null) ? $reply['job_id'] : null;
    }

    public function writtenByTradesman(MessageOrigin $origin): bool
    {
        return false;
    }

    public function composedByCode(): bool
    {
        return false;
    }
}
