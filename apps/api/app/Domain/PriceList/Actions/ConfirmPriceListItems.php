<?php

namespace App\Domain\PriceList\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Proposals\Commands\ApprovedCommand;

/**
 * Potvrdí všechny položky z karty fotky jedním podpisem (#63, zakladatel 22. 12. 2026: „Jedna karta, jeden podpis
 * (Doporučeno)“). Každou položku potvrdí {@see ConfirmPriceListItem} nad toutéž podepsanou zprávou, všechny v jedné
 * transakci: když se některá mezitím změnila, neprojde žádná a řemeslník nedostane jinou sadu, než jakou podepsal.
 * Očekávané verze nesou až jednotlivé položky, ne tahle akce, proto není `ExpectsVersion`, i když může skončit konfliktem.
 *
 * TODO(#58): po povolení oblasti nerozhodnuto, proto bez `GrantReplacesSignature`.
 */
final readonly class ConfirmPriceListItems implements ConcernsNoCustomer, CustomerNever, RequiresSignature, WithoutArea
{
    /** @param list<ConfirmPriceListItem> $items */
    private function __construct(public array $items, public string $approvedMessage) {}

    /** Vstup i podepsaná zpráva jsou z téhož návrhu; vstup ověřil modul příkazu při jeho vzniku. */
    public static function fromApproved(ApprovedCommand $command): self
    {
        /** @var list<array{item_id: string, expected_version: int, vat_code: string|null}> $items */
        $items = $command->input['items'];
        // Zámky položek vždy ve stejném pořadí, ať se dvě karty se společnými položkami nezablokují.
        usort($items, fn (array $a, array $b): int => $a['item_id'] <=> $b['item_id']);

        return new self(array_map(fn (array $item): ConfirmPriceListItem => ConfirmPriceListItem::fromApproved(new ApprovedCommand(
            $command->companyId, $command->approvedBy, $command->proposalId, $command->payloadHash, $command->subject,
            $item, $command->answer, $command->idempotencyKey, $command->signature,
        )), $items), $command->signedMessage());
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return ['items' => array_map(fn (ConfirmPriceListItem $item): array => $item->handle($context), $this->items)];
    }

    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage;
    }
}
