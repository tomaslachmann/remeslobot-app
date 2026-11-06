<?php

namespace App\Console\Commands;

use App\Domain\Company\MembershipRole;
use App\Domain\Demo\DemoData;
use App\Domain\Users\Methods\Phone\PhoneNumbers;
use App\Domain\Users\Profile;
use App\Support\Tenancy\UserContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DemoSeedCommand extends Command
{
    protected $signature = 'demo:seed {--phone= : Ověřený telefon uživatele, který vlastní ukázkovou firmu}';

    protected $description = 'Přidá ukázkové zákazníky, zakázky, termíny a ceník do místní vývojové firmy.';

    public function handle(DemoData $demo): int
    {
        if (! app()->environment('local')) {
            $this->error('demo:seed je dostupné jen v APP_ENV=local.');

            return self::FAILURE;
        }
        if (Config::string('sms.driver') !== 'fake') {
            $this->error('Pro ukázková data nastav SMS_DRIVER=fake.');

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
            $company = $owned[0];
            $created = $demo->seed($company->companyId, $userId);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($created ? "Ukázková data připravena ve firmě {$company->name}." : "Firma {$company->name} už ukázkové termíny na dnešek má.");

        return self::SUCCESS;
    }
}
