<?php

namespace App\Domain\Conversation\Kinds\Erased;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\References\TurnReferences;
use App\Domain\Company\Membership;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Actions\AttachEntryThinking;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\FileUser\ConversationFileRetention;
use App\Domain\Conversation\Kinds\FileUser\FileUserKind;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalEntries;
use App\Domain\Conversation\Kinds\SystemInput;
use App\Domain\Documents\Document;
use App\Domain\Files\FileRejected;
use App\Domain\Files\PersonErasure\FilesErasureStep;
use App\Domain\Jobs\PersonErasure\JobTenure;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\LocksBeforeErasure;
use App\Domain\People\Person;
use App\Domain\Proposals\PersonErasure\ProposalsErasureStep;
use App\Domain\Proposals\PersonErasure\References\CardReference;
use App\Domain\Proposals\PersonErasure\References\CardReferences;
use App\Domain\Proposals\PersonErasure\References\ReferencesOfJobs;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectsOfPersons;
use App\Support\Database\Jsonb;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Krok výmazu člověka pro rozhovor řemeslníka s Bárou (#1569, ADR 0040; zakladatel 24. 12. 2026: „Ano, smazat“): z rozhovoru
 * každého člena firmy zmizí záznamy tahů, ve kterých Bára s vymazaným pracovala, i se soubory, které v nich řemeslník
 * poslal. Na místě záznamu zůstane řádek {@see ErasedKind} bez obsahu a bez odkazu na kartu a krok. Obsah smazaných záznamů
 * a přemýšlení u nich zmizí i ze vstupů příkazů, které je zapsaly ({@see AppendEntry}, {@see AttachEntryThinking}, #1570);
 * odmítnutý zápis záznamu žádný záznam nemá a nejde z něj poznat, čí slova nese, takže přijde o obsah vždy.
 *
 * Tah pracoval s vymazaným, když to říká fakt z dat; text se nečte (ADR 0041):
 * - stojí nad jeho subjektem (jeho místnost, zakázka, termín; {@see SubjectsOfPersons}, stejná definice jako u návrhů),
 * - založil kartu, kterou krok návrhů označil za jeho (`proposals.erased_at`, {@see ProposalsErasureStep}), nebo na takovou
 *   kartu odpovídal (karta je mezi jeho vstupy); která karta je jeho, rozhoduje jen krok návrhů, takže s kartou jeho
 *   současné zakázky zmizí i tah z doby, kdy zakázka patřila jinému (karta sama mizí taky),
 * - některé jeho volání nástroje neslo ID člověka, jeho subjektu nebo jiné jeho věci ({@see CardReference}: nabídka, doklad,
 *   platba) ve vstupu, ve výsledku nebo v bloku ({@see TurnReferences}); u zakázky, její nabídky, termínu a dokladu jen
 *   volání z doby, kdy byla jeho, ať ji potom dostal jiný zákazník, nebo k němu od jiného přešla ({@see JobTenures::strictlyOfPersons()}).
 *
 * Z tahu zmizí všechno, co do rozhovoru zapsal, a zprávy řemeslníka, na které odpovídal (jeho vstupy). Volný text se
 * nedělí: tah, ve kterém šla řeč i o jiném zákazníkovi, zmizí celý, i přehled dne nebo týdne s termínem vymazaného.
 * Rozdělaný stav jiného zákazníka ale přežije: místo karty, která vymazanému nepatří, její výsledek a místo kroku v tahu
 * zůstanou (jsou to odkazy bez textu). Zmizí i záznam, který je místem nebo výsledkem karty vymazaného, i když z tahu
 * není. Tah, který vymazaného jen jmenoval slovy a žádné ID nenesl, se nepozná a zůstane.
 * Zmizí i věta o vyřízení karty vymazaného kolegou: odkaz na kartu nenese, ale její ID je z karty odvozené.
 * TODO(#1569): místo kroku, který Bára udělala pro vymazaného, v tahu zůstává s krokem (texty kroků `assistant_steps`
 * výmaz zatím nemaže).
 * Shrnutí rozhovoru maže krok `assistant_derived_texts` a další záznam ho složí z toho, co zůstalo; paměť nástrojů a
 * záznamy volání modelu maže po výmazu `EraseTurnLog`. Opakovaný výmaz (po obnově ze zálohy) najde totéž podle týchž faktů.
 *
 * Záznamy patří jen svému uživateli (RLS `company_user_owner`), proto krok jde postupně kontextem každého člena firmy,
 * stejně jako krok `assistant_derived_texts`.
 * Soubor, který drží jiný záznam (účtenka nákladu) nebo je přílohou zprávy, kterou výmaz nechal, zůstane
 * ({@see FilesErasureStep::removeAll()}).
 *
 * Zámky: řádky záznamů `FOR UPDATE` v pořadí podle ID. Co jde poznat před krokem návrhů (subjekt tahu, stopa nástrojů),
 * zamyká předem ({@see LocksBeforeErasure}); záznamy karet člověka pozná až po něm a zamkne je při mazání. Řádek záznamu
 * jinak zamyká jen doplnění přemýšlení, které při tom na nic z výmazu nečeká.
 *
 * TODO(#1569): tah, který při výmazu běží, zapíše svou odpověď až po něm a ta zůstane.
 */
final readonly class ConversationErasureStep implements ErasureStep, LocksBeforeErasure
{
    /**
     * Záznam `entry` je vstupem tahu `t`: napsal ho řemeslník nebo je to výsledek karty, který tah spouští, a leží v jeho
     * rozsahu (po `after_input_id`, do `last_input_id` včetně). Tah, jehož kurzory nejsou záznamy tohoto rozhovoru, žádný
     * vstup nemá, takže jiný subjekt se stejným ID neprojde.
     */
    private const string INPUT_OF_TURN = 't.subject_id = entry.user_id
        and (entry.kind = any(cast(? as text[])) or (entry.kind = any(cast(? as text[])) and entry.body @> cast(? as jsonb)))
        and entry.seq <= (select seq from conversation_entries where id = t.last_input_id)
        and (t.after_input_id is null or entry.seq > (select seq from conversation_entries where id = t.after_input_id))';

    /**
     * Záznam `entry` není jen odkaz na věc, která žije dál: odkaz na kartu nebo krok bez vlastního textu (místo karty,
     * její výsledek, místo kroku) se smazaným tahem nemizí. Co je za ním, říkají data karty a kroku, ne text tahu: karta
     * jiného zákazníka čeká dál a krok zůstává v přehledu toho, co Bára udělala. Kartu vymazaného bere dotaz zvlášť.
     */
    private const string NOT_A_KEPT_REFERENCE = "not ((entry.proposal_id is not null or entry.step_id is not null) and not jsonb_exists(entry.body, 'text'))";

    public function __construct(
        private ProposalSubjects $subjects,
        private CardReferences $cards,
        private JobTenures $tenures,
        private TurnReferences $references,
        private EntryKinds $kinds,
    ) {}

    public function name(): string
    {
        return 'assistant_conversation';
    }

    public function lock(ActionContext $context, array $personIds): void
    {
        $this->asEachMember($personIds, fn (Builder $entries) => $entries->pluck('entry.id'));
    }

    /** @throws FileRejected */
    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $fileIds = $erased = [];
        $this->asEachMember($personIds, function (Builder $entries) use (&$fileIds, &$erased): void {
            /** @var array<string, string> $bodies */
            $bodies = $entries->pluck('entry.body', 'entry.id')->all();
            $erased = [...$erased, ...array_keys($bodies)];
            foreach ($bodies as $body) {
                $fileIds[] = ((array) json_decode($body, true, flags: JSON_THROW_ON_ERROR))[FileUserKind::FILE] ?? null;
            }
            foreach (array_chunk(array_keys($bodies), 500) as $entryIds) {
                DB::table('conversation_entries')->whereIn('id', $entryIds)->update(['kind' => ErasedKind::NAME, 'body' => '{}', 'proposal_id' => null, 'step_id' => null]);
            }
        });
        InvocationInput::redact($context, AppendEntry::class, ['entryId' => $erased], ['entry_id' => $erased], unlinked: true);
        InvocationInput::redact($context, AttachEntryThinking::class, ['entryId' => $erased]);
        /** @var array<string, string> $files */
        $files = DB::table('files')->whereIn('id', array_filter($fileIds, is_string(...)))->where('retention_class', ConversationFileRetention::NAME)
            // Soubor přiložený ke zprávě, kterou výmaz nechal (šla jinému zákazníkovi), patří k ní a zůstane.
            ->whereNotIn('id', DB::table('attachments')->select('file_id'))->pluck('object_id', 'id')->all();
        FilesErasureStep::removeAll($context, $files);
    }

    /**
     * Zamkne záznamy k výmazu v rozhovoru každého člena firmy, v pořadí podle ID, a předá je `$work`. Karty vymazaného
     * čte v kontextu člena: karty z jeho rozhovoru vidí jen on.
     *
     * @param  non-empty-list<string>  $personIds
     * @param  Closure(Builder): mixed  $work
     */
    private function asEachMember(array $personIds, Closure $work): void
    {
        $turns = $this->turns($personIds);
        /** @var list<string> $userIds */
        $userIds = Membership::query()->orderBy('user_id')->pluck('user_id')->all();
        foreach ($userIds as $userId) {
            UserContext::run($userId, function () use ($userId, $work, $turns): void {
                /** @var array<string, string|null> $raisedIn tah, který kartu založil, podle ID karty */
                $raisedIn = Proposal::query()->whereNotNull('erased_at')->orderBy('id')->pluck('turn_id', 'id')->all();
                $cards = array_keys($raisedIn);
                $work($this->entries($userId, [...$turns, ...array_values(array_filter($raisedIn)), ...$this->references->turns($cards), ...$this->answering($userId, $cards)], $cards));
            });
        }
    }

    /**
     * Tahy firmy, které s lidmi `$personIds` pracovaly: nad jejich subjektem nebo s jejich ID ve volání nástroje.
     *
     * @param  non-empty-list<string>  $personIds
     * @return list<string>
     */
    private function turns(array $personIds): array
    {
        $owned = [];
        foreach ($this->subjects->all() as $subject) {
            if ($subject instanceof SubjectsOfPersons) {
                $owned[$subject->name()] = $subject->idsOfPersons($personIds);
            }
        }
        $over = DB::table('assistant_turns')->where('company_id', CompanyContext::active())->where(function (Builder $theirs) use ($owned): void {
            $theirs->whereRaw('false');
            foreach ($owned as $type => $ids) {
                $theirs->orWhere(fn (Builder $subject) => $subject->where('subject_type', $type)->whereIn('subject_id', $ids));
            }
        });
        $things = array_merge(...array_map(fn (CardReference $reference): array => $reference->idsOfPersons($personIds), $this->cards->all()));
        // Mazání je nevratné, proto zakázka i její věci (nabídka, termín, doklad) jen za dobu, kdy byla jeho: i ta současná
        // až od chvíle, kdy k němu přešla. Zakázka, která nepřecházela, období nemá.
        $tenures = array_map(fn (JobTenure $tenure): array => [$this->withThings($tenure->jobIds), $tenure->period], $this->tenures->strictlyOfPersons($personIds));
        $timed = array_merge(...array_column($tenures, 0));
        /** @var list<string> $found */
        $found = [...$over->pluck('id')->all(), ...$this->references->turns(array_values(array_diff([...$personIds, ...array_merge(...array_values($owned)), ...$things], $timed)))];
        foreach ($tenures as [$ids, $period]) {
            $found = [...$found, ...$this->references->turns($ids, $period)];
        }

        return array_values(array_unique($found));
    }

    /**
     * Zakázky `$jobIds` a věci, které s nimi přecházejí na jiného zákazníka: nabídky ({@see ReferencesOfJobs}, stejně jako
     * u návrhů), termíny a doklady zakázky.
     *
     * @param  list<string>  $jobIds
     * @return list<string>
     */
    private function withThings(array $jobIds): array
    {
        $things = array_map(fn (CardReference $reference): array => $reference instanceof ReferencesOfJobs ? $reference->idsOfJobs($jobIds) : [], $this->cards->all());
        /** @var list<string> $appointments */
        $appointments = Appointment::query()->whereIn('job_id', $jobIds)->orderBy('id')->pluck('id')->all();
        /** @var list<string> $documents */
        $documents = Document::query()->whereIn('job_id', $jobIds)->orderBy('id')->pluck('id')->all();

        return array_merge($jobIds, $appointments, $documents, ...$things);
    }

    /**
     * Tahy rozhovoru `$userId`, které odpovídaly na kartu z `$cards`: karta je u některého jejich vstupu (výsledek karty,
     * slova řemeslníka ke kartě).
     *
     * @param  list<string>  $cards
     * @return list<string>
     */
    private function answering(string $userId, array $cards): array
    {
        /** @var list<string> */
        return DB::table('assistant_turns as t')->where('t.company_id', CompanyContext::active())->where('t.subject_id', $userId)
            ->whereExists(fn (Builder $entry) => $entry->from('conversation_entries as entry')->whereRaw(self::INPUT_OF_TURN, $this->inputKinds())
                ->whereRaw('entry.proposal_id = any(cast(? as uuid[]))', [self::uuids($cards)]))
            ->orderBy('t.id')->pluck('t.id')->all();
    }

    /**
     * Záznamy rozhovoru `$userId`, které ještě smazané nejsou a patří k tahům `$turns` (tah je zapsal, nebo je vzal jako
     * vstup) nebo jsou místem, výsledkem či větou o vyřízení kolegou ({@see ProposalEntries::colleagueNoticeId()}) karty
     * z `$cards`; zamčené, v pořadí podle ID.
     *
     * @param  list<string>  $turns
     * @param  list<string>  $cards
     */
    private function entries(string $userId, array $turns, array $cards): Builder
    {
        [$turns, $notices, $cards] = [self::uuids($turns), array_map(ProposalEntries::colleagueNoticeId(...), $cards), self::uuids($cards)];

        return DB::table('conversation_entries as entry')->where('entry.company_id', CompanyContext::active())->where('entry.user_id', $userId)
            ->where('entry.kind', '<>', ErasedKind::NAME)
            ->where(fn (Builder $theirs) => $theirs->whereRaw('entry.proposal_id = any(cast(? as uuid[]))', [$cards])->orWhereIn('entry.id', $notices)
                ->orWhere(fn (Builder $ofTurn) => $ofTurn->whereRaw(self::NOT_A_KEPT_REFERENCE)
                    ->where(fn (Builder $either) => $either->whereRaw('entry.turn_id = any(cast(? as uuid[]))', [$turns])
                        ->orWhereExists(fn (Builder $turn) => $turn->from('assistant_turns as t')->whereRaw('t.id = any(cast(? as uuid[]))', [$turns])->whereRaw(self::INPUT_OF_TURN, $this->inputKinds())))))
            ->orderBy('entry.id')->lockForUpdate();
    }

    /** @return array{string, string, string} hodnoty {@see self::INPUT_OF_TURN}: druhy od řemeslníka, druhy od systému a značka, že záznam tah spouští */
    private function inputKinds(): array
    {
        return [
            '{'.implode(',', $this->kinds->writtenBy(EntryAuthor::Tradesman)).'}',
            '{'.implode(',', $this->kinds->systemInputs()).'}',
            Jsonb::encode([SystemInput::STARTS_TURN => true]),
        ];
    }

    /** @param  list<string>  $ids */
    private static function uuids(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
