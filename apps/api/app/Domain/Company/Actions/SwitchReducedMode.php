<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\Events\ReducedModeSwitched;
use App\Domain\Company\ReducedMode\ReducedModeReason;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\Subscriptions\Payments\SubscriptionPayments;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Jediný přepínač úsporného režimu firmy (CONTEXT: Úsporný režim, #1118), vstup i výstup.
 *
 * Vypnuté platby brání jen vstupu z důvodů předplatného. Výslovný výstup z dřívějšího
 * úsporného režimu musí fungovat i po vypnutí plateb.
 *
 * Vstup s důvodem uloží stav před úsporným režimem (zkušební období, nebo předplatné). Firma, která
 * v něm už je, dostane nový důvod; důvod z útraty ({@see ReducedModeReason::fromSpending()}) ale
 * jiný důvod nepřepíše, jinak by se firma po konci zkušebního období začátkem měsíce sama vrátila.
 * Stav před ním zůstává ten původní.
 *
 * Přepíná ho jen systém (tvrdý strop #1120, předplatné #316 a #320): žádný nástroj ani endpoint ho
 * nevystavuje. {@see AlwaysConfirm} je nejpřísnější dostupná třída rizika; nástroj nebo endpoint nad
 * přepínačem nevznikne bez rozhodnutí zakladatele, protože výstup by obešel strop nebo platbu.
 *
 * Výstup vrátí uložený stav (po zaplacení místo něj rovnou platící firmu, #320), jen když firma je v úsporném režimu s daným důvodem (a když je dán
 * okamžik, s důvodem platným od něj): mezitím změněný důvod výstup nechá být. Akce bez změny nic
 * nezapíše a vrátí `switched: false`.
 */
final readonly class SwitchReducedMode implements Action, AlwaysConfirm, ConcernsNoCustomer
{
    private function __construct(
        public string $reason,
        public bool $entering,
        public ?string $reasonSince = null,
        public ?string $month = null,
        public ?string $to = null,
    ) {}

    /**
     * @param  LocalDate|null  $month  první den měsíce firmy, za který důvod platí (tvrdý strop za útratu
     *                                 toho měsíce, #1120): v jiném měsíci firmy vstup nic nezmění; `null` = kdykoli
     */
    public static function enter(string $reason, ?LocalDate $month = null): self
    {
        return new self($reason, true, month: $month === null ? null : (string) $month);
    }

    /**
     * @param  CarbonImmutable|null  $since  od kdy důvod platí (`companies.mode_reason_at`); `null` = kdykoli
     * @param  CompanyMode|null  $to  stav po výstupu; `null` = uložený stav před úsporným režimem
     */
    public static function leave(string $reason, ?CarbonImmutable $since = null, ?CompanyMode $to = null): self
    {
        return new self($reason, false, $since?->toIso8601ZuluString('microsecond'), to: $to?->value);
    }

    /** @throws Rejection neznámý důvod */
    public function handle(ActionContext $context): array
    {
        $reason = app(ReducedModeReasons::class)->get($this->reason);
        $company = LockedAggregate::find(Company::class, $context->companyId());
        $now = CarbonImmutable::now();
        $switched = $this->entering
            ? app(SubscriptionPayments::class)->allows($reason) && $this->enterWith($company, $reason, $now)
            : $this->leaveFrom($company);

        if ($switched) {
            AggregateVersion::advance($company, $company->version);
            $company->save();
            $context->record(ReducedModeSwitched::class, $company->id, [
                'mode' => $company->mode->value,
                'reason' => $company->mode_reason,
                'version' => $company->version,
            ]);
        }

        return ['switched' => $switched, 'mode' => $company->mode->value, 'reason' => $company->mode_reason, 'version' => $company->version];
    }

    private function enterWith(Company $company, ReducedModeReason $reason, CarbonImmutable $now): bool
    {
        // Měsíc ověřený pod zámkem firmy týmž okamžikem, který se uloží jako `mode_reason_at`: vstup za
        // minulý měsíc by návrat začátkem měsíce (`ReducedModeReturnCommand`) nechal být celý další měsíc.
        if ($this->month !== null && (string) $company->timezone->localDate($now)->firstOfMonth() !== $this->month) {
            return false;
        }
        if ($company->mode !== CompanyMode::Reduced) {
            $company->previous_mode = $company->mode;
            $company->mode = CompanyMode::Reduced;
        } elseif ($company->mode_reason === $reason->name() || $reason->fromSpending()) {
            return false;
        }
        $company->mode_reason = $reason->name();
        $company->mode_reason_at = $now;

        return true;
    }

    private function leaveFrom(Company $company): bool
    {
        $since = $this->reasonSince === null ? null : CarbonImmutable::parse($this->reasonSince);
        if ($company->mode !== CompanyMode::Reduced || $company->mode_reason !== $this->reason
            || ($since !== null && $company->mode_reason_at?->equalTo($since) !== true)) {
            return false;
        }
        // TODO(#316): výstup z `trial_end` po zaplacení má dostat cílový stav `active` jako výstup z `payment_failed`.
        $before = $company->previous_mode ?? throw new LogicException('Úsporný režim bez uloženého stavu před ním (CHECK companies_mode_reason_check).');
        $company->mode = $this->to === null ? $before : CompanyMode::from($this->to);
        $company->mode_reason = null;
        $company->previous_mode = null;
        $company->mode_reason_at = null;

        return true;
    }
}
