<?php

namespace App\Console\Commands;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\MembershipRole;
use App\Domain\Demo\DemoAccount;
use App\Domain\Demo\DemoGuard;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Users\Methods\Phone\PhoneNumbers;
use App\Domain\Users\Profile;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Ukázková data místního vývojového účtu. Firmě doplní i výchozí dohody nové firmy ({@see DefaultAgreements}), které
 * dostala až registrace po jejich přidání (#2023, review S2): dohodu, kterou firma v oblasti už má, nepřepíše.
 */
final class DemoSeedCommand extends Command
{
    protected $signature = 'demo:seed {--phone= : Ověřený telefon uživatele, který vlastní ukázkovou firmu}';

    protected $description = 'Pojmenuje místní vývojový účet a firmu a přidá ukázkové zákazníky, zakázky, termíny a ceník.';

    public function handle(DemoAccount $demo, DefaultAgreements $defaults, RulesInEffect $rules, Actions $actions): int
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
            $this->agreeDefaults($defaults, $rules, $actions, Actor::onBehalfOfTradesman($owned[0]->companyId, $userId));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $company = DemoAccount::COMPANY_NAME;
        $this->info($created ? "Ukázková data připravena ve firmě {$company}." : "Firma {$company} už ukázkové termíny na dnešek má.");

        return self::SUCCESS;
    }

    /**
     * Výchozí dohody (všechny jsou pro celou firmu), které firma ještě nemá: oblast, ve které firma dohodu stejného druhu
     * má, zůstane, jak ji má, a opakovaný seed nic nezapíše.
     */
    private function agreeDefaults(DefaultAgreements $defaults, RulesInEffect $rules, Actions $actions, Actor $owner): void
    {
        $company = (string) $owner->companyId;
        foreach ($defaults->forNewCompany() as $agreement) {
            $agreed = CompanyContext::run($company, fn (): array => $rules->onScope($agreement->kind, $agreement->scopeType, $company));
            if (array_any($agreed, fn (RuleInEffect $rule): bool => AreaAgreements::topicOf($rule->params) === AreaAgreements::topicOf($agreement->params))) {
                continue;
            }
            $result = $actions->run($owner, $agreement);
            // Dohoda platná až od pozdějška (hodiny seedu před registrací) dohodu v oblasti taky znamená.
            if (! $result->ok() && $result->rejectionCode('') !== 'rule_conflict') {
                throw new RuntimeException('Výchozí dohodu se nepodařilo zapsat: '.$result->rejectionCode('neznámý důvod'));
            }
        }
    }
}
