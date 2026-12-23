<?php

namespace App\Domain\Assistant\Evidence;

use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Subjects\SubjectRef;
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
    public function proves(string $address, SubjectRef $subject): bool
    {
        $parsed = self::parsed($address);

        return $parsed !== null && $this->find($parsed->kind)?->proves($parsed->id, $subject) === true;
    }

    /**
     * První druh, jehož záznamů je mezi adresami méně, než sám potřebuje ({@see EvidenceKind::minimum()}), nebo `null`.
     * Neplatné adresy a neznámé druhy se nepočítají, ty odmítne {@see self::proves()}.
     *
     * @param  list<string>  $addresses  různé adresy
     * @return array{kind: string, minimum: int, count: int}|null
     */
    public function short(array $addresses): ?array
    {
        $counts = array_count_values(array_map(fn (string $address) => self::parsed($address)->kind ?? '', $addresses));
        foreach ($counts as $name => $count) {
            $minimum = $this->find((string) $name)?->minimum() ?? 0;
            if ($count < $minimum) {
                return ['kind' => (string) $name, 'minimum' => $minimum, 'count' => $count];
            }
        }

        return null;
    }

    /**
     * Adresy, které odmítnutá nabídka na měsíc spotřebuje ({@see EvidenceKind::spentByRefusal()}).
     *
     * @param  list<string>  $addresses
     * @return list<string>
     */
    public function spentByRefusal(array $addresses): array
    {
        return array_values(array_filter($addresses, fn (string $address) => $this->find(self::parsed($address)->kind ?? '')?->spentByRefusal() === true));
    }

    private static function parsed(string $address): ?RecordAddress
    {
        try {
            return RecordAddress::parse($address);
        } catch (Rejection) {
            return null;
        }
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
