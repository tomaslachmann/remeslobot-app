<?php

namespace App\Domain\Quarantine;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\StopReason;

/**
 * Co karanténa vzala ze zprávy od cizího odesílatele (CONTEXT: Karanténa, #105): záměr, data,
 * částky, adresy míst, shrnutí žádosti a jestli zpráva nezkouší ovlivnit parťáka. Nese jen
 * to, co model vrátil, bez kontaktů, kterými by šlo někomu psát ({@see Quarantine}).
 *
 * Nepřečtená zpráva ({@see self::failed()}) je karanténa, která selhala (výpadek modelu,
 * odpověď mimo schéma): tah pak text zprávy nedostane vůbec, jen to, že přečtená nebyla.
 *
 * @phpstan-type Stored array{status: string, intent?: string, dates?: list<string>, amounts?: list<string>, addresses?: list<string>, request_summary?: string, injection_suspected?: bool}
 */
final readonly class Extraction
{
    private const string READ = 'read';

    private const string FAILED = 'failed';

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
     * ani adresy zůstanou prázdné, zůstane jen záměr a shrnutí od modelu.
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

    /** Karanténa selhala: zpráva zůstane v místnosti, tah její text nedostane. */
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
     * Obal zprávy pro model (vstup i historie tahu): text a vedle něj, co z něj vzala karanténa.
     * Nepřečtená zpráva text nemá. Bez karantény (výloha, telefon) jen text.
     *
     * @return array{body?: string, quarantine?: Stored}
     */
    public static function envelope(?self $extraction, string $body): array
    {
        if ($extraction === null) {
            return ['body' => $body];
        }

        return $extraction->read
            ? ['body' => $body, 'quarantine' => $extraction->toArray()]
            : ['quarantine' => $extraction->toArray()];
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
     * Z uloženého tvaru; `null` = zpráva karanténou nešla. Uložený tvar, který nejde přečíst, je
     * nepřečtená zpráva: tah pak text nedostane, místo aby ho dostal bez karantény.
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
