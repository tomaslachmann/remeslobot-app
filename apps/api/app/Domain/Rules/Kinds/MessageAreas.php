<?php

namespace App\Domain\Rules\Kinds;

/**
 * Oblasti, na které jde omezit dohody vázané na oblast ({@see AreaAgreements}: „nikdy nezahajuj“ a samostatnost; #260,
 * #1446: `appointments`, `money`, `messages`). Oblasti jsou
 * moduly zpráv (`Rooms`), dohody je jen čtou: rozhraní je tady, implementaci (registr oblastí) zaregistruje modul zpráv,
 * takže `Rules` na `Rooms` nezávisí (review #1398 L2).
 */
interface MessageAreas
{
    /** @return list<string> jména oblastí */
    public function names(): array;

    /** O čem jsou zprávy oblasti `$name` („o penězích“), nebo `null`, když oblast není. */
    public function about(string $name): ?string;

    /**
     * O čem je dohoda o samostatnosti v oblasti `$name` (věta dohody a její popis pro model), nebo `null`, když oblast
     * není. Většinou totéž co {@see about()}; oblast, jejíž samostatnost pokrývá užší okruh zpráv, ho řekne sama (#2023).
     */
    public function autonomyAbout(string $name): ?string;

    /**
     * Výčet oblastí `$names` s tím, o čem je dohoda o samostatnosti v nich, pro model: „appointments = věci o termínech, …“.
     *
     * @param  list<string>  $names
     */
    public function described(array $names): string;

    /**
     * O čem je v oblasti `$name` dohoda „zeptej se“ (její věta), nebo `null`, když oblast není. Většinou totéž co
     * {@see autonomyAbout()}; oblast, jejíž věta má jmenovat i zprávy vlastními slovy, to řekne (#1617).
     */
    public function askingAbout(string $name): ?string;

    /**
     * Pouští dohoda, která v oblasti `$name` povolí jednat bez ptaní, i zprávy o ní vlastními slovy? Ne, když je její věta
     * nejmenuje, ač „zeptej se“ ano ({@see askingAbout()}, #1617).
     */
    public function grantsOwnTexts(string $name): bool;

    /**
     * Musí dohodu, která v oblasti `$name` povolí jednat bez ptaní, podepsat zařízení řemeslníka ({@see RequiresSignedConsent},
     * #1617)? Neznámá oblast ano.
     */
    public function autonomySigned(string $name): bool;

    /**
     * Oblasti, jejichž dohody mluví i o zprávě oblasti `$name`: ona sama a širší oblast, do které patří (připomínání
     * nabídek je i o penězích, #56). Od nejužší.
     *
     * @return non-empty-list<string>
     */
    public function covering(string $name): array;
}
