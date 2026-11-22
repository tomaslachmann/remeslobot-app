<?php

namespace App\Domain\CustomerPortal\Steps;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\CustomerPortal\PortalLinks;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Kroky zákazníka nebo kontaktní osoby ze stránky portálu (#35): krok z registru ({@see PortalSteps})
 * podle jména ze skrytého pole, jako aktér z odkazu pod stropem zakázky odkazu ({@see PortalLinks::actor()}).
 * Předmět kroku hledá krok sám, jen u zakázky odkazu, nikdy podle zakázky ze vstupu. Verze je z vykreslené
 * stránky: předmět, který se mezitím změnil, skončí konfliktem.
 *
 * Vrací `null`, když odkaz neplatí, krok neexistuje nebo předmět k zakázce odkazu nepatří; stránka pak
 * neřekne proč, stejně jako u neplatného odkazu.
 */
final readonly class PortalStepRequests
{
    public function __construct(private PortalLinks $links, private PortalSteps $steps) {}

    public function run(string $token, string $stepName, PortalStepInput $input): ?Result
    {
        $step = $this->steps->named($stepName);
        $link = $step === null || ! Str::isUuid($input->subject) ? null : $this->links->open($token);
        if ($step === null || $link === null) {
            return null;
        }

        // Aktér se čte pod RLS firmy odkazu; akci pak pustí `Actions::run` samo ve firmě aktéra.
        $actor = CompanyContext::run($link->company_id, fn (): Actor => $this->links->actor($link));

        return $step->run($actor, $link, $input);
    }
}
