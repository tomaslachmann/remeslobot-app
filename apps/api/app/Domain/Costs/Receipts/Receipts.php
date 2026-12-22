<?php

namespace App\Domain\Costs\Receipts;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Ai\Image;
use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Domain\Costs\CostLookup;
use App\Domain\Costs\Receipts\Attachment\PendingReceipt;
use App\Domain\Costs\Receipts\Attachment\ReceiptAttachment;
use App\Domain\Costs\Receipts\Attachment\ReceiptAttachmentFlow;
use App\Domain\Costs\Receipts\Attachment\ReceiptRequest;
use App\Domain\Files\Files;
use App\Domain\Files\StoredFiles;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

/**
 * Účtenka z fotky (#504): přečte ji model ({@see ReceiptReader}), kód údaje ověří
 * ({@see ReceiptReading}) a zapíše je jako náklad akcí ({@see ReceiptReading::toCost()}). Výsledek
 * říká, na co se Bára má doptat (`unclear`); samotnou otázku položí tah, tady nic nepíše.
 *
 * Náklady vidí jen vlastník (zakladatel 23. 11. 2026, #505): kdo jím není, model ani nezavolá.
 * Fotku, ke které už náklad je, model znovu nečte.
 *
 * Fotku z rozhovoru sem předá nástroj tahu `read_receipt`. Fotka čerstvě z rozhovoru může být ještě
 * v kontrole virů: čtení ji do té doby nevydá, výsledek pak řekne „ještě se kontroluje“ ({@see self::SCANNING}).
 * Na nejasné údaje se Bára doptá a náklad upřesní nástrojem `clarify_cost`.
 *
 * @phpstan-type ReceiptCost array{supplier: ?string, description: ?string, purchased_on: ?string, total: ?int, currency: ?string, vat_amount: ?int, job_id: ?string, unclear: list<string>, job_title: ?string, open_jobs?: list<array{id: string, title: string, customer_name: ?string}>}
 * @phpstan-type ReceiptCandidate array{cost_id: string, description: ?string, job_title: ?string, purchased_on: ?string, total: int, currency: string, detached: bool}
 * @phpstan-type ReceiptSummary array{supplier: ?string, purchased_on: ?string, total: ?int, currency: ?string}
 * @phpstan-type ReceiptOutcome array{status: string, cost_id?: string, unclear?: list<string>, cost?: ReceiptCost, job_kept?: bool, standalone?: bool, candidates?: list<ReceiptCandidate>, receipt?: ReceiptSummary, comparison?: ReceiptAttachment, previous?: array{total: int, currency: string}, amount_restored?: bool, cancelled?: bool, invocation_id?: string}
 */
final readonly class Receipts
{
    public const string RECORDED = 'recorded';

    public const string EXISTS = 'exists';

    public const string NOT_A_RECEIPT = 'not_a_receipt';

    public const string OWN_DOCUMENT = 'own_document';

    public const string UNREADABLE = 'unreadable';

    public const string UNSUPPORTED_IMAGE = 'unsupported_image';

    public const string OWNER_REQUIRED = 'owner_required';

    public const string SCANNING = 'scanning';

    public const string ATTACHED = 'attached';

    public const string ATTACHMENT_EXISTS = 'attachment_exists';

    public const string ATTACHMENT_CONFLICT = 'attachment_conflict';

    public const string ATTACHMENT_REJECTED = 'attachment_rejected';

    /** Volná fotka má nedoložené kandidáty a žádný z nich není jistý: nic se nezapsalo, rozhodne Bára nebo řemeslník. */
    public const string COST_CHOICE = 'cost_choice';

    /** Fotka je doklad u nákladu z věty a Bára ji posílá k jinému nebo ji chce zapsat jako novou: nejdřív ji musí odpojit. */
    public const string ATTACHED_ELSEWHERE = 'attached_elsewhere';

    public const string AMOUNT_CORRECTED = 'amount_corrected';

    public const string AMOUNT_ALREADY_CORRECTED = 'amount_already_corrected';

    public const string RECEIPT_CORRECTION_UNAVAILABLE = 'receipt_correction_unavailable';

    /** Oprava částky v téže zprávě jako doložení: pokyn musí přijít zvlášť, až řemeslník obě částky uvidí. */
    public const string INSTRUCTION_REQUIRED = 'instruction_required';

    public const string STALE_CHOICE = 'stale_choice';

    public const string DETACHED = 'detached';

    /** Náklad k fotce je zrušený (#1544): nic se nezapíše, nepřečte ani nezmění; jde jen odpojit doklad z věty nebo náklad obnovit. */
    public const string COST_CANCELLED = 'cost_cancelled';

    /** Odpojení nebo oprava částky u fotky, která u žádného nákladu z věty není. */
    public const string NOT_ATTACHED = 'not_attached';

    public function __construct(
        private Files $files,
        private Actions $actions,
        private ReceiptReader $reader,
        private OpenJobOffer $offer,
        private WorkerSchedule $schedule,
        private ReceiptAttachmentFlow $attachment,
    ) {}

    /**
     * Jedno volání nad fotkou: podle stavu v databázi ji zapíše, doloží, opraví podle ní částku, odpojí ji, nebo
     * jen vrátí, jak na tom je a co jde dál. Opakované volání nic nezdvojí a fotku podruhé nečte.
     *
     * @param  string|null  $jobId  zakázka, kterou řekl řemeslník (ověřená ve firmě); přebije přiřazení modelu
     * @return ReceiptOutcome
     *
     * @throws ModelNotFoundException cizí, neexistující nebo nečistý soubor či cizí náklad (404)
     */
    public function read(Actor $actor, string $fileId, ReceiptRequest $request, ?string $jobId = null): array
    {
        $company = $actor->companyId ?? throw new LogicException('Účtenku čte jen firemní aktér.');
        if (! CompanyContext::run($company, fn (): bool => CompanyRoles::ownerActs($actor))) {
            return ['status' => self::OWNER_REQUIRED];
        }
        if (CompanyContext::run($company, fn (): bool => StoredFiles::awaitsScan($fileId))) {
            return ['status' => self::SCANNING];
        }
        $photo = $this->files->image($actor, $fileId);
        // Formát, který model neumí (HEIC), se po kontrole virů převádí na JPEG (#1961): do té doby se ještě zpracovává.
        if ($photo === null && CompanyContext::run($company, fn (): bool => StoredFiles::awaitsConversion($fileId))) {
            return ['status' => self::SCANNING];
        }
        $linked = CompanyContext::run($company, fn (): ?string => CostLookup::ofFile($actor, $fileId));
        if ($linked !== null) {
            // Zrušený náklad (#1544): jeho doklad z věty jde jen odpojit (a doložit k platnému nákladu), jinak se nic nemění.
            if (! CompanyContext::run($company, fn (): bool => CostLookup::cancelled($actor, $linked))) {
                return $this->linked($actor, $company, $fileId, $linked, $request, $jobId);
            }
            $spoken = CompanyContext::run($company, fn (): ?string => CostLookup::attachedTo($actor, $fileId)) !== null;

            // `cost_id` při odpojení od zrušeného nákladu nic neurčuje (model tam dává platnou duplicitu, kam fotka patří):
            // odpojí se od nákladu, u kterého je, a doložit jde až dalším voláním.
            return $spoken && $request->mode === ReceiptRequest::DETACH
                ? [...$this->linked($actor, $company, $fileId, $linked, new ReceiptRequest($request->inputId, $request->previousInputId, mode: $request->mode), $jobId), 'cancelled' => true]
                : ['status' => self::COST_CANCELLED, 'cost_id' => $linked, 'cost' => $this->cost($actor, $linked), ...($spoken ? [] : ['standalone' => true])];
        }
        if ($photo === null) {
            return ['status' => self::UNSUPPORTED_IMAGE];
        }
        if (in_array($request->mode, [ReceiptRequest::DETACH, ReceiptRequest::RECEIPT_AMOUNT], true)) {
            return ['status' => self::NOT_ATTACHED];
        }
        $pending = new PendingReceipt($actor, $fileId);
        $read = fn (): ?ReceiptReading => $this->reading($actor, $company, $photo, $pending);
        if ($request->costId !== null) {
            $attached = $this->attachment->attach($actor, $company, $fileId, $jobId, $request, $request->costId, $read);

            return $attached['status'] === self::NOT_A_RECEIPT && $read()?->ownDocument === true ? ['status' => self::OWN_DOCUMENT] : $this->withCost($actor, $attached);
        }
        $reading = $read();
        if ($reading === null) {
            return ['status' => self::UNREADABLE];
        }
        if (! $reading->isReceipt) {
            return ['status' => $reading->ownDocument ? self::OWN_DOCUMENT : self::NOT_A_RECEIPT];
        }

        $candidates = $this->attachment->candidates($actor, $company, $fileId, $jobId, $reading, $request);
        $ids = array_column($candidates, 'cost_id');
        // Novou účtenku vedle nedoloženého nákladu zapíše, až když o něm Bára ví; doložení bez nákladu nový zápis není.
        if ($request->mode === ReceiptRequest::NEW ? $pending->sawAll($ids) : ($candidates === [] && ! $request->attaches())) {
            return $this->record($actor, $fileId, $reading, $jobId);
        }
        $target = $this->attachment->target($candidates, $reading, $request, $pending);
        if ($target !== null) {
            return $this->withCost($actor, $this->attachment->attach($actor, $company, $fileId, $jobId, $request, $target, fn (): ReceiptReading => $reading));
        }
        $pending->rememberOffered($ids);

        return ['status' => self::COST_CHOICE, 'candidates' => $candidates, 'receipt' => [
            'supplier' => $reading->supplier, 'purchased_on' => $reading->purchasedOn, 'total' => $reading->total, 'currency' => $reading->currency,
        ]];
    }

    /**
     * Fotka, ke které náklad už je: buď je sama zapsaná účtenka (#504), nebo doklad u nákladu z věty.
     *
     * @return ReceiptOutcome
     */
    private function linked(Actor $actor, string $company, string $fileId, string $costId, ReceiptRequest $request, ?string $jobId): array
    {
        $other = $request->costId !== null && $request->costId !== $costId;
        $changes = $request->attaches() || in_array($request->mode, [ReceiptRequest::DETACH, ReceiptRequest::RECEIPT_AMOUNT], true);
        if (CompanyContext::run($company, fn (): ?string => CostLookup::attachedTo($actor, $fileId)) === null) {
            return [...$this->exists($actor, $costId, $jobId), ...($other || $changes ? ['standalone' => true] : [])];
        }

        return $this->withCost($actor, match (true) {
            $other, $request->mode === ReceiptRequest::NEW => $this->attachment->attached($actor, $company, $fileId, $costId, self::ATTACHED_ELSEWHERE),
            $request->mode === ReceiptRequest::DETACH => $this->attachment->detach($actor, $company, $fileId, $costId, $jobId, $request, new PendingReceipt($actor, $fileId)),
            $request->mode === ReceiptRequest::RECEIPT_AMOUNT => $this->attachment->correct($actor, $company, $fileId, $costId, $jobId, $request),
            default => $this->attachment->attached($actor, $company, $fileId, $costId),
        });
    }

    /** Přečtení fotky modelem; platí se jednou, další volání berou uložené čtení. */
    private function reading(Actor $actor, string $company, Image $photo, PendingReceipt $pending): ?ReceiptReading
    {
        $reading = $pending->reading() ?? CompanyContext::actingFor($company, fn (): ?ReceiptReading => $this->reader->read(
            $photo, CompanyContext::run($company, fn (): array => $this->context($actor->id ?? '')),
        ));
        if ($reading === null) {
            return null;
        }
        $pending->rememberReading($reading);

        return $reading->forCompany(CompanyContext::run($company, fn (): ?string => Company::current()->ico));
    }

    /**
     * @param  ReceiptOutcome  $result
     * @return ReceiptOutcome
     */
    private function withCost(Actor $actor, array $result): array
    {
        return isset($result['cost_id']) ? [...$result, 'cost' => $this->cost($actor, $result['cost_id'])] : $result;
    }

    /** @return ReceiptOutcome */
    private function record(Actor $actor, string $fileId, ReceiptReading $reading, ?string $jobId): array
    {
        $reading = $jobId === null ? $reading : $reading->forJob($jobId);
        $result = $this->actions->run($actor, $reading->toCost($fileId), "receipt:{$fileId}");
        $id = $result->data['cost_id'] ?? null;
        $code = $result->data['code'] ?? $result->outcome->value;
        if (! is_string($id) || (! $result->ok() && $code !== 'cost_exists')) {
            throw new LogicException('Náklad z účtenky nejde zapsat ('.(is_string($code) ? $code : '?').').');
        }
        if (! $result->ok()) {
            // Souběžné přečtení téže fotky: náklad už zapsal druhý běh (`cost_exists` nese jeho ID).
            return $this->exists($actor, $id, $jobId);
        }

        return ['status' => self::RECORDED, 'cost_id' => $id, 'unclear' => $reading->unclear, 'cost' => $this->cost($actor, $id), ...self::invocation($result)];
    }

    /**
     * Účtenka už zapsaná je. Zakázku od řemeslníka (`$jobId`) tu nezapíše, zaslání staré fotky zůstává čtením:
     * nejasnou zakázku doplní a jistou přeřadí `clarify_cost` (#1462). `job_kept` řekne Báře, že se zakázka nezměnila;
     * když řemeslník řekl tutéž zakázku, která na nákladu už je, nic se nemění a výsledek o tom nemluví.
     *
     * @return ReceiptOutcome
     */
    private function exists(Actor $actor, string $costId, ?string $jobId): array
    {
        $cost = $this->cost($actor, $costId);

        return ['status' => self::EXISTS, 'cost_id' => $costId, 'cost' => $cost, ...($jobId === null || $jobId === $cost['job_id'] ? [] : ['job_kept' => true])];
    }

    /** @return array{invocation_id?: string} záznam příkazu, který volání provedlo, pro krok v deníku (#1546) */
    public static function invocation(Result $result): array
    {
        return $result->invocationId === null ? [] : ['invocation_id' => $result->invocationId];
    }

    /**
     * Zapsané údaje nákladu a název jeho zakázky, aby Bára řekla, kam účtenku přiřadila (i po upřesnění).
     *
     * @return ReceiptCost
     */
    public function cost(Actor $actor, string $costId): array
    {
        $company = $actor->companyId ?? throw new LogicException('Náklad čte jen firemní aktér.');

        return CompanyContext::run($company, function () use ($actor, $costId): array {
            $cost = CostLookup::details($actor, $costId);
            $title = $cost['job_id'] === null ? null : Job::query()->whereKey($cost['job_id'])->value('title');
            // Nejasnou zakázku Bára nabídne z otevřených zakázek (i se jménem zákazníka) a vybranou pošle `clarify_cost` jako job_id (#504 B2, #1676).
            $offer = in_array('job', $cost['unclear'], true) ? $this->offer->named() : [];

            return [...$cost, 'job_title' => is_string($title) ? $title : null, ...($offer === [] ? [] : ['open_jobs' => $offer])];
        });
    }

    /**
     * Co model potřebuje k přiřazení zakázky, ve firmě z kontextu: dnešek a čas firmy, otevřené
     * zakázky (název a místo) a dnešní termíny řemeslníka. Jméno zákazníka k přiřazení netřeba,
     * proto ho termíny nenesou (minimalizace údajů, review #1416 L4).
     *
     * @return array{today: string, now: string, open_jobs: list<array{id: string, title: string, place: ?string}>, today_schedule: list<array<string, mixed>>}
     */
    private function context(string $userId): array
    {
        $company = Company::current();
        $now = now();

        return [
            'today' => (string) $company->today(),
            'now' => $now->setTimezone($company->timezone->name)->format(DATE_ATOM),
            'open_jobs' => $this->offer->placed(),
            'today_schedule' => array_map(
                fn (array $part): array => array_diff_key($part, ['customer' => true]),
                ScheduleSlots::forModel($this->schedule->between($userId, $company->dayOf($now), $company->timezone)),
            ),
        ];
    }
}
