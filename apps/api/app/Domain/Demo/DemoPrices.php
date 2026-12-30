<?php

namespace App\Domain\Demo;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Company\Vat\DefaultVatCode;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Signing\SeedSigner;
use App\Domain\PriceList\Actions\AddPriceListItem;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Units\Unit;
use Closure;
use RuntimeException;

/** Potvrzení ukázkových cen běžnou podpisovou cestou s jednorázovým zařízením. */
final readonly class DemoPrices
{
    public function __construct(private Actions $actions, private SeedSigner $signer) {}

    public function seed(TurnWorld $world, string $userId): void
    {
        $actor = Actor::onBehalfOfTradesman($world->companyId, $userId);
        $vat = $world->read(fn () => DefaultVatCode::for(Company::current()->vat_payer));
        $this->signer->during($userId, fn (Closure $sign) => $this->add($actor, $vat, $sign));
    }

    /** @param  Closure(string): string  $sign */
    private function add(Actor $actor, ?string $vat, Closure $sign): void
    {
        foreach ([
            ['Ukázka: pokládka vinylu', Unit::SquareMetre, 35000],
            ['Ukázka: montáž lišt', Unit::Metre, 11000],
            ['Ukázka: zaměření', Unit::Hour, 65000],
        ] as [$name, $unit, $price]) {
            $added = self::ok($this->actions->run($actor, new AddPriceListItem($name, $unit->value, $price, $vat, PriceListItemOrigin::Manual)));
            $id = $added->data['item_id'] ?? null;
            if (! is_string($id)) {
                throw new RuntimeException('Ukázková položka nevrátila ID.');
            }
            $confirm = ConfirmPriceListItem::direct($id, 1);
            self::ok($this->actions->run($actor, $confirm, signature: $sign($confirm->signedMessage($actor))));
        }
    }

    private static function ok(Result $result): Result
    {
        return $result->ok() ? $result : throw new RuntimeException('Ukázkový ceník nešlo založit: '.$result->reason);
    }
}
