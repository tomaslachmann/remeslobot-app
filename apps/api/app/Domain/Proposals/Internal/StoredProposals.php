<?php

namespace App\Domain\Proposals\Internal;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Logging\SafeLog;
use App\Support\Memo\ScopedMemo;

/**
 * Co uložený návrh říká přes svůj druh (možnosti, termíny, vstup zákazníka) pro výpis
 * {@see Proposals::waiting()}. Obsah uloženého návrhu prošel při vzniku ověřením druhu, takže
 * odmítnutí tu je chyba v datech nebo v modulu, ne vstup, který opraví klient. Návrh, jehož druh
 * nebo obsah registr nezná nebo neprojde ověřením, se přeskočí a zapíše se alarm (rozhodnutí
 * zakladatele 14. 11. 2026 k #739, „Přeskočit a alarm“): jedna poškozená karta nesmí shodit tah
 * řemeslníka ani výpis v aplikaci. Alarm nese jen ID návrhu, jeho druh a kód odmítnutí, nikdy
 * obsah.
 *
 * TODO(#330): alarm je zatím jen zápis do logu, doručení provozovateli přidá monitoring.
 */
final readonly class StoredProposals
{
    public function __construct(private ProposalTypes $types) {}

    /**
     * Obsah návrhů `$proposals` pro výpis jako jeden běh {@see ScopedMemo}: co je u všech karet stejné
     * (firma, hodiny, povolené původy tahu), se čte jednou. Návrh, který se přeskočí, chybí.
     *
     * @param  list<Proposal>  $proposals
     * @return array<string, array{options: AnswerOptions, appointment_ids: list<string>, customer_input_id: string|null}> podle ID návrhu
     */
    public function readAll(array $proposals): array
    {
        return ScopedMemo::run(function () use ($proposals): array {
            $stored = [];
            foreach ($proposals as $proposal) {
                $read = $this->read($proposal);
                if ($read !== null) {
                    $stored[$proposal->id] = $read;
                }
            }

            return $stored;
        });
    }

    /**
     * @return array{options: AnswerOptions, appointment_ids: list<string>, customer_input_id: string|null}|null ID vstupu malými písmeny jako v databázi; `null` = návrh se přeskočí
     */
    private function read(Proposal $proposal): ?array
    {
        $type = $this->types->find($proposal->type);
        if ($type === null) {
            $this->alarm($proposal, 'unknown_type');

            return null;
        }

        try {
            $input = $type->customerInputId($proposal);

            return [
                'options' => $type->answerOptions($proposal),
                'appointment_ids' => $type->appointmentIds($proposal),
                'customer_input_id' => $input === null ? null : strtolower($input),
            ];
        } catch (Rejection $e) {
            $this->alarm($proposal, $e->reasonCode);

            return null;
        }
    }

    private function alarm(Proposal $proposal, string $reason): void
    {
        SafeLog::critical('Uložený návrh má neznámý nebo neplatný obsah a vynechal se z tahu i z výpisu.', [
            'alarm' => 'proposal_content_unreadable',
            'proposal_id' => $proposal->id,
            'company_id' => $proposal->company_id,
            'type' => $proposal->type,
            'reason' => $reason,
        ]);
    }
}
