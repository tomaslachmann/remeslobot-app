<?php

namespace App\Domain\Actions;

use RuntimeException;

/**
 * Akce příkaz odmítla podle stavu nebo vstupu (neplatný identifikátor, identifikátor jiného
 * člověka…). `Actions::run` vrátí výsledek {@see Outcome::Rejected}: v datech strojově čitelný
 * `code` a data pro navazující krok, v `reason` text pro člověka. Nic se nezapíše kromě
 * záznamu příkazu. Na rozdíl od konfliktu verze nepomůže příkaz poslat s aktuální verzí.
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
    ) {
        parent::__construct($reason);
    }
}
