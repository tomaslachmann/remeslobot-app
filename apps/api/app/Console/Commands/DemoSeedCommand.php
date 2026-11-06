<?php

namespace App\Console\Commands;

use App\Domain\Company\MembershipRole;
use App\Domain\Demo\DemoAccount;
use App\Domain\Demo\DemoGuard;
use App\Domain\Users\Methods\Phone\PhoneNumbers;
use App\Domain\Users\Profile;
use App\Support\Tenancy\UserContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DemoSeedCommand extends Command
{
    protected $signature = 'demo:seed {--phone= : Ověřený telefon uživatele, který vlastní ukázkovou firmu}';

    protected $description = 'Pojmenuje místní vývojový účet a firmu a přidá ukázkové zákazníky, zakázky, termíny a ceník.';

    public function handle(DemoAccount $demo): int
    {
        $refusal = DemoGuard::refusal();
        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }
        $phone = $this->option('phone');
        if (! is_string($phone) || trim($phone) === '') {
            $this->error('Zadej --phone s číslem, kterým ses přihlásil do simulátoru.');

            return self::FAILURE;
        }

        try {
            $userId = DB::scalar('select public.find_user_id_by_phone(?)', [PhoneNumbers::normalize($phone)]);
            if (! is_string($userId)) {
                throw new RuntimeException('Tento telefon nemá ověřený účet. Nejdřív se přihlas v simulátoru.');
            }
            $owned = array_values(array_filter(UserContext::run($userId, Profile::companies(...)), fn ($membership) => $membership->role === MembershipRole::Owner));
            if (count($owned) !== 1) {
                throw new RuntimeException('Pro ukázková data potřebuješ právě jednu firmu, kterou vlastníš.');
            }
            $created = $demo->prepare($owned[0]->companyId, $userId);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $company = DemoAccount::COMPANY_NAME;
        $this->info($created ? "Ukázková data připravena ve firmě {$company}." : "Firma {$company} už ukázkové termíny na dnešek má.");

        return self::SUCCESS;
    }
}
