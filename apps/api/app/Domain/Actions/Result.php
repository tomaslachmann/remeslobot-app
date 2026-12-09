<?php

namespace App\Domain\Actions;

use LogicException;

final readonly class Result
{
    /**
     * @param  string|null  $invocationId  null, když odmítnutí nemá záznam příkazu
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public Outcome $outcome,
        public ?string $invocationId,
        public array $data = [],
        public ?string $reason = null,
        public bool $replayed = false,
    ) {}

    /**
     * Odmítnutí akce jako výsledek: data odmítnutí s jeho kódem v `code`, věta v `reason`. Jediný převod
     * {@see Rejection} na výsledek (záznam příkazu v `Actions::run` i odmítnutí karty v exekutoru návrhů).
     */
    public static function rejected(Rejection $rejection, ?string $invocationId = null): self
    {
        return new self(Outcome::Rejected, $invocationId, [...$rejection->data, 'code' => $rejection->reasonCode], $rejection->getMessage());
    }

    public function ok(): bool
    {
        return $this->outcome === Outcome::Ok;
    }

    /**
     * Stálý kód neprovedeného příkazu jako odmítnutí: `code` z dat výsledku, jinak `$fallback`.
     * Konflikt verze odmítnutí není: vrací ho jen akce s očekávanou verzí ({@see ExpectsVersion},
     * v API 409) a akce bez verze načítá agregát pod zámkem řádku (`LockedAggregate::find`).
     * Konflikt tu je proto chyba v kódu, ne odmítnutí, které klient opraví: skončí výjimkou.
     */
    public function rejectionCode(string $fallback): string
    {
        if ($this->outcome === Outcome::Conflict) {
            throw new LogicException('Konflikt akce bez očekávané verze: akce s verzí patří do ActionFailure::from, akce bez verze musí načíst agregát pod zámkem (LockedAggregate::find).');
        }
        $code = $this->data['code'] ?? null;

        return is_string($code) ? $code : $fallback;
    }
}
