<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Check\Kinds;

use App\Domain\Assistant\Tools\ReplyCustomer\Check\ClaimCheck;
use App\Support\Registry\Named;

/**
 * Druh kontroly (#846, CONTEXT: Druh kontroly): čí slova {@see ClaimCheck} posuzuje a co v nich
 * hledá. Každý druh je modul ve vlastní podsložce, registrovaný v {@see CheckKinds}; volání modelu,
 * strict výstup `{unsupported_claims, found}` a jeho čtení jsou společné a podle druhu se nevětví.
 *
 * Jméno druhu je zároveň účel volání v záznamech volání modelu (`model_calls.purpose`): podle něj
 * se kontroly jednoho druhu dohledají, proto se nemění. Data k posouzení skládá ten, kdo kontrolu
 * volá, ve tvaru, o kterém mluví instrukce druhu.
 */
interface CheckKind extends Named
{
    /** Co kontrola hledá a o co se smí opřít; stálý začátek promptu, stejný pro všechny firmy. */
    public function instructions(): string;

    /** Úvodní řádek zprávy, pod kterým jdou data k posouzení: říká, co v nich je. */
    public function heading(): string;
}
