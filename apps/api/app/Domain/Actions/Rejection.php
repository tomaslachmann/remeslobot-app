<?php

namespace App\Domain\Actions;

use RuntimeException;

/**
 * Akce příkaz odmítla podle stavu nebo vstupu (neplatný identifikátor, identifikátor jiného
 * člověka…). `Actions::run` vrátí výsledek {@see Outcome::Rejected}: v datech strojově čitelný
 * `code` a data pro navazující krok, v `reason` text pro člověka. Nic se nezapíše kromě
 * záznamu příkazu. Na rozdíl od konfliktu verze nepomůže příkaz poslat s aktuální verzí.
 *
 * Text v `reason` ukazuje mobil řemeslníkovi, proto mu tyká, kde ho oslovuje (vize v4: „vyká
 * zákazníkům, tyká Frantovi“, #364); text, který může dostat i zákazník, je neosobní.
 * Po „vykej mi“ (#1646) vyká jen parťák: systémové texty tykají dál a oslovení člena je nemění
 * (rozhodnutí orchestrátora 25. 11. 2026).
 *
 * Má-li odmítnutí v `reason` pokyn pro model (nástroj ho čte, aby věděl, co říct), dá vedle něj i `$personReason`:
 * to je věta, kterou místo `reason` dostane aplikace ({@see forPerson()}).
 */
class Rejection extends RuntimeException
{
    /**
     * @param  string  $reasonCode  stálý kód důvodu (`identifier_taken`)
     * @param  array<string, mixed>  $data  bez osobních údajů navíc: zapíše se k záznamu příkazu; klíč `code` v nich kód důvodu nepřepíše
     */
    public function __construct(
        public readonly string $reasonCode,
        string $reason,
        public readonly array $data = [],
        private readonly ?string $personReason = null,
    ) {
        parent::__construct($reason);
    }

    /** Text pro člověka: co jde v odpovědi API do aplikace. */
    public function forPerson(): string
    {
        return $this->personReason ?? $this->getMessage();
    }
}
