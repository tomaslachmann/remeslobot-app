<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\Resend;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\OpenItems\Undelivered\UndeliveredItems;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\InitiatedMessage\Writing\LiftableBan;
use App\Domain\Assistant\Outgoing\AsksCheck;
use App\Domain\Assistant\Outgoing\OutgoingChannels;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\ChannelWish\ChannelWish;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Assistant\Tools\WriteCustomer\Paper\PaperAttachment;
use App\Domain\Assistant\Tools\WriteCustomer\Waiting\WaitingOwnText;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\People\Person;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\Outbound\ContactPerson\ContactThread;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\Outbound\Undelivered\UndeliveredMessages;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rules\Authorization\Decision;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

/**
 * Tatáž zpráva jiným kanálem (#1592): operace nad zprávou, která zákazníkovi nedošla, ne nový text. `write_customer`
 * s `resend` (ID zprávy z {@see UndeliveredItems}) a `channel` pošle její znění beze změny: text bez oznámení AI, se kterým
 * se tehdy zařadila ({@see FirstContact::withoutDisclosure()}; o oznámení v novém kanálu rozhodne převzetí jako u každé
 * zprávy), s jejími tvrzeními a tématem. Model text nepíše a `text` z volání se nebere, takže tudy jiný text neodejde.
 * Kontrola tvrzení se proto nepouští: znění už jednou prošlo cestou zprávy Báry (kontrola, šablona, nebo souhlas
 * řemeslníka) a odešlo; nové v něm není nic. Výjimka je cena nabídky, kterou řemeslník mezitím upravuje nebo
 * změnil, a zůstatek faktury, který se změnil platbou: ty už oporu nemají a zpráva s nimi znovu neodejde ({@see ReplyClaims::lostSupport()}).
 *
 * Jestli ji chtěl poslat řemeslník, řekne z jeho slov táž otázka kontrole jako u nové zprávy ({@see AsksCheck}, #2064; zakladatel
 * 23. 12. 2026: „Odejít hned, je to můj pokyn (Doporučeno)“): jen odpověď, nálezy se neberou ({@see ClaimCheck::answersOnly()}).
 * Kanál bez otázek (Hlídač) model nevolá.
 *
 * Kód hlídá, co je operace: zpráva je mezi nedoručenými místnosti příjemce ({@see UndeliveredMessages::since()}, stejná
 * definice jako složka), psala ji Bára (`author_kind`), nenese odkaz (adresu z odkazu text nemá), kanál je jiný než ten,
 * kterým šla, příjemce volání je ten, komu zpráva šla (v místnosti zákazníka jsou i zprávy jeho kontaktní osobě, #137), a jde jím teď napsat ({@see ChannelWish}), a tatáž zpráva jinudy ještě nešla
 * ({@see UndeliveredMessages::resent()}) a řemeslník ji znovu poslat neodmítl ({@see WaitingOwnText::declined()}). Co smí Bára sama, říká dál modul psaní: pojistky a zákaz kontaktu
 * ({@see CustomerWriting::refusal()}), čekající zpráva ({@see WaitingOwnText}), dohoda o zprávách podle tématu zprávy a souhlas řemeslníka
 * ({@see CustomerWriting::needsApproval()}). Všechna odmítnutí mají druh {@see AttemptFailure::Refusal}.
 *
 * Že tatáž zpráva jinudy ještě nešla, se tu čte jen proto, aby se za odmítnutou zprávu neplatila kontrola. Kontrola trvá
 * vteřiny a Hlídač s řemeslníkem ji mohou poslat naráz, proto totéž pravidlo rozhodne ještě jednou zařazení pod zámkem
 * místnosti ({@see UndeliveredMessages::resent()}, v odchozích zprávách `resendOf`).
 *
 * TODO(#746): texty pro model bez evalu.
 *
 * @phpstan-import-type Target from CustomerWriting
 *
 * @phpstan-type Resent array{target: Target, text: string, claims: list<array<string, mixed>>, topic: ?string, approval: bool, decision: Decision, ban: ?LiftableBan, resend_of: string, answers: array<string, bool>}
 */
final readonly class UndeliveredResend
{
    public const string FIELD = 'resend';

    public const string DESCRIPTION = 'ID zprávy, která zákazníkovi nedošla (message_id z undelivered_message), když ji posíláš znovu jiným kanálem (channel). Odejde její znění beze změny, text pak nepiš.';

    public const string NOT_UNDELIVERED = 'Tahle zpráva mezi nedoručenými (undelivered_message) není, nic neodešlo.';

    public const string NOT_RESENDABLE = 'Tuhle zprávu sama znovu neposílej (psal ji řemeslník, nese odkaz, nebo už jednou šla jinudy), nic neodešlo. Řekni řemeslníkovi, co nedošlo.';

    public const string OTHER_CHANNEL = 'Zprávu, která nedošla, pošleš znovu jen kanálem z reachable_channels, kterým ještě nešla (channel), nic neodešlo.';

    /** TODO(#746): bez evalu. */
    public const string DECLINED = 'Tuhle zprávu řemeslník poslat nechtěl, nic neodešlo. Znovu mu ji nepředkládej.';

    /** `%s` je důvod druhu tvrzení ({@see ReplyClaims::lostSupport()}). TODO(#746): bez evalu. */
    public const string OUTDATED = 'Tuhle zprávu znovu neposílej, nic neodešlo. %s';

    /** `%s` je jméno a person_id toho, komu zpráva šla. TODO(#746): bez evalu. */
    public const string OTHER_RECIPIENT = 'Tahle zpráva šla někomu jinému, než komu teď píšeš, nic neodešlo. Šla: %s.';

    /** Znovu odchází jen původní znění, dokument by se tiše ztratil (#2288). TODO(#746): bez evalu. */
    public const string WITH_PAPER = 'Zprávu, která nedošla, nejde znovu poslat s dokumentem, nic neodešlo. Dokument pošli novou zprávou: paper_id a text, bez resend.';

    public function __construct(private UndeliveredMessages $undelivered, private FirstContact $firstContact, private ChannelWish $wish, private ContactThread $thread) {}

    /** Žádá volání znovu poslat nedoručenou zprávu? */
    public static function requested(ToolCall $call): bool
    {
        return is_string($call->input[self::FIELD] ?? null) && $call->input[self::FIELD] !== '';
    }

    /**
     * Znění nedoručené zprávy z volání pro příjemce podle modulu psaní `$writing`, nebo proč znovu odejít nesmí.
     *
     * @return Resent|ToolOutcome
     */
    public function of(ToolCall $call, ToolRun $run, CustomerWriting $writing, ?string $topic): array|ToolOutcome
    {
        $refusal = fn (string $text): ToolOutcome => ToolOutcome::error($text)->failedAs(AttemptFailure::Refusal);
        $prepared = CompanyContext::run($run->turn->companyId, function () use ($call, $run, $writing, $topic, $refusal): array|ToolOutcome {
            if (PaperAttachment::requested($call)) {
                return $refusal(self::WITH_PAPER);
            }
            $target = $writing->target($call, $run);
            if ($target instanceof ToolOutcome) {
                return $target->failedAs(AttemptFailure::Refusal);
            }
            $message = $this->message($call, $target['room_id']);
            if ($message === null) {
                return $refusal(self::NOT_UNDELIVERED);
            }
            // Zákazník a jeho kontaktní osoba mají zprávy v téže místnosti (#137): znění pro jednoho druhému nepatří.
            if (! $this->thread->goesTo($target['room_id'], $message->reply_to_id, $target['person_id'])) {
                return $refusal($this->otherRecipient($message));
            }
            $text = $this->firstContact->withoutDisclosure($message);
            if ($message->author_kind !== AuthorKind::Assistant || $message->link_kind !== null || $this->undelivered->resent($message, RoomRedirect::merged($target['room_id']), $text)) {
                return $refusal(self::NOT_RESENDABLE);
            }
            $lost = app(ReplyClaims::class)->lostSupport($run->turn->companyId, $target['room_id'], $message->channel, $message->claims ?? []);
            if ($lost !== null) {
                return $refusal(sprintf(self::OUTDATED, $lost));
            }
            $channel = ChannelWish::of($call);
            if ($channel === null || $channel === $message->channel) {
                return $refusal(self::OTHER_CHANNEL);
            }
            $topic = $message->topic ?? $topic;
            $unreachable = $this->wish->refusal($call, $this->thread->offer($target['room_id'], $target['person_id']), WriteCustomerTool::OTHER_CHANNEL);
            // Znovu poslaná zpráva mluví o téže zakázce jako původní, i z myšlení nad jinou; to drží i dohody zakázky tahu (#137).
            $about = $message->job_id === null ? $target : [...$target, 'job_id' => $message->job_id, 'job_proposed' => ! MessageActs::confirmed($message)];
            $waiting = app(WaitingOwnText::class);
            $stop = $unreachable !== null ? $refusal($unreachable) : $waiting->refusal($writing, $call, $run, $about, $topic)
                ?? ($target['job_id'] === null ? null : $waiting->refusal($writing, $call, $run, $target, $topic));
            if ($stop !== null) {
                return $stop;
            }

            $agreement = app(OwnTextAgreement::class);
            $decision = $agreement->of($run, $about, $topic);
            // Jistý zákaz odmítl modul psaní výš; tady zbývá jen zákaz zakázky, u které se neví, jestli se jí zpráva týká.
            $ban = $agreement->liftable($decision, null);

            return [
                'message' => ['target' => $about, 'text' => $text, 'claims' => $message->claims ?? [], 'topic' => $topic, 'decision' => $decision, 'ban' => $ban, 'approval' => $ban !== null || $writing->needsApproval($call, $run, $about, $decision) || ($target['job_id'] !== null && $writing->needsApproval($call, $run, $target, $agreement->of($run, $target, $topic))), 'resend_of' => $message->id],
                'declined' => app(WaitingOwnText::class)->declined($message, $target['room_id'], $text),
                'facts' => [...$writing->facts($call, $run, $target), ['kind' => ClaimCheck::UNDELIVERED_MESSAGE, 'content' => ['failed_channel' => $message->channel, 'channel' => $channel]]],
            ];
        });
        if ($prepared instanceof ToolOutcome) {
            return $prepared;
        }
        ['message' => $resent, 'declined' => $declined, 'facts' => $facts] = $prepared;
        // Volání modelu mimo transakci firmy; na kartu jde zpráva i bez odpovědi, tu potřebuje jen dřívější „ne“.
        $answers = $resent['approval'] && ! $declined ? [] : $this->answers($run->turn, $writing, $resent['text'], $facts);

        return $declined && $writing->origin($call, $run, $answers) === InitiatedBy::Assistant ? $refusal(self::DECLINED) : [...$resent, 'answers' => $answers];
    }

    /**
     * Odpovědi kontroly na otázky kanálu modulu psaní nad zněním `$text`; prázdné, když se kanál na nic neptá.
     *
     * @param  list<array{kind: string, content: array<string, mixed>}>  $facts
     * @return array<string, bool>
     */
    private function answers(AssistantTurn $turn, CustomerWriting $writing, string $text, array $facts): array
    {
        $channel = app(OutgoingChannels::class)->get($writing->channel());

        return $channel instanceof AsksCheck
            ? app(ClaimCheck::class)->answersOnly($turn->companyId, $channel->checkKind(), ['reply' => $text, 'claims' => [], 'facts' => [...app(CheckFacts::class)->of($turn), ...$facts]], $channel->questions())
            : [];
    }

    /** Komu zpráva `$message` šla ({@see self::OTHER_RECIPIENT}). */
    private function otherRecipient(RoomMessage $message): string
    {
        $personId = Addressee::recipient($message->company_id, $message->room_id, $message->reply_to_id)->personId;
        $person = $personId === null ? null : Person::query()->with('identifiers')->find($personId);

        return sprintf(self::OTHER_RECIPIENT, $person === null ? 'neznámý člověk' : ($person->shownName() ?? 'jméno neznám').", person_id: {$person->id}");
    }

    /** Nedoručená zpráva z volání v místnosti `$roomId` a místnostech do ní přiřazených, podle téže definice jako složka. */
    private function message(ToolCall $call, string $roomId): ?RoomMessage
    {
        $id = $call->input[self::FIELD];
        foreach ($this->undelivered->since(RoomRedirect::merged($roomId), CarbonImmutable::now()->subDays(Dossier::DAYS), Dossier::PER_PART) as $message) {
            if ($message->id === $id) {
                return $message;
            }
        }

        return null;
    }
}
