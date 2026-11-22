<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\PriceList\Check\PreviewedPrice;
use App\Domain\PriceList\Check\PriceListCheck;
use Illuminate\Support\Facades\DB;

/**
 * Testovací akce, která přijímá hotový blok (#99): porovná ceny z náhledu s ceníkem a až potom zapíše. Zápis je
 * přejmenování firmy, aby šlo ověřit, že se po otázce nic nezapsalo.
 */
final readonly class AcceptPreviewedPrices implements Action, Free
{
    public const string WRITTEN = 'Blok přijat';

    /** @param  list<PreviewedPrice>  $previewed */
    public function __construct(public array $previewed) {}

    public function handle(ActionContext $context): array
    {
        PriceListCheck::assertCurrent($this->previewed);
        DB::table('companies')->where('id', $context->actor->companyId)->update(['name' => self::WRITTEN]);

        return [];
    }
}
