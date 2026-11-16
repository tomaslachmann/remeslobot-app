<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\Events\ReducedModeSwitched;
use App\Domain\Company\ReducedMode\ReducedModeReason;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use Carbon\CarbonImmutable;

/**
 * Jediný přepínač úsporného režimu firmy (CONTEXT: Úsporný režim, #1118), vstup i výstup.
 *
 * Vstup s důvodem uloží stav před úsporným režimem (zkušební období, nebo předplatné). Firma, která
 * v něm už je, dostane nový důvod; důvod z útraty ({@see ReducedModeReason::fromSpending()}) ale
 * jiný důvod nepřepíše, jinak by se firma po konci zkušebního období začátkem měsíce sama vrátila.
 * Stav před ním zůstává ten původní.
 *
 * Přepíná ho systém (tvrdý strop #1120, předplatné #316 a #320); parťák ho za uživatele jen navrhne
 * a strana zákazníka ho nepřepne nikdy ({@see AlwaysConfirm}).
 *
 * Výstup vrátí uložený stav, jen když firma je v úsporném režimu s daným důvodem (a když je dán
 * okamžik, s důvodem platným od něj): mezitím změněný důvod výstup nechá být. Akce bez změny nic
 * nezapíše a vrátí `switched: false`.
 */
final readonly class SwitchReducedMode implements Action, AlwaysConfirm, ConcernsNoCustomer
{
    private function __construct(
        public string $reason,
        public bool $entering,
        public ?string $reasonSince = null,
    ) {}

    public static function enter(string $reason): self
    {
        return new self($reason, true);
    }

    /** @param  CarbonImmutable|null  $since  od kdy důvod platí (`companies.mode_reason_at`); `null` = kdykoli */
    public static function leave(string $reason, ?CarbonImmutable $since = null): self
    {
        return new self($reason, false, $since?->toIso8601ZuluString('microsecond'));
    }

    /** @throws Rejection neznámý důvod */
    public function handle(ActionContext $context): array
    {
        $reason = app(ReducedModeReasons::class)->get($this->reason);
        $company = LockedAggregate::find(Company::class, $context->companyId());
        $switched = $this->entering ? $this->enterWith($company, $reason) : $this->leaveFrom($company);

        if ($switched) {
            $company->version++;
            $company->save();
            $context->record(ReducedModeSwitched::class, $company->id, [
                'mode' => $company->mode->value,
                'reason' => $company->mode_reason,
                'version' => $company->version,
            ]);
        }

        return ['switched' => $switched, 'mode' => $company->mode->value, 'reason' => $company->mode_reason, 'version' => $company->version];
    }

    private function enterWith(Company $company, ReducedModeReason $reason): bool
    {
        if ($company->mode !== CompanyMode::Reduced) {
            $company->previous_mode = $company->mode;
            $company->mode = CompanyMode::Reduced;
        } elseif ($company->mode_reason === $reason->name() || $reason->fromSpending()) {
            return false;
        }
        $company->mode_reason = $reason->name();
        $company->mode_reason_at = CarbonImmutable::now();

        return true;
    }

    private function leaveFrom(Company $company): bool
    {
        $since = $this->reasonSince === null ? null : CarbonImmutable::parse($this->reasonSince);
        if ($company->mode !== CompanyMode::Reduced || $company->mode_reason !== $this->reason
            || ($since !== null && $company->mode_reason_at?->equalTo($since) !== true)) {
            return false;
        }
        $company->mode = $company->previous_mode ?? CompanyMode::Active;
        $company->mode_reason = null;
        $company->previous_mode = null;
        $company->mode_reason_at = null;

        return true;
    }
}
