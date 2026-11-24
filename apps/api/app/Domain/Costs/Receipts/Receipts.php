<?php

namespace App\Domain\Costs\Receipts;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\CostLookup;
use App\Domain\Files\Files;
use App\Domain\Files\StoredFiles;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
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
 * @phpstan-type ReceiptCost array{supplier: ?string, purchased_on: ?string, total: ?int, currency: ?string, vat_amount: ?int, job_id: ?string, unclear: list<string>, job_title: ?string, open_jobs?: list<array{id: string, title: string}>}
 * @phpstan-type ReceiptRequest array{input_id: string, turn_id: string, previous_input_id: ?string, cost_id: ?string, mode: ?string, amount_choice: ?string}
 * @phpstan-type ReceiptCandidate array{cost_id: string, description: ?string, job_title: ?string, purchased_on: ?string, total: int, currency: string}
 * @phpstan-type ReceiptOutcome array{status: string, cost_id?: string, unclear?: list<string>, cost?: ReceiptCost, job_kept?: bool, candidates?: list<ReceiptCandidate>, comparison?: ReceiptAttachment}
 */
final readonly class Receipts
{
    public const string RECORDED = 'recorded';

    public const string EXISTS = 'exists';

    public const string NOT_A_RECEIPT = 'not_a_receipt';

    public const string UNREADABLE = 'unreadable';

    public const string UNSUPPORTED_IMAGE = 'unsupported_image';

    public const string OWNER_REQUIRED = 'owner_required';

    public const string SCANNING = 'scanning';

    public const string ATTACHED = 'attached';

    public const string ATTACHMENT_EXISTS = 'attachment_exists';

    public const string ATTACHMENT_CONFLICT = 'attachment_conflict';

    public const string COST_CHOICE = 'cost_choice';

    public const string AMOUNT_CHOICE = 'amount_choice';

    public const string NEW_CHOICE = 'new_choice';

    public const string STALE_CHOICE = 'stale_choice';

    /** Víc otevřených zakázek by jen plnilo kontext; nejasnou zakázku se Bára doptá. */
    private const int OPEN_JOBS_LIMIT = 30;

    public function __construct(
        private Files $files,
        private Actions $actions,
        private ReceiptReader $reader,
        private JobLookup $jobs,
        private WorkerSchedule $schedule,
    ) {}

    /**
     * @param  string|null  $jobId  zakázka, kterou řekl řemeslník (ověřená ve firmě); přebije přiřazení modelu
     * @param  ReceiptRequest|null  $request  doložení nebo výslovný nový náklad z rozhovoru
     * @return ReceiptOutcome
     *
     * @throws ModelNotFoundException cizí, neexistující nebo nečistý soubor (404)
     */
    public function read(Actor $actor, string $fileId, ?string $jobId = null, ?array $request = null): array
    {
        $company = $actor->companyId ?? throw new LogicException('Účtenku čte jen firemní aktér.');
        if (! CompanyContext::run($company, fn (): bool => CompanyRoles::ownerActs($actor))) {
            return ['status' => self::OWNER_REQUIRED];
        }
        if (CompanyContext::run($company, fn (): bool => StoredFiles::awaitsScan($fileId))) {
            return ['status' => self::SCANNING];
        }
        $photo = $this->files->image($actor, $fileId);
        $existing = CompanyContext::run($company, fn (): ?string => CostLookup::ofFile($actor, $fileId));
        $costId = $request['cost_id'] ?? null;
        $target = $costId === null ? null : CompanyContext::run($company, fn (): array => CostLookup::spoken($actor, $costId));
        if ($existing !== null) {
            if ($costId === null) {
                return $this->exists($actor, $existing, $jobId);
            }

            return $existing === $costId
                ? ['status' => self::ATTACHMENT_EXISTS, 'cost_id' => $existing, 'cost' => $this->cost($actor, $existing)]
                : ['status' => self::ATTACHMENT_CONFLICT];
        }
        if ($photo === null) {
            return ['status' => self::UNSUPPORTED_IMAGE];
        }
        if ($request !== null && $request['mode'] === 'find') {
            ReceiptAttachment::pauseNew($actor, $fileId, $request['input_id'], $request['turn_id']);

            return $this->choices($actor, $company, $jobId, null, null, null, search: true);
        }

        if ($costId === null && $request !== null
            && ! ReceiptAttachment::allowsNew($actor, $fileId, $request['input_id'], $request['turn_id'], $request['mode'] === 'new')) {
            return ['status' => self::NEW_CHOICE];
        }

        if ($costId !== null && $request !== null) {
            ReceiptAttachment::pauseNew($actor, $fileId, $request['input_id'], $request['turn_id']);
        }

        if ($target !== null && ($target['file_id'] !== null || ($jobId !== null && $target['job_id'] !== $jobId))) {
            return ['status' => self::ATTACHMENT_CONFLICT];
        }
        if ($costId !== null && $target !== null && $request !== null) {
            $pending = ReceiptAttachment::pending($actor, $fileId, $costId);
            if ($pending !== null && $pending->total === $target['total'] && $pending->currency === $target['currency']) {
                if ($request['amount_choice'] !== null && $pending->confirmedBy($request['input_id'], $request['turn_id'])) {
                    return $this->attach($actor, $pending->action($fileId, $costId, $request['amount_choice'] === 'receipt'));
                }

                return ['status' => self::AMOUNT_CHOICE, 'cost_id' => $costId, 'comparison' => $pending];
            }
            // Chybějící nebo zastaralý podklad se obnoví čtením. Předaná volba sama rozdíl nikdy nepřepíše.
        }

        $context = CompanyContext::run($company, fn (): array => $this->context($actor->id ?? ''));
        $reading = CompanyContext::actingFor($company, fn (): ?ReceiptReading => $this->reader->read($photo, $context));
        if ($reading === null) {
            return ['status' => self::UNREADABLE];
        }
        if (! $reading->isReceipt) {
            return ['status' => self::NOT_A_RECEIPT];
        }
        if ($costId !== null && $target !== null && $request !== null) {
            if ($reading->total === null || $reading->currency === null) {
                return ['status' => self::UNREADABLE];
            }
            if ($reading->total !== $target['total'] || $reading->currency !== $target['currency']) {
                $pending = new ReceiptAttachment($request['input_id'], $request['turn_id'], $target['total'], $target['currency'], $reading->total, $reading->currency);
                $pending->remember($actor, $fileId, $costId);

                return ['status' => self::AMOUNT_CHOICE, 'cost_id' => $costId, 'comparison' => $pending];
            }

            return $this->attach($actor, new AttachCostReceipt($costId, $fileId, $reading->total, $reading->currency));
        }
        if ($request !== null && $request['mode'] !== 'new') {
            // U nejasné zakázky nabídni jen peněžní shody, jsou-li z fotky jisté.
            $foundJob = $jobId ?? $reading->jobId;
            $choices = $this->choices(
                $actor, $company, $foundJob, $foundJob === null ? $reading->total : null,
                $foundJob === null ? $reading->currency : null, $request['previous_input_id'],
            );
            if (($choices['candidates'] ?? []) !== []) {
                ReceiptAttachment::pauseNew($actor, $fileId, $request['input_id'], $request['turn_id']);

                return $choices;
            }
        }

        return $this->record($actor, $fileId, $reading, $jobId);
    }

    /** @return ReceiptOutcome */
    private function choices(Actor $actor, string $company, ?string $jobId, ?int $total, ?string $currency, ?string $previousInputId, bool $search = false): array
    {
        $candidates = CompanyContext::run($company, fn (): array => CostLookup::unfiled($actor, $jobId, $total, $currency, $previousInputId, $search));

        return ['status' => self::COST_CHOICE, 'candidates' => $candidates];
    }

    /** @return ReceiptOutcome */
    private function attach(Actor $actor, AttachCostReceipt $attachment): array
    {
        $result = $this->actions->run($actor, $attachment);
        if (! $result->ok()) {
            return ['status' => ($result->data['code'] ?? null) === 'amount_changed' ? self::STALE_CHOICE : self::ATTACHMENT_CONFLICT];
        }

        return [
            'status' => ($result->data['already_attached'] ?? false) === true ? self::ATTACHMENT_EXISTS : self::ATTACHED,
            'cost_id' => $attachment->costId, 'cost' => $this->cost($actor, $attachment->costId),
        ];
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

        return ['status' => self::RECORDED, 'cost_id' => $id, 'unclear' => $reading->unclear, 'cost' => $this->cost($actor, $id)];
    }

    /**
     * Účtenka už zapsaná je. Zakázku od řemeslníka (`$jobId`) tu nezapíše: nejasnou doplní `clarify_cost`,
     * jistou na jinou přeřadit zatím nejde. `job_kept` řekne Báře, že se zakázka nezměnila; když řemeslník řekl
     * tutéž zakázku, která na nákladu už je, nic se nemění a výsledek o tom nemluví.
     *
     * TODO(#1462): přeřazení jistě přečtené zakázky na jinou.
     *
     * @return ReceiptOutcome
     */
    private function exists(Actor $actor, string $costId, ?string $jobId): array
    {
        $cost = $this->cost($actor, $costId);

        return ['status' => self::EXISTS, 'cost_id' => $costId, 'cost' => $cost, ...($jobId === null || $jobId === $cost['job_id'] ? [] : ['job_kept' => true])];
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
            // Nejasnou zakázku Bára nabídne z otevřených zakázek a vybranou pošle `clarify_cost` jako job_id (#504 B2).
            $offer = in_array('job', $cost['unclear'], true)
                ? array_map(fn (Job $job): array => ['id' => $job->id, 'title' => $job->title], $this->jobs->open(self::OPEN_JOBS_LIMIT))
                : [];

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
            'open_jobs' => array_map(fn (Job $job): array => ['id' => $job->id, 'title' => $job->title, 'place' => $job->job_site_address], $this->jobs->open(self::OPEN_JOBS_LIMIT)),
            'today_schedule' => array_map(
                fn (array $part): array => array_diff_key($part, ['customer' => true]),
                ScheduleSlots::forModel($this->schedule->between($userId, $company->dayOf($now), $company->timezone)),
            ),
        ];
    }
}
