<?php

namespace App\Domain\Assistant\Modes\Customer\Context;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\CustomerAgreements\CustomerAgreements;
use App\Domain\Assistant\Modes\Customer\Channels\ChannelInstructionsRegistry;
use App\Domain\Assistant\Modes\Customer\CustomerMode;
use App\Domain\Assistant\Modes\Customer\InFlight\CustomerInFlight;
use App\Domain\Assistant\Modes\ModeContext;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Rooms\Outbound\CustomerOutbox;

/**
 * Kontext režimu zákazník ({@see CustomerMode::context()}). Za firmou scénář (návrh §1.2, §2.2). Před subjektem věta o začátku
 * odpovědi, rozhodnutí zakladatele k #720: „Model ví a nezdraví“. Jen odpověď, kterou opravdu začne oznámení AI, nese větu
 * o něm; ostatní odpovědi nic takového nedostanou a pozdraví, když se to hodí. Text modelu kód nečte ani nemění (ADR 0041).
 * Za ní pokyny kanálu odpovědi ({@see ChannelInstructionsRegistry}, #1036), mimo cachovaný prefix sdílený všemi kanály.
 *
 * Před scénářem volné dohody řemeslníka pro všechny zákazníky, před subjektem dohody jen pro tohoto zákazníka
 * ({@see CustomerAgreements}, #1220); Hlídač je má ve složce, proto nejsou v popisu místnosti. Za subjektem, co zákazníkovi
 * právě odchází ({@see CustomerInFlight}, #1993), za poslední hranicí cache.
 */
final readonly class CustomerContext
{
    private const string OPENING = 'Před tvoji odpověď se v této zprávě sama přidá věta „%s“. Pozdrav i představení tedy zákazník dostane v ní, ty se v textu nezdrav, nepředstavuj a jdi rovnou k věci.';

    public function __construct(
        private CustomerOutbox $outbox,
        private Script $script,
        private ChannelInstructionsRegistry $channels,
        private CustomerAgreements $agreements,
        private CustomerInFlight $inFlight,
    ) {}

    public function of(AssistantTurn $turn, TurnInputs $inputs): ModeContext
    {
        $script = $this->script->for($turn->companyId, $inputs->personId, $inputs->last()->source, $turn->startedAt);
        $disclosure = $this->outbox->openingDisclosure($turn->subjectId, $inputs->last()->id);
        $channel = $this->channels->for($this->outbox->writtenReplyChannel($turn->subjectId, $inputs->last()->id));
        [$everyone, $customer] = $this->agreements->briefs($inputs->personId, $turn->startedAt, TurnClock::timezone());

        return new ModeContext(
            // Dohody pro všechny jsou stálé, scénář se mění s časem a zákazníkem: dohody stojí před ním kvůli prefixu cache.
            company: array_values(array_filter([$everyone, "Scénář:\n".$script->promptText()], 'is_string')),
            beforeSubject: array_values(array_filter([$disclosure === null ? null : sprintf(self::OPENING, $disclosure), $channel, $customer], 'is_string')),
            // Jediný prvek: `array_filter` z něj nechá seznam, `array_values` netřeba (phpstan).
            afterSubject: array_filter([$this->inFlight->of($turn, $inputs)], 'is_string'),
        );
    }
}
