<?php

namespace App\Domain\Documents\PaymentQr;

use App\Domain\Company\BankAccounts\Iban;
use App\Support\Time\LocalDate;
use InvalidArgumentException;
use Normalizer;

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

    /** Zpráva pro příjemce (`MSG`) bez diakritiky, jak půjde do řetězce před escapováním. */
    public ?string $message;

    /**
     * @param  Iban  $account  účet příjemce (`ACC`)
     * @param  int  $amount  částka k úhradě v haléřích (`AM`), 1 až {@see self::MAX_AMOUNT}
     * @param  string  $currency  kód měny ISO 4217 velkými písmeny (`CC`)
     * @param  string  $variableSymbol  variabilní symbol (`X-VS`), 1 až 10 číslic
     * @param  LocalDate|null  $dueDate  datum splatnosti (`DT`)
     * @param  string|null  $message  zpráva pro příjemce (`MSG`): diakritika se odstraní ({@see self::ascii()})
     */
    public function __construct(
        public Iban $account,
        public int $amount,
        public string $currency,
        public string $variableSymbol,
        public ?LocalDate $dueDate = null,
        ?string $message = null,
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
        $this->message = $message === null ? null : self::ascii($message);
    }

    /**
     * Zpráva bez diakritiky: rozklad Unicode (NFD) a odstranění kombinujících znaků, takže „ř“ je „r“. Je to
     * normalizace Unicode po znacích, ne práce s jazykem (ADR 0041; rozhodnutí orchestrátora 22. 11. 2026 v review
     * #1390). Čtečky bank pak nedostanou znaky mimo ASCII a 60 znaků je i 60 bajtů. Co na ASCII nejde (€, emoji),
     * se odmítne celé, ne tiše zahodí; stejně řídicí znaky.
     *
     * Délka se hlídá až po odstranění diakritiky a escapování ({@see Spayd::escape()}): delší hodnotu by banka uřízla.
     */
    private static function ascii(string $message): string
    {
        $decomposed = mb_check_encoding($message, 'UTF-8') ? Normalizer::normalize($message, Normalizer::FORM_D) : false;
        $ascii = is_string($decomposed) ? (string) preg_replace('/\p{Mn}/u', '', $decomposed) : '';
        if (preg_match('/\A[\x20-\x7E]+\z/', $ascii) !== 1) {
            throw new InvalidArgumentException('Zpráva QR platby musí být neprázdný text z písmen, číslic a interpunkce, bez řídicích znaků.');
        }
        // Specifikace ČBA: hodnota nesmí být obklopena bílými znaky.
        if (trim($ascii) !== $ascii) {
            throw new InvalidArgumentException('Zpráva QR platby nesmí začínat ani končit mezerou.');
        }
        if (strlen(Spayd::escape($ascii)) > self::MESSAGE_LIMIT) {
            throw new InvalidArgumentException('Zpráva QR platby je delší než 60 znaků.');
        }

        return $ascii;
    }
}
