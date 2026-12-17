<?php

namespace App\Domain\Proposals\Commands;

/**
 * Jedna implementace {@see IssuesDocument} pro příkazy, které vystavují koncept dokladu ze vstupu karty na místě
 * (faktura, dobropis, #1508): vystavený doklad je koncept `document_id`.
 */
trait IssuesDraftInPlace
{
    /** @param  array<string, mixed>  $input */
    public function issuedDocument(array $input): ?string
    {
        $id = $input['document_id'] ?? null;

        return is_string($id) && $id !== '' ? strtolower($id) : null;
    }
}
