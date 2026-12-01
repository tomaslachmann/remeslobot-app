<?php

namespace App\Domain\Costs;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\Events\CostRecorded;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Support\Database\TransactionLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Čtení nákladů firmy z `CompanyContext::run()` na jednom místě (#504 review L5). RLS pustí čtení
 * všem členům firmy, náklady ale vidí jen vlastník (zakladatel 23. 11. 2026, #505: „Jen vlastník“),
 * proto to hlídá i tady. Výpis a součty nákladů jsou v šuplíku (druh `costs`, {@see CostTotals}, #1543).
 */
final class CostLookup
{
    /**
     * Náklad k fotce `$fileId`, nebo `null`. Jedna fotka je jeden náklad (unikát `costs.file_id`).
     */
    public static function ofFile(Actor $actor, string $fileId): ?string
    {
        if (! CompanyRoles::ownerActs($actor)) {
            throw new LogicException('Náklady čte jen vlastník firmy.');
        }
        $id = DB::table('costs')->where('file_id', $fileId)->value('id');

        return is_string($id) ? $id : null;
    }

    /** Společný zámek pro založení nákladu z fotky a připojení fotky k nákladu z věty. */
    public static function lockFile(ActionContext $context, string $fileId): ?string
    {
        TransactionLock::acquire('cost_file', "{$context->companyId()}:{$fileId}");

        return self::ofFile($context->actor, $fileId);
    }

    /**
     * Náklady z věty bez dokladu, ke kterým může účtenka patřit; zrušený mezi nimi není (#1544). U známé zakázky všechny její, i s jinou částkou.
     * Bez zakázky (režie) nedoložené režijní náklady, náklady se stejnou částkou a měnou a náklady z předchozí
     * zprávy. S `$wide` (zakázku čtení nepoznalo) všechny nedoložené náklady firmy.
     *
     * @return list<array{cost_id: string, description: ?string, job_title: ?string, purchased_on: ?string, total: int, currency: string}>
     */
    public static function unfiled(Actor $actor, ?string $jobId, ?int $total, ?string $currency, ?string $previousInputId = null, bool $wide = false): array
    {
        if (! CompanyRoles::ownerActs($actor)) {
            throw new LogicException('Náklady čte jen vlastník firmy.');
        }
        $query = DB::table('costs')->leftJoin('jobs', 'jobs.id', '=', 'costs.job_id')
            ->where('costs.origin', CostOrigin::Spoken->value)->whereNull('costs.file_id')->whereNull('costs.cancelled_at')
            ->whereNotNull('costs.total')->whereNotNull('costs.currency');
        if ($jobId !== null) {
            $query->where('costs.job_id', $jobId);
        } elseif (! $wide) {
            $previousCosts = $previousInputId === null ? [] : self::fromPreviousInput($actor, $previousInputId, clone $query);
            $query->where(function (Builder $scope) use ($total, $currency, $previousCosts): void {
                $scope->whereNull('costs.job_id')->orWhereIn('costs.id', $previousCosts);
                if ($total !== null && $currency !== null) {
                    $scope->orWhere(fn (Builder $money) => $money->where('costs.total', $total)->where('costs.currency', $currency));
                }
            });
        }

        return array_values($query->orderByDesc('costs.created_at')->orderByDesc('costs.id')->limit(8)
            ->get(['costs.id', 'costs.description', 'jobs.title', 'costs.purchased_on', 'costs.total', 'costs.currency'])
            ->map(static fn (object $row): array => [
                'cost_id' => is_string($row->id) ? $row->id : throw new LogicException('Náklad musí mít ID.'),
                'description' => is_string($row->description) ? $row->description : null,
                'job_title' => is_string($row->title) ? $row->title : null,
                'purchased_on' => is_string($row->purchased_on) ? $row->purchased_on : null,
                'total' => is_int($row->total) ? $row->total : throw new LogicException('Náklad z věty musí mít částku.'),
                'currency' => is_string($row->currency) ? $row->currency : throw new LogicException('Náklad z věty musí mít měnu.'),
            ])->all());
    }

    /** @return list<string> */
    private static function fromPreviousInput(Actor $actor, string $inputId, Builder $query): array
    {
        $recent = array_values(array_filter(
            $query->orderByDesc('costs.created_at')->orderByDesc('costs.id')->limit(8)->pluck('costs.id')->all(),
            is_string(...),
        ));
        $prefix = InvocationKeys::fromMessage('cost', $inputId).':';
        $events = app(EventLog::class)->latestOf(CostRecorded::class, $recent);

        return array_keys(array_filter($events, fn (StoredEvent $event): bool => $event->actorKind === $actor->kind->value
            && $event->actorId === $actor->id && str_starts_with(InvocationKeys::of($event->causationId) ?? '', $prefix)));
    }

    /** Náklad z věty, ke kterému je fotka doložená; `null` u volné fotky i u fotky, která je sama zapsaná účtenka. */
    public static function attachedTo(Actor $actor, string $fileId): ?string
    {
        if (! CompanyRoles::ownerActs($actor)) {
            throw new LogicException('Náklady čte jen vlastník firmy.');
        }
        $id = DB::table('costs')->where('file_id', $fileId)->where('origin', CostOrigin::Spoken->value)->value('id');

        return is_string($id) ? $id : null;
    }

    /** Fotka doložená k nákladu z věty `$costId`; `null` u nákladu bez dokladu i u účtenky zapsané z fotky. */
    public static function receiptOf(Actor $actor, string $costId): ?string
    {
        if (! CompanyRoles::ownerActs($actor)) {
            throw new LogicException('Náklady čte jen vlastník firmy.');
        }
        $file = DB::table('costs')->where('id', $costId)->where('origin', CostOrigin::Spoken->value)->value('file_id');

        return is_string($file) ? $file : null;
    }

    /**
     * Nezrušený náklad z věty: k zrušenému se fotka nedokládá ani podle ní nemění částka (#1544). Jen odpojení doklad
     * ze zrušeného nákladu vezme (`$cancelled`), aby šel doložit k platnému, třeba když byl náklad zapsaný dvakrát.
     *
     * @return array{file_id: ?string, job_id: ?string, total: int, currency: string}
     *
     * @throws ModelNotFoundException
     */
    public static function spoken(Actor $actor, string $costId, bool $lock = false, bool $cancelled = false): array
    {
        if (! CompanyRoles::ownerActs($actor) || ! Str::isUuid($costId)) {
            throw new ModelNotFoundException('Náklad nebyl nalezen.');
        }
        $query = DB::table('costs')->where('id', $costId)->where('origin', CostOrigin::Spoken->value);
        $query = $cancelled ? $query : $query->whereNull('cancelled_at');
        $row = ($lock ? $query->lockForUpdate() : $query)->first(['file_id', 'job_id', 'total', 'currency']);
        if ($row === null || ! is_int($row->total) || ! is_string($row->currency)) {
            throw new ModelNotFoundException('Náklad nebyl nalezen.');
        }

        return ['file_id' => is_string($row->file_id) ? $row->file_id : null, 'job_id' => is_string($row->job_id) ? $row->job_id : null,
            'total' => $row->total, 'currency' => $row->currency];
    }

    /**
     * Údaje nákladu `$costId`, jak jsou zapsané: co Bára řekne o přečtené nebo už dřív zapsané účtence.
     *
     * @return array{supplier: ?string, description: ?string, purchased_on: ?string, total: ?int, currency: ?string, vat_amount: ?int, job_id: ?string, unclear: list<string>}
     */
    public static function details(Actor $actor, string $costId): array
    {
        if (! CompanyRoles::ownerActs($actor)) {
            throw new LogicException('Náklady čte jen vlastník firmy.');
        }
        $row = DB::table('costs')->where('id', $costId)->first(['supplier', 'description', 'purchased_on', 'total', 'currency', 'vat_amount', 'job_id', 'unclear_fields'])
            ?? throw new LogicException('Náklad nebyl nalezen.');
        $string = fn (string $key): ?string => is_string($row->{$key}) ? $row->{$key} : null;
        $int = fn (string $key): ?int => is_int($row->{$key}) ? $row->{$key} : null;

        return [
            'supplier' => $string('supplier'), 'description' => $string('description'), 'purchased_on' => $string('purchased_on'), 'total' => $int('total'),
            'currency' => $string('currency'), 'vat_amount' => $int('vat_amount'), 'job_id' => $string('job_id'),
            'unclear' => array_values(array_filter((array) json_decode(is_string($row->unclear_fields) ? $row->unclear_fields : '[]', true), is_string(...))),
        ];
    }

    /** Je náklad `$costId` zrušený (#1544)? Neznámý náklad zrušený není. */
    public static function cancelled(Actor $actor, string $costId): bool
    {
        if (! CompanyRoles::ownerActs($actor)) {
            throw new LogicException('Náklady čte jen vlastník firmy.');
        }

        return DB::table('costs')->where('id', $costId)->whereNotNull('cancelled_at')->exists();
    }

    /**
     * Náklad `$costId` pod zámkem řádku pro zrušení nebo obnovení (#1544): jestli je zrušený a co o něm nese událost
     * (bez dodavatele, popisu a data, ADR 0040).
     *
     * @return array{cancelled: bool, event: array{origin: string, job_id: ?string, file_id: ?string, total: ?int, currency: ?string}}
     *
     * @throws ModelNotFoundException cizí nebo neexistující náklad
     */
    public static function forCancellation(Actor $actor, string $costId): array
    {
        if (! CompanyRoles::ownerActs($actor) || ! Str::isUuid($costId)) {
            throw new ModelNotFoundException('Náklad nebyl nalezen.');
        }
        $row = DB::table('costs')->where('id', $costId)->lockForUpdate()->first(['origin', 'job_id', 'file_id', 'total', 'currency', 'cancelled_at'])
            ?? throw new ModelNotFoundException('Náklad nebyl nalezen.');
        $string = fn (string $key): ?string => is_string($row->{$key}) ? $row->{$key} : null;

        return ['cancelled' => $row->cancelled_at !== null, 'event' => [
            'origin' => (string) $string('origin'), 'job_id' => $string('job_id'), 'file_id' => $string('file_id'),
            'total' => is_int($row->total) ? $row->total : null, 'currency' => ($currency = $string('currency')) === null ? null : strtolower($currency),
        ]];
    }
}
