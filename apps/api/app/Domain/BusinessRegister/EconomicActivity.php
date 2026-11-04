<?php

namespace App\Domain\BusinessRegister;

/** Ekonomická činnost z registru: kód klasifikace a známý název. */
final readonly class EconomicActivity
{
    public function __construct(public string $code, public ?string $name) {}

    /** @param array{code: string, name: string|null} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['code'], $data['name']);
    }

    /** @return array{code: string, name: string|null} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'name' => $this->name];
    }
}
