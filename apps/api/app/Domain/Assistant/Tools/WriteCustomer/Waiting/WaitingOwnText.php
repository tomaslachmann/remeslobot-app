<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\Waiting;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\Resend\UndeliveredResend;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Assistant\WaitingStep\WaitingStepNote;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;

/**
 * Vlastní zpráva Báry, která v místnosti zákazníka čeká na ano řemeslníka z dřívějšího tahu, zastaví každou další (#2064,
 * review #2172 kolo 3 S1): po „ukaž mi to nejdřív“ a pak „radši v devět“ by jinak nová zpráva odešla hned a stará s osmou
 * by zůstala ke schválení. Platí bez ohledu na dohodu, režim i cestu: ptá se jí nový text ({@see WriteCustomerTool}) i nedoručená
 * zpráva jiným kanálem ({@see UndeliveredResend}), obě přes {@see refusal()}. Druhé volání v témž tahu hlídá modul psaní.
 *
 * Model dostane fakt: co čeká, na co a id, kterým to vyřídí (jeho odpověď, nebo stažení); potom další zpráva projde.
 */
final readonly class WaitingOwnText
{
    /** `%1$s` je znění čekající zprávy, `%2$s` na co čeká ({@see WaitingStepNote::sentence()}), `%3$s` id. TODO(#746): bez evalu. */
    public const string WAITS = 'Nic neodešlo. Tomuhle zákazníkovi už je připravená zpráva „%1$s“ a ta ještě neodešla. %2$s Dokud se nevyřídí, další zpráva mu neodejde. %3$s';

    /**
     * Proč zpráva příjemci `$target` neodejde ani se nepřipraví: pojistky a dohoda modulu psaní `$writing`, pak čekající
     * zpráva; `null`, když smí. Čte ve firmě tahu.
     *
     * @param  array{room_id: string, person_id: ?string, job_id: ?string}  $target
     */
    public function refusal(CustomerWriting $writing, ToolCall $call, ToolRun $run, array $target, ?string $topic): ?string
    {
        return $writing->refusal($call, $run, $target, $topic) ?? $this->waiting($target['room_id']);
    }

    /** Fakt o nejstarší čekající vlastní zprávě v místnosti `$room` (i v místnostech s ní sloučených), nebo `null`. */
    private function waiting(string $room): ?string
    {
        $card = RoomSubject::openIn($room)->where('payload->command->type', CustomerReplyCommand::NAME)
            ->where('payload->command->input->content', OwnTextReply::NAME)->orderBy('created_at')->orderBy('id')->first();
        if ($card === null) {
            return null;
        }
        /** @var array{command: array{input: array{reply: array{text: string}}}} $payload tvar hlídá {@see OwnTextReply::validate()} */
        $payload = $card->payload;

        return sprintf(self::WAITS, $payload['command']['input']['reply']['text'], WaitingStepNote::sentence($card), sprintf(ToolOutcome::CARD_ID, $card->id));
    }
}
