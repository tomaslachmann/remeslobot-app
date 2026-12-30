<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanStatement;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\Conversation\CardAnswers;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\CollidingMoves\SpokenAbout\SpokenAbout;
use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\AppAction\AppActionKind;
use App\Domain\Conversation\Kinds\ProposalOutcome\ProposalOutcomeKind;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Domain\Rooms\MessageDirection;
use App\Http\Resources\Conversation\ConversationEntryResource;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Conversation\RecordingStream;
use Tests\Support\Conversations;

/**
 * Harness pro tahy v režimu `tradesman` (#219): skutečný režim se streamem, který si zprávy
 * pamatuje ({@see RecordingStream}), zpráva řemeslníka do jeho rozhovoru a tah nad ním, jak ho
 * pouští job; čtení záznamů rozhovoru a odchozích zpráv zákazníkům.
 */
final class TradesmanTurns
{
    public static function install(): void
    {
        RecordingStream::install();
        // Režim drží stream z konstruktoru: registr režimů se postaví znovu.
        app()->forgetInstance(TurnModes::class);
        // Kontrola odpovědi řemeslníkovi běží i v tahu s pamětí nástrojů (#1717): kdo ji neskriptuje, dostane „prošla“.
        app(FakeModel::class)->answering(ConversationAnswerCheck::NAME, ReplyTurns::checkPasses());
        // Stejně volání stranou nad jeho slovy u přesunů termínů (#1611): kdo ho neskriptuje, dostane „o nikom nic neřekl“.
        app(FakeModel::class)->answering(SpokenAbout::PURPOSE, ReplyTurns::spokenAbout());
    }

    /** Kontrolu odpovědi řemeslníkovi test skriptuje sám: výchozí „prošla“ se vypne. */
    public static function scriptedChecks(): void
    {
        app(FakeModel::class)->answering(ConversationAnswerCheck::NAME, null);
    }

    /**
     * Řemeslník scény napíše `$text` a proběhne tah, ve kterém model odpoví `$replies`. S `$room` diktuje z místnosti
     * zákazníka: zpráva nese `room_id` stejně jako z API (#1212).
     *
     * @param  list<Reply|Closure(Prompt): Reply>  $replies
     */
    public static function ask(Appointments $scene, string $text, array $replies, ?string $room = null): FakeModel
    {
        $model = FakeModel::swap($replies);
        Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => $text, ...($room === null ? [] : [TextUserKind::ROOM => $room])]);
        self::run($scene);

        return $model;
    }

    /**
     * Data subjektu z vrstvy 5 tahu řemeslníka (`conversation`): JSON pod úvodním řádkem v prvním bloku. Za subjektem
     * stojí další bloky dat režimu (`known_so_far` #1499, otázky kontaktů #1571), ty se nečtou. Subjekt je JSON bez
     * prázdných řádků, takže první blok končí prvním prázdným řádkem.
     *
     * @return array<string, mixed>
     */
    public static function subject(string $system): array
    {
        [, $data] = explode("\n", explode("\n\n", $system, 2)[0], 2);

        /** @var array<string, mixed> */
        return json_decode($data, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Úkony řemeslníka v aplikaci, jak je model dostane v tahu: fakta ve vlastním seznamu vedle historie, od nejstaršího.
     *
     * @return list<array<string, mixed>>
     */
    public static function toldInApp(string $system): array
    {
        /** @var list<array<string, mixed>> */
        return self::subject($system)['conversation'][AppActionKind::FACTS] ?? [];
    }

    /** Jeden běh tahu nad rozhovorem řemeslníka scény, jak ho pouští job. */
    public static function run(Appointments $scene): bool
    {
        return app(AssistantTurns::class)->run($scene->company->id, ConversationTurnSubject::NAME, $scene->workerId, AssistantMode::Tradesman);
    }

    /**
     * Záznamy rozhovoru řemeslníka scény v pořadí: druh a obsah.
     *
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    public static function entries(Appointments $scene): array
    {
        return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => ConversationEntry::query()->orderBy('seq')->get()
            ->map(fn (ConversationEntry $entry) => [$entry->kind, $entry->body])->values()->all()));
    }

    /**
     * Záznamy rozhovoru řemeslníka scény tak, jak je vrací API aplikaci (v pořadí).
     *
     * @return list<array<string, mixed>>
     */
    public static function api(Appointments $scene): array
    {
        return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => ConversationEntry::query()->orderBy('seq')->get()
            ->map(fn (ConversationEntry $entry) => ConversationEntryResource::make($entry)->resolve(request()))->values()->all()));
    }

    /**
     * Odpověď z posledního výsledku karty od systému v rozhovoru řemeslníka scény, jak ji dostane model ve vstupu tahu
     * (`outcome.answer`, {@see CardAnswers::systemOutcomes()}): fakta, která dřív nesla věta za něj (#1828).
     */
    public static function outcomeAnswer(Appointments $scene): ?string
    {
        return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, function (): ?string {
            $entry = ConversationEntry::query()->where('kind', ProposalOutcomeKind::NAME)->orderByDesc('seq')->first();
            $answer = $entry === null ? null : (app(CardAnswers::class)->systemOutcomes([$entry])[$entry->id]['answer'] ?? null);

            return is_string($answer) ? $answer : null;
        }));
    }

    /** Obsah posledního bloku v rozhovoru řemeslníka scény. */
    public static function lastBlock(Appointments $scene): mixed
    {
        $blocks = array_values(array_filter(self::entries($scene), fn (array $entry) => $entry[0] === 'block'));

        return $blocks === [] ? null : end($blocks)[1];
    }

    /** Odchozí zprávy všem zákazníkům firmy (všechny místnosti a kanály). */
    public static function outbound(Company $company): int
    {
        return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('direction', MessageDirection::Outbound->value)->count());
    }

    /** ID posledního výsledku karty od systému v rozhovoru řemeslníka scény: u ťuknuté možnosti jeho odpověď (#1828). */
    public static function lastOutcome(Appointments $scene): string
    {
        return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => (string) ConversationEntry::query()->where('kind', ProposalOutcomeKind::NAME)->orderByDesc('seq')->value('id')));
    }

    /** ID poslední zprávy řemeslníka scény v jeho rozhovoru. */
    public static function lastSaid(Appointments $scene): string
    {
        return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => (string) ConversationEntry::query()->where('kind', 'text_user')->orderByDesc('seq')->value('id')));
    }

    /**
     * Výrok řemeslníka ze záznamu `$entryId` v rozhovoru scény, jak ho dostane kontrola zprávy zákazníkovi; `null`, když
     * záznam jeho slova nenese.
     *
     * @return array{said: string, question?: string, at: array<string, mixed>}|null
     */
    public static function statement(Appointments $scene, string $entryId): ?array
    {
        return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, function () use ($entryId): ?array {
            $entry = ConversationEntry::query()->findOrFail($entryId);

            return app(TradesmanStatement::class)->of($entry, app(CardAnswers::class)->answers([$entry])[$entry->id] ?? null);
        }));
    }

    /**
     * Další odpověď modelu: kontrole proti diktátu (#181) projde, když přijde ona; jinak `$otherwise`. Pro tahy,
     * ve kterých kontrola podle příjemce proběhnout může i nemusí.
     */
    public static function checkPassesOr(Reply $otherwise): Closure
    {
        return fn (Prompt $prompt): Reply => $prompt->purpose === InitiatedMessageCheck::NAME ? ReplyTurns::checkPasses() : $otherwise;
    }
}
