<?php

namespace App\Domain\Company\BankAccounts;

/**
 * Je v textu číslo bankovního účtu? Pojistka paměti a dohod Báry (#1557): účty jsou údaje firmy a paměť ani dohoda by
 * je neměla zdvojit a nechat zastarat. Hledá jen strukturovaný identifikátor (CLAUDE.md, ADR 0041), větu nečte.
 *
 * Pojistka je měkká (orchestrátor 26. 11. 2026, review #1654 S3): kód banky se proti číselníku ČNB neověřuje, takže
 * za účet se bere jen české číslo s předčíslím, nebo s aspoň {@see self::MIN_DIGITS} platnými číslicemi, jemuž sedí
 * kontrolní součet ({@see CzechAccountNumber}), a platný český IBAN. Běžný text „faktury číslujeme 123/2025“ nebo
 * „č. p. 860/2004“ projde; kratší skutečné číslo účtu taky, to je přijatelné.
 *
 * Vědomý kompromis (orchestrátor, review #1654 kolo 2 L3): šest a víc číslic před „/“ a čtyřmi číslicemi, kterým
 * kontrolní součet náhodou sedí (asi 1 z 11), se za účet vezme taky, např. rodné číslo „850101/1234“ nebo číslo
 * jednací „123457/2025“. Paměť ani dohoda s nimi pak nevznikne a Bára řekne, že čísla účtů tam nepatří. Bez číselníku
 * kódů bank ČNB to přesněji nejde; číselník je zatím záměrně mimo.
 */
final readonly class AccountNumberMentions
{
    /** Kolik platných číslic musí mít číslo účtu bez předčíslí, aby se za účet považovalo. */
    public const int MIN_DIGITS = 6;

    /** Pro model, když chtěl číslo účtu uložit. TODO(#746): text pro model bez evalu. */
    public const string REFUSAL = 'Nic se neuložilo: čísla bankovních účtů do paměti ani do dohod nepatří, má je firma. '
        .'Účty firmy přečteš přes list_bank_accounts, nový účet navrhneš přes propose_bank_account. Řekni to řemeslníkovi.';

    /** České číslo účtu s mezerami kolem „-“ a „/“, nebo český IBAN po čtveřicích i bez mezer. */
    private const string CANDIDATES = '/(?<![0-9])(?:([0-9]{1,6})\s*-\s*)?([0-9]{1,10})\s*\/\s*([0-9]{4})(?![0-9])|\bCZ[0-9]{2}(?:\s?[0-9]{4}){5}\b/i';

    public static function in(string $text): bool
    {
        preg_match_all(self::CANDIDATES, $text, $found, PREG_SET_ORDER);
        foreach ($found as $match) {
            if (self::account($match)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<int, string>  $match */
    private static function account(array $match): bool
    {
        try {
            if (! isset($match[3])) {
                Iban::parse($match[0]);

                return true;
            }
            if ($match[1] === '' && strlen(ltrim($match[2], '0')) < self::MIN_DIGITS) {
                return false;
            }
            CzechAccountNumber::parse($match[0]);

            return true;
        } catch (InvalidAccountNumber|InvalidIban) {
            return false;
        }
    }
}
