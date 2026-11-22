<?php

namespace App\Domain\Assistant\Evidence;

use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\RecordAddress;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů důkazu nabídky z pozorování (tag `assistant.evidence_kinds`, registruje ho `EvidenceServiceProvider`
 * u nabídky v `Tools/ProposeRule/Learning`).
 *
 * @extends NamedRegistry<EvidenceKind>
 */
final class EvidenceKinds extends NamedRegistry
{
    /**
     * Je adresa `druh/uuid` důkaz ve firmě z kontextu ({@see EvidenceKind::proves()})? Adresa jiného tvaru, druh,
     * který registr nezná, cizí, neexistující i záznam, který důkazem není, dopadnou stejně: `false`.
     */
    public function proves(string $address): bool
    {
        try {
            $parsed = RecordAddress::parse($address);
        } catch (Rejection) {
            return false;
        }

        return $this->find($parsed->kind)?->proves($parsed->id) === true;
    }

    protected function kind(): string
    {
        return 'Druh důkazu nabídky';
    }

    protected function type(): string
    {
        return EvidenceKind::class;
    }
}
