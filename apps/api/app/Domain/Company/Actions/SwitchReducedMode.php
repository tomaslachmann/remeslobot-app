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
 * Vstup s důvodem uloží stav před úsporným režimem (zkušební období, nebo předplatné). Důvody platí naráz a režim
 * skončí, až nezbude žádný (#320): `mode_reason` je ten, který se ukazuje (nejnověji přidaný), ostatní drží
 * `held_mode_reasons`. Důvod z útraty ({@see ReducedModeReason::fromSpending()}) jiný důvod nepřepíše ani se vedle
 * něj nedrží, z útraty se pozná znovu kdykoli. Stav před úsporným režimem zůstává ten původní.
 *
 * Přepíná ho jen systém (tvrdý strop #1120, předplatné #316 a #320, smazání účtu #323): žádný nástroj ani endpoint ho
 * nevystavuje. {@see AlwaysConfirm} je nejpřísnější dostupná třída rizika; nástroj nebo endpoint nad
 * přepínačem nevznikne bez rozhodnutí zakladatele, protože výstup by obešel strop nebo platbu.
 *
 * Výstup odebere daný důvod, jen když ho firma má (a když je dán okamžik, s platností od něj). Poslední vrátí
 * uložený stav; po zaplacení místo něj platící firmu, i když úsporný režim drží ještě jiný důvod (#320).
 * `switched` říká, že se změnil stav firmy nebo ukazovaný důvod; jen pak vznikne událost.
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
        return new self($reason, false, $since === null ? null : self::moment($since), to: $to?->value);
    }

    /** @throws Rejection neznámý důvod */
    public function handle(ActionContext $context): array
    {
        $reason = app(ReducedModeReasons::class)->get($this->reason);
        $company = LockedAggregate::find(Company::class, $context->companyId());
        $now = CarbonImmutable::now();
        $before = [$company->mode, $company->mode_reason];
        if (! $this->entering) {
            $this->leaveFrom($company);
        } elseif (app(SubscriptionPayments::class)->allows($reason)) {
            $this->enterWith($company, $reason, $now);
        }
        $switched = $before !== [$company->mode, $company->mode_reason];

        // Důvod přidaný nebo odebraný za ukazovaným se uloží taky, jen o něm není událost.
        if ($company->isDirty()) {
            AggregateVersion::advance($company, $company->version);
            $company->save();
        }
        if ($switched) {
            $context->record(ReducedModeSwitched::class, $company->id, [
                'mode' => $company->mode->value,
                'reason' => $company->mode_reason,
                'version' => $company->version,
            ]);
        }

        return ['switched' => $switched, 'mode' => $company->mode->value, 'reason' => $company->mode_reason, 'version' => $company->version];
    }

    private function enterWith(Company $company, ReducedModeReason $reason, CarbonImmutable $now): void
    {
        // Měsíc ověřený pod zámkem firmy týmž okamžikem, který se uloží jako `mode_reason_at`: vstup za
        // minulý měsíc by návrat začátkem měsíce (`ReducedModeReturnCommand`) nechal být celý další měsíc.
        if ($this->month !== null && (string) $company->timezone->localDate($now)->firstOfMonth() !== $this->month) {
            return;
        }
        $held = $company->held_mode_reasons ?? [];
        if ($company->mode !== CompanyMode::Reduced) {
            $company->previous_mode = $company->mode;
            $company->mode = CompanyMode::Reduced;
        } elseif ($company->mode_reason === $reason->name() || isset($held[$reason->name()]) || $reason->fromSpending()) {
            return;
        } elseif ($company->mode_reason !== null && ! app(ReducedModeReasons::class)->get($company->mode_reason)->fromSpending()) {
            $held[$company->mode_reason] = self::moment($company->mode_reason_at ?? $now);
            $company->held_mode_reasons = $held;
        }
        $company->mode_reason = $reason->name();
        $company->mode_reason_at = $now;
    }

    private function leaveFrom(Company $company): void
    {
        if ($company->mode !== CompanyMode::Reduced) {
            return;
        }
        $held = $company->held_mode_reasons ?? [];
        $since = $company->mode_reason === $this->reason
            ? $company->mode_reason_at
            : (isset($held[$this->reason]) ? CarbonImmutable::parse($held[$this->reason]) : null);
        if ($since === null || ($this->reasonSince !== null && ! $since->equalTo(CarbonImmutable::parse($this->reasonSince)))) {
            return;
        }
        // TODO(#316): výstup z `trial_end` po zaplacení má dostat cílový stav `active` jako výstup z `payment_failed`.
        $before = $company->previous_mode ?? throw new LogicException('Úsporný režim bez uloženého stavu před ním (CHECK companies_mode_reason_check).');
        $after = $this->to === null ? $before : CompanyMode::from($this->to);

        if ($company->mode_reason !== $this->reason) {
            unset($held[$this->reason]);
            $company->previous_mode = $after;
        } elseif ($held !== []) {
            // Ukazovat se začne nejnovější ze zbylých důvodů; okamžiky jsou ve stejném tvaru, řadí se jako text.
            arsort($held);
            $next = array_key_first($held);
            $company->mode_reason = $next;
            $company->mode_reason_at = CarbonImmutable::parse($held[$next]);
            $company->previous_mode = $after;
            unset($held[$next]);
        } else {
            $company->mode = $after;
            $company->mode_reason = null;
            $company->previous_mode = null;
            $company->mode_reason_at = null;
        }
        $company->held_mode_reasons = $held === [] ? null : $held;
    }

    private static function moment(CarbonImmutable $at): string
    {
        return $at->toIso8601ZuluString('microsecond');
    }
}
