<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\Reply;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\TestCase;

/** Odpověď na kartu větou přes `answer_card` (#1604, #1809): tah řemeslníka s fake modelem a co z odpovědi plyne. */
final class SentenceAnswers
{
    /**
     * Řemeslník píše aspoň sekundu po vzniku karet: na kartu ze stejné sekundy jako jeho zpráva odpovídat nemohl (#1854 S1)
     * a hodiny testu stojí.
     */
    public static function later(TestCase $test): void
    {
        $test->travel(1)->seconds();
    }

    /**
     * Řemeslník scény napíše `$text` ({@see self::later()}), Bára zavolá `$call` a krátce odpoví; konzumenti doběhnou.
     *
     * @return list<array{0: string, 1: bool}> výsledky nástrojů bez řádku o zbylých voláních
     */
    public static function turn(TestCase $test, Appointments $scene, string $text, Reply $call): array
    {
        self::later($test);
        $model = TradesmanTurns::ask($scene, $text, [$call, Reply::withText('Hotovo.')]);
        Turns::drainEvents();

        return array_map(fn (array $result) => [explode("\n\n", $result[0])[0], $result[1]], ReplyTurns::results($model));
    }

    /**
     * Příkaz, ke kterému karta po odpovědi vede (vyřízení podle druhu návrhu), stejně jako ho dostane exekutor.
     *
     * @return array{0: string|null, 1: array<string, mixed>|null}
     */
    public static function command(Company $company, string $card): array
    {
        $call = CompanyContext::run($company->id, function () use ($card) {
            $proposal = Proposal::query()->findOrFail($card);

            return app(ProposalTypes::class)->get($proposal->type)->settle($proposal)->command;
        });

        return [$call?->name, $call?->input];
    }
}
