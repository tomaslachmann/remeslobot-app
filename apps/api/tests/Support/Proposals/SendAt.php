<?php

namespace Tests\Support\Proposals;

use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SendTimeOffer;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Proposals;
use UnexpectedValueException;

/** Souhlas s kartou tak, jak ho nabízí tlačítka (#2550): „Poslat hned“, nebo odklad s časem. */
final class SendAt
{
    /**
     * „Poslat hned“; u karty, po které zákazníkovi nic nejde, prostý souhlas.
     *
     * @return array<string, mixed>
     */
    public static function now(Company $company, string $proposalId): array
    {
        return self::chosen($company, $proposalId, false);
    }

    /**
     * Odklad na začátek doby zpráv; selže, když ho karta nenabízí.
     *
     * @return array<string, mixed>
     */
    public static function later(Company $company, string $proposalId): array
    {
        return self::chosen($company, $proposalId, true);
    }

    /**
     * Odpověď testu, jak by ji poslal telefon: prostý souhlas s kartou, po které odejde zpráva zákazníkovi, je „Poslat hned“,
     * ať test nezávisí na tom, kolik je hodin. Jiná odpověď a karta, kterou firma nemá, beze změny.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    public static function tapped(Company $company, string $proposalId, array $answer): array
    {
        $proposal = $answer === ['decision' => 'approve'] ? CompanyContext::run($company->id, fn (): ?Proposal => Proposal::query()->find($proposalId)) : null;
        $now = [...$answer, SendTimeOffer::ANSWER => SendTimeOffer::NOW];

        return $proposal !== null && in_array($now, self::offered($company, $proposal), true) ? $now : $answer;
    }

    /** @return array<string, mixed> */
    public static function chosen(Company $company, string $proposalId, bool $later): array
    {
        $proposal = Proposals::load($company, $proposalId);
        foreach (self::offered($company, $proposal) as $answer) {
            $at = $answer[SendTimeOffer::ANSWER] ?? SendTimeOffer::NOW;
            if ($answer['decision'] === 'approve' && ! isset($answer['crossings']) && ($at !== SendTimeOffer::NOW) === $later) {
                return $answer;
            }
        }

        throw new UnexpectedValueException($later ? 'Karta odklad nenabízí.' : 'Karta souhlas nenabízí.');
    }

    /** @return list<array<string, mixed>> */
    public static function offered(Company $company, Proposal $proposal): array
    {
        return CompanyContext::run($company->id, fn (): array => app(ProposalTypes::class)->get($proposal->type)->answerOptions($proposal)->choices);
    }
}
