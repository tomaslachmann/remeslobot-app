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

    public function toString(): string
    {
        return "{$this->kind}/{$this->id}";
    }
}
