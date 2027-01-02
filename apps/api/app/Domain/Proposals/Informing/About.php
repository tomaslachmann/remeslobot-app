<?php

namespace App\Domain\Proposals\Informing;

use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Rules\Authorization\Act;

/**
 * O čem výstup řemeslníkovi je (#2539). Říká to ten, kdo výstup zakládá, a nic víc: jestli zabzučí telefon, rozhodne při
 * založení {@see InformTradesman} podle dohod. „Bez oblasti“ se říká výslovně, aby se na ni nedalo zapomenout.
 */
final readonly class About
{
    /**
     * @param  list<class-string|null>  $areas  typy akcí, jejichž oblast ({@see ActionAreas::of()}) výstup má; `null` je výstup bez oblasti
     * @param  list<Act>  $acts  úkony, o kterých výstup je
     */
    private function __construct(
        public array $areas = [],
        public array $acts = [],
        public ?AlwaysAlert $always = null,
        /** Čeká na řemeslníka: i když o tom vědět nechce, zůstane v aplikaci. */
        public bool $waits = false,
    ) {}

    /**
     * Věc z oblasti, do které patří akce `$type`, u zákazníka, ke kterému výstup patří.
     *
     * @param  class-string  $type
     */
    public static function areaOf(string $type): self
    {
        return new self([$type]);
    }

    /** Žádná oblast věc nepopisuje: ztiší ji jen dohoda o všem. */
    public static function noArea(): self
    {
        return new self([null]);
    }

    /**
     * Úkony, které Bára udělala nebo chce udělat; dohody rozhodnou o nich samých, i s jejich účinkem a cíli.
     *
     * @param  non-empty-list<Act>  $acts
     */
    public static function acts(array $acts): self
    {
        return new self(acts: $acts);
    }

    /** Karta nebo otázka, na kterou má řemeslník odpovědět. TODO(#2539): dohody ji zatím neřídí, zní vždy nahlas. */
    public static function card(): self
    {
        return self::always(AlwaysAlert::Card);
    }

    /** Jen v aplikaci, ať dohody říkají cokoli: řemeslník to má vidět a dohledat, ale vyrušit ho to nemá. */
    public static function inApp(): self
    {
        return new self(waits: true);
    }

    public static function always(AlwaysAlert $reason): self
    {
        return new self(always: $reason);
    }

    public function waiting(): self
    {
        return new self($this->areas, $this->acts, $this->always, true);
    }

    /** Jeden výstup o obojím: řemeslník se dozví, když má vědět aspoň o jednom. */
    public function and(self $other): self
    {
        return new self([...$this->areas, ...$other->areas], [...$this->acts, ...$other->acts], $this->always ?? $other->always, $this->waits || $other->waits);
    }
}
