<?php

namespace App\Domain\Dictation\Approval;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Outcome;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\BlockWrite;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\WritesBeforeProposals;
use App\Domain\Dictation\Dictation;
use App\Domain\Dictation\Dictations;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Support\Json\CanonicalJson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;

/**
 * Hotový blok diktátu jako návrhy ke schválení (ADR 0042, návrh §3.1; #269). Po konci diktátu bez
 * otázek převede modul druhu věty blok na odložené příkazy ({@see SentenceKind::proposals()})
 * a parťák každý navrhne řemeslníkovi, který diktoval, v jeho rozhovoru. Bez souhlasu se nic
 * neprovede; podpis i text karty určí příkaz (text doplní schválení ze vstupu, tady se neposílá). Jádro se podle druhu věty nevětví: druh bez
 * příkazu návrh nemá.
 *
 * Klíč návrhu je `dictation:{id}:proposal:{klíč z bloku}`, takže opakovaný nebo souběžný konec
 * návrh nezdvojí a konec, který po pádu požadavku návrh nezaložil, ho založí při opakování.
 * Návrh se zakládá v požadavku konce, aby ho odpověď vrátila; gateway proto opakuje konec až do
 * úspěchu (#108).
 *
 * Dokud jsou otázky po domluvení, návrh nevznikne; vznikne z bloku doplněného odpověďmi
 * ({@see Dictations::answer()}).
 *
 * Druh věty se zápisy před návrhy ({@see WritesBeforeProposals}, úzká výjimka z ADR 0042) je má provedené
 * dřív: každý za parťáka diktujícího pod klíčem `dictation:{id}:write:{klíč ze zápisu}`, takže opakovaný konec
 * zápis nezdvojí a vrátí tentýž výsledek. Návrh ze zápisu má klíč návrhu jako ostatní.
 */
final readonly class BlockApproval
{
    public function __construct(private Proposals $proposals, private SentenceKinds $kinds, private Actions $actions) {}

    /** Provede zápisy hotového bloku skončeného diktátu a založí jeho návrhy, které ještě nevznikly. */
    public function raise(string $companyId, string $dictationId): void
    {
        [$userId, $missing, $writes] = CompanyContext::run($companyId, fn () => $this->missing($dictationId));
        $written = self::distinct(array_filter(array_map(fn (BlockWrite $write) => $this->write($companyId, $userId, $dictationId, $write), $writes)));
        $new = CompanyContext::run($companyId, fn () => array_filter($written, fn (BlockProposal $proposal) => ! $this->exists(self::prefix($dictationId).$proposal->key)));

        foreach ([...$missing, ...$new] as $proposal) {
            $this->raiseOne($companyId, $userId, $dictationId, $proposal);
        }
    }

    /**
     * Návrhy z hotového bloku diktátu `$dictation` v pořadí řádků bloku (klíč návrhu je `row_id`),
     * návrh z celého bloku za nimi v pořadí vzniku; prázdné, dokud diktát běží.
     *
     * @return list<string>
     */
    public function idsOf(Dictation $dictation): array
    {
        if (! $dictation->finished()) {
            return [];
        }
        $prefix = self::prefix($dictation->id);
        $proposals = CompanyContext::run($dictation->company_id, fn () => Proposal::query()->where('idempotency_key', 'like', $prefix.'%')
            ->orderBy('created_at')->orderBy('id')->get(['id', 'idempotency_key'])->all());
        $rows = array_flip($dictation->block()->rows());
        $position = fn (Proposal $proposal): int => $rows[substr($proposal->idempotency_key, strlen($prefix))] ?? PHP_INT_MAX;
        usort($proposals, fn (Proposal $a, Proposal $b) => $position($a) <=> $position($b));

        return array_map(fn (Proposal $proposal) => $proposal->id, $proposals);
    }

    private function raiseOne(string $companyId, string $userId, string $dictationId, BlockProposal $proposal): void
    {
        $key = self::prefix($dictationId).$proposal->key;
        $payload = ['command' => ['type' => $proposal->command, 'input' => $proposal->input]];

        try {
            $result = $this->proposals->raise(Actor::assistantFor($companyId, $userId), new RaiseProposal(ApprovalType::NAME, ConversationSubject::NAME, $userId, $payload, $key, about: About::card()));
            $reason = $result->ok() ? null : $result->rejectionCode('rejected');
        } catch (IdempotencyKeyConflict) {
            // Klíč drží souběžný konec, který návrh právě zakládá, nebo dřívější pokus odmítnutý nad
            // jiným vstupem (ceník se mezitím změnil); jestli návrh je, rozhodne až čtení níž.
            $reason = 'idempotency_conflict';
        }
        if ($reason !== null && CompanyContext::run($companyId, fn () => $this->exists($key)) === false) {
            Log::warning('Návrh z hotového bloku diktátu nevznikl.', ['dictation_id' => $dictationId, 'key' => $proposal->key, 'reason' => $reason]);
        }
    }

    /**
     * Návrh ze zápisu `$write`, nebo `null`: zápis z výsledku návrh nemá, nebo ho právě dělá souběžný konec,
     * který návrh založí sám. Výjimku z ADR 0042 drží strop verdiktu: zápis projde jen jako volná akce,
     * cokoli, co má jít přes návrh nebo ven, skončí `above_ceiling` bez zápisu i bez návrhu. Věcně odmítnutý
     * zápis (třeba „už existuje“) dostane návrh ze zápisu taky, ať sám rozhodne.
     */
    private function write(string $companyId, string $userId, string $dictationId, BlockWrite $write): ?BlockProposal
    {
        try {
            $result = $this->actions->run(Actor::assistantFor($companyId, $userId)->under(VerdictCeiling::freeOnly()), $write->action, "dictation:{$dictationId}:write:{$write->key}");
        } catch (IdempotencyKeyConflict) {
            return null;
        }

        // Návrh z výsledku jen u provedeného zápisu nebo věcného odmítnutí akce; nad stropem ani jinak neprovedený zápis návrh nemá.
        $refused = ! $result->ok() && ($result->outcome !== Outcome::Rejected || in_array($result->data['code'] ?? null, [VerdictCeiling::ABOVE_CEILING, VerdictCeiling::OUTSIDE_SCOPE], true));

        return $refused ? null : CompanyContext::run($companyId, fn () => ($write->proposal)($result));
    }

    /**
     * Návrhy ze zápisů bez opakování téhož příkazu nad týmž vstupem: dva řádky se stejnou volnou položkou
     * dají jednu kartu (s klíčem prvního řádku), ne dvě nad jednou položkou.
     *
     * @param  array<BlockProposal>  $proposals
     * @return list<BlockProposal>
     */
    private static function distinct(array $proposals): array
    {
        $distinct = [];
        foreach ($proposals as $proposal) {
            $distinct[CanonicalJson::encode([$proposal->command, $proposal->input])] ??= $proposal;
        }

        return array_values($distinct);
    }

    /**
     * Kdo diktoval, návrhy z bloku, které ještě nevznikly, a zápisy bloku; žádné, když diktát neskončil nebo
     * zbývají otázky. Ve firmě z kontextu.
     *
     * @return array{string, list<BlockProposal>, list<BlockWrite>}
     */
    private function missing(string $dictationId): array
    {
        $dictation = Dictation::query()->findOrFail($dictationId);
        $block = $dictation->block();

        if (! $dictation->finished() || ($dictation->questions ?? []) !== [] || $block->sentenceKind === null) {
            return [$dictation->user_id, [], []];
        }
        $kind = $this->kinds->get($block->sentenceKind);
        $proposals = $kind->proposals($block);
        $writes = $kind instanceof WritesBeforeProposals ? $kind->writes($block) : [];

        return [$dictation->user_id, array_values(array_filter($proposals, fn (BlockProposal $proposal) => ! $this->exists(self::prefix($dictationId).$proposal->key))), $writes];
    }

    /** Je návrh s klíčem `$key` ve firmě z kontextu? */
    private function exists(string $key): bool
    {
        return Proposal::query()->where('idempotency_key', $key)->exists();
    }

    private static function prefix(string $dictationId): string
    {
        return "dictation:{$dictationId}:proposal:";
    }
}
