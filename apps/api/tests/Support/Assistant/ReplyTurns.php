<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Company\Company;
use Tests\Support\Rooms;

/** Odpovědi fake modelu a pohled na výsledky pro testy `reply_customer`. */
final class ReplyTurns
{
    public const string HANDOFF_TEXT = 'Tohle vám řekne řemeslník sám, napíšu mu to.';

    /** Šablona k odpovědi na kartě schválení (#630), persona žena. */
    public const string PENDING_TEXT = 'Ráda to pro vás ověřím a ozvu se vám.';

    /** @param  list<array<string, mixed>>  $claims */
    public static function call(string $text, array $claims = [], string $id = 'call_reply'): Reply
    {
        return Reply::withToolCall(ReplyCustomerTool::NAME, ['text' => $text, 'claims' => $claims], id: $id);
    }

    public static function checkPasses(): Reply
    {
        return Reply::withText(json_encode(['unsupported_claims' => false, 'found' => []], JSON_THROW_ON_ERROR));
    }

    public static function checkFinds(string ...$found): Reply
    {
        return Reply::withText(json_encode(['unsupported_claims' => true, 'found' => $found], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public static function room(Company $company): string
    {
        return (string) Rooms::sms($company, '+420777123456', 'Potřebuju opravit baterii, co od vás potřebujete?')->roomId;
    }

    /** Text první zprávy volání modelu. */
    public static function firstMessage(Prompt $prompt): string
    {
        $block = $prompt->messages[0]->content[0];

        return $block instanceof Text ? $block->text : '';
    }

    /** @return list<Prompt> kontrolní volání modelu */
    public static function checkCalls(FakeModel $model): array
    {
        return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === CustomerReplyCheck::NAME));
    }

    /**
     * Co kontrolní volání dostalo (#854): `reply` je text Báry se zástupnými místy, `claims` tvrzení
     * ověřená kódem i s frázemi, `facts` podklady od kódu.
     *
     * @return array{reply: string, claims: list<array<string, mixed>>, facts: list<array<string, mixed>>}
     */
    public static function checkInput(Prompt $check): array
    {
        $text = self::firstMessage($check);

        return json_decode(substr($text, (int) strpos($text, '{')), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Tvrzení a za nimi podklady, jak je kontrolní volání dostalo, v jednom seznamu: testy hlídají
     * obsah, tvar hlídá {@see checkInput()}.
     *
     * @return list<array<string, mixed>>
     */
    public static function checkedClaims(Prompt $check): array
    {
        $input = self::checkInput($check);

        return [...$input['claims'], ...$input['facts']];
    }

    /**
     * Výsledky volání nástrojů, jak je dostal model v posledním volání tahu (kontrolní volání je samostatné).
     *
     * @return list<array{string, bool}> text a jestli je to chyba
     */
    public static function results(FakeModel $model): array
    {
        $prompts = array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN);
        $results = [];

        foreach ($prompts[array_key_last($prompts)]->messages as $message) {
            foreach ($message->content as $block) {
                if ($block instanceof ToolResult) {
                    $results[] = [$block->content, $block->isError];
                }
            }
        }

        return $results;
    }
}
