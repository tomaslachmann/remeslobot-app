<?php

namespace App\Domain\Proposals\Informing;

use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\People\Person;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Authorization\Initiator;
use LogicException;

/**
 * Jediné místo, kde se rozhoduje, jak se řemeslník o výstupu dozví (#2539): zeptá se dohod ({@see Authorization}) na to,
 * o čem výstup je ({@see About}). Volá ho jen založení návrhu; telefon, výpisy i porada čtou uložený výsledek.
 */
final readonly class InformTradesman
{
    public function __construct(private Authorization $authorization, private ActionAreas $areas) {}

    /**
     * Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * @param  string|null  $customerId  zákazník, ke kterému výstup patří
     * @param  bool  $waits  čeká na řemeslníka (karta, otázka): v aplikaci zůstane vždy
     */
    public function of(About $about, ?string $customerId, bool $waits): Inform
    {
        if ($about->always !== null) {
            return Inform::Alert;
        }
        $targets = $customerId === null ? [] : [new Target(Person::ref($customerId), Relation::Subject)];
        $acts = [...$about->acts, ...array_map(fn (?string $type): Act => new Act(Effect::Internal, Initiator::Assistant, $type === null ? null : $this->areaOf($type), [], $targets), $about->areas)];
        $loudest = $waits || $about->waits ? Inform::Quiet : Inform::Log;
        foreach ($acts as $act) {
            $inform = $this->authorization->decide($act)->inform;
            $loudest = $inform->louderThan($loudest) ? $inform : $loudest;
        }

        return $loudest;
    }

    private function areaOf(string $type): string
    {
        return $this->areas->of($type)?->name() ?? throw new LogicException("Akce {$type} oblast nemá.");
    }
}
