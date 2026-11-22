<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Actions\Rejection;
use App\Support\Registry\Named;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Adresa záznamu (CONTEXT: Adresa záznamu, vize 3.4): trvalá adresa `{jméno druhu}/{uuid}`.
 * Nese ji každý řádek výsledku a {@see RecordKinds::read()} podle ní záznam zpět přečte.
 */
final readonly class RecordAddress
{
    public string $id;

    public function __construct(public string $kind, string $id)
    {
        if (preg_match('/'.Named::PATTERN.'/', $kind) !== 1 || ! Str::isUuid($id)) {
            throw new InvalidArgumentException("Adresa záznamu {$kind}/{$id} nemá tvar druh/uuid.");
        }
        $this->id = strtolower($id);
    }

    /**
     * Adresa z textu, jak ji poslal model nebo mobil.
     *
     * @throws Rejection text nemá tvar `druh/uuid`
     */
    public static function parse(string $address): self
    {
        $parts = explode('/', trim($address));

        try {
            return count($parts) === 2 ? new self($parts[0], $parts[1]) : throw new InvalidArgumentException;
        } catch (InvalidArgumentException) {
            throw new Rejection('invalid_record_address', 'Adresa záznamu má tvar druh/uuid, nic se nenačetlo. Pošli adresu tak, jak byla u řádku výsledku.');
        }
    }

    /**
     * ID záznamu z toho, co poslal model nebo mobil: holé UUID, nebo adresa `druh/uuid` (třeba `ref` řádku
     * pozorování, živé ověření #1349). Se `$kind` musí adresa ukazovat na ten druh; holé UUID druh nenese, a tak
     * projde. `null`, když text nemá ani jeden tvar, nebo adresa ukazuje na jiný druh. Jen rozloží text: jestli
     * záznam je, rozhodne až čtení ve firmě.
     */
    public static function idOf(string $given, ?string $kind = null): ?string
    {
        if (Str::isUuid(trim($given))) {
            return strtolower(trim($given));
        }
        try {
            $parsed = self::parse($given);
        } catch (Rejection) {
            return null;
        }

        return $kind === null || $parsed->kind === $kind ? $parsed->id : null;
    }

    public function toString(): string
    {
        return "{$this->kind}/{$this->id}";
    }
}
