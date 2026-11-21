<?php

namespace App\Domain\Assistant\Evidence;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Drawer\Records\RecordAddress;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů důkazu nabídky z pozorování (pod {@see AssistantServiceProvider::EVIDENCE_KINDS}).
 *
 * @extends NamedRegistry<EvidenceKind>
 */
final class EvidenceKinds extends NamedRegistry
{
    /**
     * Je adresa `druh/uuid` záznam firmy z kontextu? Adresa jiného tvaru, druh, který registr nezná, cizí i
     * neexistující záznam dopadnou stejně: `false`.
     */
    public function exists(string $address): bool
    {
        try {
            $parsed = RecordAddress::parse($address);
        } catch (Rejection) {
            return false;
        }

        return $this->find($parsed->kind)?->exists($parsed->id) === true;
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
