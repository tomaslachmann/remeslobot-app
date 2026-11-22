<?php

namespace App\Domain\Company\BankAccounts;

use App\Domain\Documents\PaymentQr\Iban;
use App\Domain\Documents\PaymentQr\InvalidIban;
use LogicException;

/**
 * České číslo účtu `předčíslí-číslo/kód banky` (vyhláška ČNB č. 169/2011 Sb.): předčíslí nejvýš 6 číslic, číslo
 * 2 až 10 platných číslic, kód banky 4 číslice. Předčíslí i číslo mají každé svou kontrolu modulo 11 s vahami
 * z vyhlášky. Strukturovaný identifikátor, ne přirozený jazyk (CLAUDE.md, ADR 0041): převede zápis na jeden tvar
 * bez nul zleva a dopočítá z něj IBAN, nic nehádá.
 *
 * Kód banky se proti seznamu bank ČNB neověřuje (modulo 11 ho nepokrývá).
 */
final readonly class CzechAccountNumber
{
    /** Váhy číslic čísla účtu zleva (doplněného nulami na 10 míst); předčíslí bere posledních šest. */
    private const array WEIGHTS = [6, 3, 7, 9, 10, 5, 8, 4, 2, 1];

    /**
     * @param  string|null  $prefix  předčíslí bez nul zleva, `null` bez předčíslí
     * @param  string  $number  číslo účtu bez nul zleva
     * @param  string  $bankCode  kód banky, 4 číslice
     */
    private function __construct(public ?string $prefix, public string $number, public string $bankCode, public Iban $iban) {}

    /**
     * Mezery se vynechají. Předčíslí ze samých nul je totéž co bez předčíslí.
     *
     * @throws InvalidAccountNumber
     */
    public static function parse(string $value): self
    {
        $compact = (string) preg_replace('/\s+/u', '', $value);
        if (preg_match('/\A(?:([0-9]{1,6})-)?([0-9]{1,10})\/([0-9]{4})\z/', $compact, $parts) !== 1) {
            throw InvalidAccountNumber::create();
        }
        $prefix = ltrim($parts[1], '0');
        $number = ltrim($parts[2], '0');
        // Číslo ze samých nul modulo 11 projde, proto ho odmítne zvlášť. Jedna platná číslice modulo 11 neprojde
        // nikdy (váhy do 10, číslice do 9), takže mez „aspoň 2 platné číslice“ z vyhlášky drží i bez další kontroly.
        if ($number === '' || ! self::checks($prefix) || ! self::checks($number)) {
            throw InvalidAccountNumber::create();
        }
        $bban = $parts[3].str_pad($prefix, 6, '0', STR_PAD_LEFT).str_pad($number, 10, '0', STR_PAD_LEFT);

        try {
            $iban = Iban::compose('CZ', $bban);
        } catch (InvalidIban) {
            // Dvacet číslic s kódem země dá vždy IBAN platného tvaru.
            throw new LogicException('Z českého čísla účtu nešel složit IBAN.');
        }

        return new self($prefix === '' ? null : $prefix, $number, $parts[3], $iban);
    }

    /** Zápis, jak ho řemeslník zná a jak patří na doklad: `19-2000145399/0800`. */
    public function formatted(): string
    {
        return self::format($this->prefix, $this->number, $this->bankCode);
    }

    /** Číslo účtu bez kódu banky, jak ho chce ISDOC (`BankAccount/ID`): `19-2000145399`, bez předčíslí `123`. */
    public function accountId(): string
    {
        return self::id($this->prefix, $this->number);
    }

    /** Zápis z uložených částí (předčíslí a číslo bez nul zleva). */
    public static function format(?string $prefix, string $number, string $bankCode): string
    {
        return self::id($prefix, $number).'/'.$bankCode;
    }

    private static function id(?string $prefix, string $number): string
    {
        return ($prefix === null ? '' : $prefix.'-').$number;
    }

    /** Vážený součet číslic doplněných nulami na 10 míst je dělitelný 11. */
    private static function checks(string $digits): bool
    {
        $sum = 0;
        foreach (str_split(str_pad($digits, 10, '0', STR_PAD_LEFT)) as $index => $digit) {
            $sum += (int) $digit * self::WEIGHTS[$index];
        }

        return $sum % 11 === 0;
    }
}
