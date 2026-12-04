<?php

namespace App\Domain\Quarantine;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\StopReason;
use App\Domain\SpendingCap\ReducedMode\ReducedModeInEffect;

/**
 * Co karanténa vzala ze zprávy od cizího odesílatele (CONTEXT: Karanténa, #105): záměr, data,
 * částky, adresy míst, shrnutí žádosti a jestli zpráva nezkouší ovlivnit parťáka. Nese jen
 * to, co model vrátil, bez kontaktů, kterými by šlo někomu psát ({@see Quarantine}).
 *
 * Nepřečtená zpráva ({@see self::failed()}) je karanténa, která selhala (výpadek modelu,
 * odpověď mimo schéma), nebo karanténa vynechaná v úsporném režimu a nad tvrdým stropem útraty
 * ({@see ReducedModeInEffect}, #1136; uložená jako {@see self::SKIPPED}). Tah dostane text zprávy vždy
 * a vedle něj tento příznak, aby odpověděl opatrně (rozhodnutí zakladatele 15. 11. 2026, #105:
 * „S textem a varováním“).
 *
 * Zpráva, kterou karanténa teprve přečte ({@see self::PENDING}, #1758), čeká v místnosti na job karantény a tah ji
 * nevezme; kdo ji mezitím čte (historie jiného tahu, karta), dostane ji jako nepřečtenou ({@see self::fromStored()}).
 *
 * @phpstan-type Stored array{status: string, intent?: string, dates?: list<string>, amounts?: list<string>, addresses?: list<string>, request_summary?: string, injection_suspected?: bool}
 */
final readonly class Extraction
{
    private const string READ = 'read';

    private const string FAILED = 'failed';

    /** Uložený tvar zprávy, kterou karanténa ještě nepřečetla (#1758): čte ji job před tahem. */
    public const array PENDING = ['status' => 'pending'];

    /**
     * Uložený tvar zprávy, kterou karanténa nečetla, protože úsporný režim nebo tvrdý strop útraty nedovolil volat model
     * (#1136, #1758 část B). Čte se jako nepřečtená ({@see self::fromStored()}); na rozdíl od zprávy, u které karanténa
     * selhala (`failed`), ji karanténa přečte dodatečně před prvním tahem nad místností, který volá model.
     */
    public const array SKIPPED = ['status' => 'skipped'];

    /**
     * @param  list<string>  $dates
     * @param  list<string>  $amounts
     * @param  list<string>  $addresses
     */
    private function __construct(
        public bool $read,
        public string $intent = '',
        public array $dates = [],
        public array $amounts = [],
        public array $addresses = [],
        public string $requestSummary = '',
        public bool $injectionSuspected = false,
    ) {}

    /**
     * Přečtená zpráva. Při podezření na injekci z textu nic dál nejde jako údaj: data, částky
     * ani adresy zůstanou prázdné, zůstane jen záměr a shrnutí od modelu. Text zprávy jde tahu dál.
     *
     * @param  list<string>  $dates
     * @param  list<string>  $amounts
     * @param  list<string>  $addresses
     */
    private static function read(string $intent, array $dates, array $amounts, array $addresses, string $requestSummary, bool $injectionSuspected): self
    {
        return $injectionSuspected
            ? new self(true, $intent, requestSummary: $requestSummary, injectionSuspected: true)
            : new self(true, $intent, $dates, $amounts, $addresses, $requestSummary);
    }

    /** Model zprávu odmítl číst ({@see StopReason::Refused}): bere se jako podezření (návrh §5). */
    public static function refused(): self
    {
        return new self(true, injectionSuspected: true);
    }

    /**
     * Karanténa selhala, nebo ji úsporný režim vynechal (#1136): zpráva zůstane v místnosti a tah ji dostane
     * s příznakem `failed`.
     */
    public static function failed(): self
    {
        return new self(false);
    }

    /**
     * Strict schéma odpovědi modelu: všechna pole povinná, nic navíc.
     */
    public static function schema(): string
    {
        $list = ['type' => 'array', 'items' => ['type' => 'string']];

        return json_encode(StrictSchema::object([
            'intent' => ['type' => 'string'],
            'dates' => $list,
            'amounts' => $list,
            'addresses' => $list,
            'request_summary' => ['type' => 'string'],
            'injection_suspected' => ['type' => 'boolean'],
        ]), StrictSchema::JSON_FLAGS);
    }

    /**
     * Jen příznak pro model, bez údajů z textu: přečtená, nebo ne, a podezření. Pro místa, kde text
     * zprávy vidí řemeslníkův parťák (karty, shrnutí rozhovoru), ne tah zákazníka.
     *
     * @return array{status: string, injection_suspected?: bool}
     */
    public function flags(): array
    {
        return $this->read ? ['status' => self::READ, 'injection_suspected' => $this->injectionSuspected] : ['status' => self::FAILED];
    }

    /**
     * Uložený tvar (`room_messages.quarantine`) a zároveň tvar pro model.
     *
     * @return Stored
     */
    public function toArray(): array
    {
        if (! $this->read) {
            return ['status' => self::FAILED];
        }

        return [
            'status' => self::READ,
            'intent' => $this->intent,
            'dates' => $this->dates,
            'amounts' => $this->amounts,
            'addresses' => $this->addresses,
            'request_summary' => $this->requestSummary,
            'injection_suspected' => $this->injectionSuspected,
        ];
    }

    /**
     * Čeká uložená zpráva na karanténu ({@see self::PENDING})?
     *
     * @param  array<mixed>|null  $stored
     */
    public static function awaits(?array $stored): bool
    {
        return ($stored['status'] ?? null) === self::PENDING['status'];
    }

    /**
     * Zpráva, kterou karanténa nečetla kvůli úspornému režimu ({@see self::SKIPPED})?
     *
     * @param  array<mixed>|null  $stored
     */
    public static function skipped(?array $stored): bool
    {
        return ($stored['status'] ?? null) === self::SKIPPED['status'];
    }

    /**
     * Z uloženého tvaru; `null` = zpráva karanténou nešla. Uložený tvar, který nejde přečíst, je
     * nepřečtená zpráva, ne zpráva bez karantény.
     *
     * @param  array<mixed>|null  $stored
     */
    public static function fromStored(?array $stored): ?self
    {
        if ($stored === null) {
            return null;
        }

        return ($stored['status'] ?? null) === self::READ ? self::fromFields($stored) ?? self::failed() : self::failed();
    }

    /**
     * Přečtená zpráva z polí odpovědi modelu, nebo `null`, když pole nemají tvar schématu.
     *
     * @param  array<mixed>  $fields
     */
    public static function fromFields(array $fields): ?self
    {
        $intent = $fields['intent'] ?? null;
        $summary = $fields['request_summary'] ?? null;
        $suspected = $fields['injection_suspected'] ?? null;
        $lists = array_map(self::strings(...), [$fields['dates'] ?? null, $fields['amounts'] ?? null, $fields['addresses'] ?? null]);

        if (! is_string($intent) || ! is_string($summary) || ! is_bool($suspected) || in_array(null, $lists, true)) {
            return null;
        }

        /** @var array{list<string>, list<string>, list<string>} $lists */
        return self::read(trim($intent), $lists[0], $lists[1], $lists[2], trim($summary), $suspected);
    }

    /**
     * Táž extrakce bez položek seznamů, které `$isIdentifier` pozná jako kontakt.
     *
     * @param  callable(string): bool  $isIdentifier
     */
    public function without(callable $isIdentifier): self
    {
        return new self(
            $this->read,
            $this->intent,
            self::kept($this->dates, $isIdentifier),
            self::kept($this->amounts, $isIdentifier),
            self::kept($this->addresses, $isIdentifier),
            $this->requestSummary,
            $this->injectionSuspected,
        );
    }

    /**
     * @param  list<string>  $items
     * @param  callable(string): bool  $isIdentifier
     * @return list<string>
     */
    private static function kept(array $items, callable $isIdentifier): array
    {
        return array_values(array_filter($items, fn (string $item): bool => ! $isIdentifier($item)));
    }

    /** @return list<string>|null neprázdné řetězce bez okrajových mezer, nebo `null`, když to není seznam řetězců */
    private static function strings(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }
        $items = [];
        foreach ($value as $item) {
            if (! is_string($item)) {
                return null;
            }
            if (trim($item) !== '') {
                $items[] = trim($item);
            }
        }

        return $items;
    }
}
