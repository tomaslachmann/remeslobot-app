<?php

namespace App\Domain\Demo;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Company\Vat\DefaultVatCode;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\PriceList\Actions\AddPriceListItem;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Units\Unit;
use App\Domain\Users\Actions\RegisterSigningKey;
use App\Domain\Users\Actions\SignOutDevice;
use App\Domain\Users\Platform;
use Illuminate\Support\Str;
use RuntimeException;

/** Potvrzení ukázkových cen běžnou podpisovou cestou s jednorázovým zařízením. */
final readonly class DemoPrices
{
    public function __construct(private Actions $actions) {}

    public function seed(TurnWorld $world, string $userId): void
    {
        $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $details = $private === false ? false : openssl_pkey_get_details($private);
        if ($private === false || ! is_string($details['key'] ?? null)) {
            throw new RuntimeException('Nepodařilo se vytvořit podpisový klíč ukázkového ceníku.');
        }

        $public = str_replace(["\n", '-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----'], '', $details['key']);
        $deviceId = (string) Str::uuid7();
        $user = Actor::user($userId);
        $actor = Actor::onBehalfOfTradesman($world->companyId, $userId);
        $vat = $world->read(fn () => DefaultVatCode::for(Company::current()->vat_payer));
        self::ok($this->actions->run($user, new RegisterSigningKey($deviceId, Platform::Ios->value, null, $public)));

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
            if (! openssl_sign($confirm->signedMessage($actor), $signature, $private, OPENSSL_ALGO_SHA256) || ! is_string($signature)) {
                throw new RuntimeException('Nepodařilo se podepsat ukázkovou položku ceníku.');
            }
            self::ok($this->actions->run($actor, $confirm, signature: base64_encode($signature)));
        }

        self::ok($this->actions->run($user, new SignOutDevice($deviceId)));
    }

    private static function ok(Result $result): Result
    {
        return $result->ok() ? $result : throw new RuntimeException('Ukázkový ceník nešlo založit: '.$result->reason);
    }
}
