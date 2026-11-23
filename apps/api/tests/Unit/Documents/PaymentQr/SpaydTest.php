<?php

use App\Domain\Company\BankAccounts\Iban;
use App\Domain\Documents\PaymentQr\QrPayment;
use App\Domain\Documents\PaymentQr\Spayd;
use App\Support\Time\LocalDate;

/** Platný český IBAN z příkladu specifikace ČBA (qr-platba.cz). */
const SPEC_IBAN = 'CZ9106000000000000000123';

function qrPayment(int $amount = 45000, ?string $dueDate = null, ?string $message = null, string $variableSymbol = '1234567890', string $currency = 'CZK'): QrPayment
{
    return new QrPayment(
        Iban::parse(SPEC_IBAN),
        $amount,
        $currency,
        $variableSymbol,
        $dueDate === null ? null : LocalDate::fromString($dueDate),
        $message,
    );
}

it('skládá přesně příklad ze specifikace ČBA', function () {
    expect(Spayd::encode(qrPayment(message: 'PLATBA ZA ZBOZI')))
        ->toBe('SPD*1.0*ACC:CZ9106000000000000000123*AM:450.00*CC:CZK*MSG:PLATBA ZA ZBOZI*X-VS:1234567890');
});

it('golden řetězce: pole v pevném pořadí podle klíče, volitelná pole jen když jsou', function (QrPayment $payment, string $expected) {
    expect(Spayd::encode($payment))->toBe($expected);
})->with([
    'jen povinné údaje' => [
        fn () => qrPayment(amount: 237500, variableSymbol: '15'),
        'SPD*1.0*ACC:CZ9106000000000000000123*AM:2375.00*CC:CZK*X-VS:15',
    ],
    'se splatností' => [
        fn () => qrPayment(amount: 237500, dueDate: '2026-12-06', variableSymbol: '15'),
        'SPD*1.0*ACC:CZ9106000000000000000123*AM:2375.00*CC:CZK*DT:20261206*X-VS:15',
    ],
    'se splatností i zprávou' => [
        fn () => qrPayment(amount: 237500, dueDate: '2027-01-05', message: 'Faktura 15', variableSymbol: '15'),
        'SPD*1.0*ACC:CZ9106000000000000000123*AM:2375.00*CC:CZK*DT:20270105*MSG:Faktura 15*X-VS:15',
    ],
    'VS s nulami zleva zůstane, jak je' => [
        fn () => qrPayment(amount: 100, variableSymbol: '0000000015'),
        'SPD*1.0*ACC:CZ9106000000000000000123*AM:1.00*CC:CZK*X-VS:0000000015',
    ],
]);

it('částku zapíše z haléřů s tečkou a dvěma desetinnými místy', function (int $amount, string $expected) {
    expect(Spayd::encode(qrPayment(amount: $amount)))->toContain('*AM:'.$expected.'*');
})->with([
    'nejmenší částka' => [1, '0.01'],
    'desetník' => [10, '0.10'],
    'haléře pod deset' => [105, '1.05'],
    'celé koruny' => [800000, '8000.00'],
    'nejvyšší částka formátu' => [QrPayment::MAX_AMOUNT, '9999999.99'],
]);

it('escapuje hvězdičku i procento ve zprávě', function () {
    expect(Spayd::encode(qrPayment(message: 'Sleva 10% *akce*')))
        ->toContain('*MSG:Sleva 10%25 %2Aakce%2A*');
});

it('ve zprávě odstraní diakritiku po znacích a délku počítá až po ní a po escapování', function () {
    expect(Spayd::encode(qrPayment(message: 'Oprava střechy, Říčany')))->toContain('*MSG:Oprava strechy, Ricany*')
        ->and(Spayd::encode(qrPayment(message: str_repeat('ř', 60))))->toContain('*MSG:'.str_repeat('r', 60).'*')
        ->and(fn () => qrPayment(message: str_repeat('ř', 61)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => qrPayment(message: str_repeat('a', 58).'*'))->toThrow(InvalidArgumentException::class)
        ->and(Spayd::encode(qrPayment(message: str_repeat('a', 57).'*')))->toContain('*MSG:'.str_repeat('a', 57).'%2A*');
});

it('odmítnutí údajů QR platby hodnotu v důvodu neopakuje', function (Closure $payment, string $value) {
    try {
        $payment();
        $this->fail('Údaje měly být odmítnuté.');
    } catch (InvalidArgumentException $error) {
        expect($error->getMessage())->not->toContain($value);
    }
})->with([
    'VS' => [fn () => qrPayment(variableSymbol: '98765432109'), '98765432109'],
    'měna' => [fn () => qrPayment(currency: 'QQQQ'), 'QQQQ'],
    'částka' => [fn () => qrPayment(amount: 1_234_567_890), '1234567890'],
    'zpráva' => [fn () => qrPayment(message: 'Tajná zpráva '.str_repeat('x', 60)), 'Tajn'],
]);

it('stejné údaje dají vždy stejný řetězec', function () {
    $first = Spayd::encode(qrPayment(amount: 237500, dueDate: '2026-12-06', message: 'Faktura 15', variableSymbol: '15'));

    expect(Spayd::encode(qrPayment(amount: 237500, dueDate: '2026-12-06', message: 'Faktura 15', variableSymbol: '15')))->toBe($first)
        ->and(Spayd::encode(qrPayment(amount: 237500, dueDate: '2026-12-06', message: 'Faktura 15', variableSymbol: '15')))->toBe($first);
});

it('odmítne údaje mimo meze specifikace celé, nic nezkracuje', function (Closure $payment) {
    expect($payment)->toThrow(InvalidArgumentException::class);
})->with([
    'nulová částka' => [fn () => qrPayment(amount: 0)],
    'záporná částka' => [fn () => qrPayment(amount: -100)],
    'částka nad 9 999 999,99' => [fn () => qrPayment(amount: QrPayment::MAX_AMOUNT + 1)],
    'měna malými písmeny' => [fn () => qrPayment(currency: 'czk')],
    'měna o dvou znacích' => [fn () => qrPayment(currency: 'CZ')],
    'prázdný VS' => [fn () => qrPayment(variableSymbol: '')],
    'VS s 11 číslicemi' => [fn () => qrPayment(variableSymbol: '12345678901')],
    'VS s písmenem' => [fn () => qrPayment(variableSymbol: '12A')],
    'VS se znaménkem' => [fn () => qrPayment(variableSymbol: '-15')],
    'prázdná zpráva' => [fn () => qrPayment(message: '')],
    'zpráva s mezerou na začátku' => [fn () => qrPayment(message: ' Faktura')],
    'zpráva s mezerou na konci' => [fn () => qrPayment(message: 'Faktura ')],
    'zpráva s koncem řádku' => [fn () => qrPayment(message: "Faktura\n15")],
    'zpráva s 61 znaky' => [fn () => qrPayment(message: str_repeat('a', 61))],
    'zpráva, která se escapováním nevejde' => [fn () => qrPayment(message: str_repeat('%', 21))],
    'zpráva v neplatném UTF-8' => [fn () => qrPayment(message: "Faktura \xC3")],
    'zpráva se znakem, který na ASCII nejde' => [fn () => qrPayment(message: 'Záloha 100 €')],
    'zpráva s emoji' => [fn () => qrPayment(message: 'Díky 👍')],
    'zpráva jen z kombinující diakritiky' => [fn () => qrPayment(message: "\u{030C}")],
]);
