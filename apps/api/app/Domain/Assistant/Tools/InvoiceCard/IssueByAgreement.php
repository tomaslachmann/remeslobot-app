<?php

namespace App\Domain\Assistant\Tools\InvoiceCard;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ProposeInvoice\PurchasePricedLines;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Costs\Receipts\Billing\UnbilledPurchases;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Events\DocumentDraftRevised;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Allowances\CustomerInformed;
use App\Domain\Proposals\Commands\IssueInvoice\SendingAgreements;
use App\Domain\Proposals\Commands\ReportsUnseen;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

/**
 * Smí o vystavení faktury z volání `propose_invoice` rozhodnout dohoda „faktury vystavuj sama“, nebo karta počká na
 * řemeslníka (#1617, review #2185 B1–B3)? Vystavení nejde vrátit a bez dohody ho chrání jeho potvrzení v telefonu; s ní
 * proto platí dohromady:
 * - model řekl, že se má vystavit teď ({@see self::ISSUE}); bez toho se jen připravuje;
 * - řekl to řemeslník v tomhle tahu ({@see HisWordsInTurn}) a z týchž slov se ještě nic nevystavilo;
 * - nezbývá nic, na co se ho Bára má zeptat. Upozornění karty dohodu nedrží, Bára ho řekne s výsledkem (zakladatel
 *   23. 12. 2026: „Vystaví sama a upozornění řekne (Doporučeno)“, {@see ReportsUnseen}). Čte se z uloženého
 *   konceptu, ne z toho, co změnilo tohle volání: zopakované volání tak otázku nepřeskočí. Co se od jeho slov
 *   v položkách změnilo, ještě neviděl;
 * - odeslání nezakazuje dohoda „nikdy mu sama nepiš“ ({@see SendingAgreements}) ani vypnutá doba zpráv ({@see CustomerInformed}).
 *
 * Jestli dohoda opravdu platí a je potvrzená, rozhoduje brána, ne tahle třída.
 */
final readonly class IssueByAgreement
{
    public const string PREPARE = 'prepare';

    public const string ISSUE = 'issue';

    /** Proč karta čeká, i když by ji dohoda pustila. TODO(#746): texty pro model bez evalu. */
    public const string HELD = ' Dohodu, že faktury vystavuješ sama, máte, tahle ale čeká na jeho souhlas: %s.';

    public const string NOT_HIS_WORDS = 'v téhle zprávě doslova neřekl, ať ji vystavíš';

    public const string ALREADY_ISSUED = 'z těchhle jeho slov už se zákazníkovi jedna faktura vystavila';

    public const string LINES_CHANGED = 'od jeho poslední zprávy se položky v konceptu změnily nebo z něj zmizely';

    public const string PRICE_UNCLEAR = 'u položky za nákupní cenu z účtenky není jasné, jestli je cena s DPH, nebo bez';

    public const string RECEIPTS_UNDECIDED = 'o nákupech z účtenek zakázky zatím nerozhodl';

    /** Důvod k {@see SendingAgreements::forbids()}. */
    public const string NEVER_WRITES = 'máte dohodu, že tomuhle zákazníkovi sama nepíšeš';

    /** Řemeslník dobu zpráv vypnul, zpráva s fakturou by podle dohody neodešla nikdy ({@see CustomerInformed}). TODO(#746): text pro model bez evalu. */
    public const string WRITING_OFF = 'máte dohodu, že zákazníkům sama nepíšeš, a faktura by tak zákazníkovi neodešla';

    public function __construct(private HisWordsInTurn $words, private SendingAgreements $sending, private EventLog $events) {}

    /**
     * Vstupy nástroje; povinné nejsou, bez nich se faktura jen připraví. TODO(#746): text pro model bez evalu.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function schema(): array
    {
        return [
            'intent' => ['type' => 'string', 'enum' => [self::PREPARE, self::ISSUE], 'description' => 'issue, když řemeslník řekl, ať fakturu vystavíš nebo pošleš, a nic v ní už nechybí; prepare, když ji máš jen připravit, chce ji napřed vidět, nebo k ní budeš ještě něco přidávat či měnit.'],
            'said' => ['type' => ['string', 'null'], 'description' => 'K intent issue jeho věta nebo část věty, ve které říká, ať fakturu vystavíš nebo pošleš, doslova z jeho zprávy; u prepare null.'],
        ];
    }

    /** Má se faktura podle modelu vystavit teď? */
    public static function asked(ToolCall $call): bool
    {
        return ($call->input['intent'] ?? null) === self::ISSUE;
    }

    /**
     * Proč karta konceptu `$documentId` s příkazem `$card` počká na řemeslníka, nebo `null`, když smí rozhodnout dohoda.
     * Volá se jen u {@see self::asked()}.
     */
    public function heldBy(ToolCall $call, ToolRun $run, string $documentId, CommandCall $card): ?string
    {
        $said = $call->input['said'] ?? null;
        $heard = is_string($said) ? $this->words->heard($run, trim($said)) : null;
        if ($heard === null) {
            return self::NOT_HIS_WORDS;
        }

        return CompanyContext::run($run->turn->companyId, function () use ($documentId, $card, $heard): ?string {
            $draft = Document::query()->findOrFail($documentId);

            return match (true) {
                self::issuedSince($draft, $heard['at']) => self::ALREADY_ISSUED,
                $this->linesChangedSince($draft, $heard['at']) => self::LINES_CHANGED,
                PurchasePricedLines::sentence(DraftLines::of($draft)) !== '' => self::PRICE_UNCLEAR,
                $draft->job_id !== null && UnbilledPurchases::undecidedOf($draft->job_id) !== [] => self::RECEIPTS_UNDECIDED,
                // Karta bez kanálu nic neposílá, dohoda o psaní se jí netýká.
                ($card->input['channel'] ?? null) !== null && $this->sending->forbids($draft) => self::NEVER_WRITES,
                ! app(CustomerInformed::class)->inTime($card) => self::WRITING_OFF,
                default => null,
            };
        });
    }

    /** Vystavil se od `$since` jiný doklad téhož druhu téže zakázce, nebo člověku bez zakázky? */
    private static function issuedSince(Document $draft, CarbonImmutable $since): bool
    {
        return Document::query()->where('doc_type', $draft->doc_type)->where('state', Document::ISSUED)
            ->where('job_id', $draft->job_id)->where('person_id', $draft->person_id)->where('issued_at', '>=', $since)->exists();
    }

    /**
     * Změnilo se od `$since` v konceptu cokoli kromě přidané položky? Model posílá celý seznam, takže se může změnit i to,
     * o čem řemeslník nemluvil, třeba cena položky, když má ceník mezitím jinou (review #2185, kolo 2 B1).
     */
    private function linesChangedSince(Document $draft, CarbonImmutable $since): bool
    {
        foreach ($this->events->matching(DocumentDraftRevised::class, aggregateId: $draft->id) as $revised) {
            /** @var list<array{line: int, change: string, fields: list<string>}> $changes */
            $changes = $revised->occurredAt->lessThan($since) ? [] : $revised->payload['changes'] ?? [];
            if (array_any($changes, fn (array $change) => $change['change'] !== 'added')) {
                return true;
            }
        }

        return false;
    }
}
