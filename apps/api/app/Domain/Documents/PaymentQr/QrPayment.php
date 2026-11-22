<?php

namespace App\Domain\Documents\PaymentQr;

use App\Support\Time\LocalDate;
use InvalidArgumentException;

/**
 * Údaje jedné QR platby, ze kterých {@see Spayd} skládá řetězec. Hodnoty dostává hotové; nic z dokladu
 * nepočítá ani nevybírá. Meze polí jsou ze specifikace ČBA (formát SPD 1.0, qr-platba.cz): banka delší
 * hodnotu tiše uřízne, proto se tu odmítne celá, ne zkrátí.
 *
 * Porušení mezí je chyba volajícího ({@see InvalidArgumentException}): kdy QR platbu nedávat (hotovost,
 * nulová částka), rozhodne volající, ne tahle třída. Hodnoty se zprávami nevypisují, číslo účtu i zpráva
 * můžou být osobní údaj.
 */
final readonly class QrPayment
{
    /** Nejvyšší částka formátu: `AM` má nejvýš 10 znaků, tedy 9 999 999,99. */
    public const int MAX_AMOUNT = 999_999_999;

    /** Nejdelší zpráva pro příjemce (`MSG`) po escapování. */
    public const int MESSAGE_LIMIT = 60;

    /** Nejdelší variabilní symbol (`X-VS`). */
    public const int VARIABLE_SYMBOL_LIMIT = 10;

    /**
     * @param  Iban  $account  účet příjemce (`ACC`)
     * @param  int  $amount  částka k úhradě v haléřích (`AM`), 1 až {@see self::MAX_AMOUNT}
     * @param  string  $currency  kód měny ISO 4217 velkými písmeny (`CC`)
     * @param  string  $variableSymbol  variabilní symbol (`X-VS`), 1 až 10 číslic
     * @param  LocalDate|null  $dueDate  datum splatnosti (`DT`)
     * @param  string|null  $message  zpráva pro příjemce (`MSG`), bez řídicích znaků a bez mezer na krajích
     */
    public function __construct(
        public Iban $account,
        public int $amount,
        public string $currency,
        public string $variableSymbol,
        public ?LocalDate $dueDate = null,
        public ?string $message = null,
    ) {
        if ($amount < 1 || $amount > self::MAX_AMOUNT) {
            throw new InvalidArgumentException('Částka QR platby musí být od 0,01 do 9 999 999,99.');
        }
        if (preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
            throw new InvalidArgumentException('Měna QR platby musí být kód ISO 4217 velkými písmeny.');
        }
        if (! ctype_digit($variableSymbol) || strlen($variableSymbol) > self::VARIABLE_SYMBOL_LIMIT) {
            throw new InvalidArgumentException('Variabilní symbol musí mít 1 až 10 číslic.');
        }
        if ($message !== null) {
            self::assertMessage($message);
        }
    }

    /** Zpráva po escapování ({@see Spayd::escape()}) se musí vejít do pole, jinak by ji banka uřízla. */
    private static function assertMessage(string $message): void
    {
        if ($message === '' || ! mb_check_encoding($message, 'UTF-8') || preg_match('/\p{Cc}/u', $message) === 1) {
            throw new InvalidArgumentException('Zpráva QR platby musí být neprázdný text v UTF-8 bez řídicích znaků.');
        }
        // Specifikace nedovoluje mezeru hned za dvojtečkou ani před hvězdičkou.
        if (trim($message) !== $message) {
            throw new InvalidArgumentException('Zpráva QR platby nesmí začínat ani končit mezerou.');
        }
        if (mb_strlen(Spayd::escape($message)) > self::MESSAGE_LIMIT) {
            throw new InvalidArgumentException('Zpráva QR platby je delší než 60 znaků.');
        }
    }
}
