<?php

namespace App\Domain\Sms\Usage;

/** Měření SMS jedné firmy za měsíc (#1035): bez čísel a textů, jen počty a cena po měnách. */
final readonly class CompanySmsUsage
{
    /**
     * @param  array<string, int>  $costMicro  cena po měnách v miliontinách měny
     */
    public function __construct(
        public string $companyId,
        public int $messages,
        public int $parts,
        /** SMS bez ceny (doručenka ještě nepřišla nebo cenu nenesla). */
        public int $unpriced,
        public array $costMicro,
    ) {}
}
