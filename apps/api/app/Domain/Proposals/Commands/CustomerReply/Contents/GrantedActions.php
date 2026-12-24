<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;

/** Akce obsahu odpovědi, o kterých rozhoduje dohoda ({@see GrantedContent}, #2288), pro příkaz {@see CustomerReplyCommand}. */
final class GrantedActions
{
    /**
     * @param  array<string, mixed>  $input  ověřený vstup příkazu
     * @return list<Action> prázdné u obsahu, který před zprávou žádnou akci neprovádí
     */
    public static function of(array $input): array
    {
        /** @var array{reply: array<string, mixed>} $input */
        $content = CustomerReplyCommand::content($input);

        return $content instanceof GrantedContent ? $content->grantedActions($input['reply']) : [];
    }

    /**
     * Provede je za řemeslníka, který kartu schválil, a vrátí odpověď, jak má odejít; odmítnutí = zpráva neodejde.
     *
     * @return array<string, mixed>|Result
     */
    public static function released(ApprovedCommand $command): array|Result
    {
        foreach (self::of($command->input) as $at => $action) {
            $done = app(Actions::class)->run(Actor::onBehalfOfTradesman($command->companyId, $command->approvedBy), $action, "{$command->idempotencyKey}:granted:{$at}");
            if (! $done->ok()) {
                return $done;
            }
        }

        /** @var array{reply: array<string, mixed>} $input */
        $input = $command->input;
        $content = CustomerReplyCommand::content($input);
        try {
            return $content instanceof GrantedContent ? $content->released($command, $input['reply']) : $input['reply'];
        } catch (Rejection $rejection) {
            return Result::rejected($rejection);
        }
    }
}
