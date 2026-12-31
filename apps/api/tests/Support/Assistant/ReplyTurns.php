<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolResult;
use App\Domain\Ai\Usage;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKind;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\HandoffClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\SingleIdClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ReplyCustomer\WaitingReply\WaitingReplyStands;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\WaitingStep\WaitingStepNote;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use Closure;
use LogicException;
use Tests\Support\Rooms;

/** Odpovědi fake modelu a pohled na výsledky pro testy `reply_customer`. */
final class ReplyTurns
{
    public const string HANDOFF_TEXT = 'Tohle vám řekne řemeslník sám, napíšu mu to.';

    /** Šablona k odpovědi na kartě schválení (#630), persona žena. */
    public const string PENDING_TEXT = 'Ráda to pro vás ověřím a ozvu se vám.';

    /** Důvod nálezu z {@see checkFinds()}; model dostane citaci i důvod. */
    public const string FINDING_REASON = 'nemá oporu';

    /**
     * Volání `reply_customer`; `$stands` je rozhodnutí modelu o čekající odpovědi ({@see WaitingReplyStands}), bez ní `null`.
     *
     * @param  list<array<string, mixed>>  $claims
     */
    public static function call(string $text, array $claims = [], string $id = 'call_reply', ?string $channel = null, ?bool $stands = null): Reply
    {
        return Reply::withToolCall(ReplyCustomerTool::NAME, ['text' => $text, 'claims' => self::modelClaims($claims), 'channel' => $channel, WaitingReplyStands::FIELD => $stands], id: $id);
    }

    /**
     * Vynucená odpověď (#1070): JSON podle schématu `reply_customer`, jak ho vrátí model, kterému tah zakázal
     * volat nástroje. Na jiné než vynucené volání selže, ať test pozná, že odpověď stojí na špatném místě.
     *
     * @param  list<array<string, mixed>>  $claims
     * @return Closure(Prompt): Reply
     */
    public static function forced(string $text, array $claims = []): Closure
    {
        return self::forcedOnly(Reply::withText(json_encode(['text' => $text, 'claims' => self::modelClaims($claims), 'channel' => null, WaitingReplyStands::FIELD => null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
    }

    /**
     * Fixtures používají interní názvy i v očekáváních uložených zpráv. Model posílá tato ID pod společným klíčem.
     *
     * @param  list<array<string, mixed>>  $claims
     * @return list<array<string, mixed>>
     */
    private static function modelClaims(array $claims): array
    {
        return array_map(static function (array $claim): array {
            $name = $claim['kind'] ?? null;
            // Neřečenou slevu posílá model jako 0, obě pole jsou povinná (#2444).
            if ($name === HandoffClaim::NAME) {
                $claim = [...$claim, 'requested_discount_bp' => $claim['requested_discount_bp'] ?? 0, 'requested_discount_amount' => $claim['requested_discount_amount'] ?? 0];
            }
            $kind = is_string($name) ? app(ClaimKinds::class)->find($name) : null;
            $key = $kind instanceof SingleIdClaim ? $kind->idKey() : null;
            if ($key !== null && array_key_exists($key, $claim)) {
                $id = $claim[$key];
                unset($claim[$key]);
                $claim['id'] = $id;
            }

            return $claim;
        }, $claims);
    }

    /** Hlídač rozhodne mlčet (`stay_silent`, #1094): tím tah watcher skončí bez dalšího volání modelu. */
    public static function silent(string $reason = 'nothing_new'): Reply
    {
        return Reply::withToolCall(StaySilentTool::NAME, ['reason' => $reason], id: 'call_silent');
    }

    /**
     * Vynucené rozhodnutí Hlídače (#1094): JSON podle schématu `stay_silent`, jak ho vrátí model, kterému tah
     * zakázal volat nástroje. Na jiné než vynucené volání selže.
     *
     * @return Closure(Prompt): Reply
     */
    public static function forcedSilence(string $reason): Closure
    {
        return self::forcedOnly(Reply::withText(json_encode(['reason' => $reason], JSON_THROW_ON_ERROR)));
    }

    /**
     * Vynucená odpověď mimo schéma (#1070): volání selže, neopakuje se a tah skončí zálohou, jako by se
     * nevynucovalo. Pro testy, které po textu bez nástroje v zákaznickém tahu hlídají zálohu; s `$usage`
     * pro testy útraty.
     *
     * @return Closure(Prompt): Reply
     */
    public static function forcedFails(?Usage $usage = null): Closure
    {
        return self::forcedOnly(Reply::withText('Tohle není JSON.', $usage));
    }

    /**
     * Vynucená odpověď mimo schéma pro tah v režimu `$mode`, jen když ho jádro vynutí: režim odpovídá zákazníkovi
     * přes `reply_customer` (zákazník i testovací hovor). Ostatním režimům nic nepřidá, takže kdyby je jádro
     * vynutilo, scénář modelu dojde a test spadne.
     *
     * @return list<Closure(Prompt): Reply>
     */
    public static function forcedFailsFor(AssistantMode $mode): array
    {
        return app(TurnModes::class)->of($mode)->answerTool() === ReplyCustomerTool::NAME ? [self::forcedFails()] : [];
    }

    /** @return Closure(Prompt): Reply */
    private static function forcedOnly(Reply $reply): Closure
    {
        return function (Prompt $prompt) use ($reply): Reply {
            if ($prompt->outputSchema === null) {
                throw new LogicException('Vynucená odpověď v testu přišla na volání, které vynucené není.');
            }

            return $reply;
        };
    }

    public static function checkPasses(): Reply
    {
        return Reply::withText(json_encode(['checked' => []], JSON_THROW_ON_ERROR));
    }

    /**
     * Verdikt kontroly s nálezem o penězích ke každé citaci (#1208): platí rovnou, druhé volání nepřijde (#2381).
     *
     * @return Closure(Prompt): Reply
     */
    public static function checkFinds(string ...$quotes): Closure
    {
        return self::verdict(array_map(fn (string $quote): array => self::finding($quote), $quotes));
    }

    /**
     * Verdikt s nálezem mimo peníze: kontrola se po něm zeptá ještě jednou (#2381), test proto připraví i druhý verdikt.
     *
     * @return Closure(Prompt): Reply
     */
    public static function checkDoubts(string ...$quotes): Closure
    {
        return self::verdict(array_map(fn (string $quote): array => self::finding($quote, aboutMoney: false), $quotes));
    }

    /**
     * Další odpověď po nálezu, když by opakování kontroly nález nepotvrdilo (#2381): kontrole projde, jinak je to `$next`.
     * Test „neodejde“ tak nezakryje, že se kontrola zeptala znovu.
     *
     * @return Closure(Prompt): Reply
     */
    public static function repeatWouldPass(Reply $next): Closure
    {
        return fn (Prompt $prompt): Reply => $prompt->outputSchema?->name === 'claim_check' ? self::checkPasses() : $next;
    }

    /** Místo s nálezem ve tvaru schématu kontroly. @return array{quote: string, reason: string, is_finding: true, about_money: bool} */
    public static function finding(string $quote, string $reason = self::FINDING_REASON, bool $aboutMoney = true): array
    {
        return ['quote' => $quote, 'reason' => $reason, 'is_finding' => true, 'about_money' => $aboutMoney];
    }

    /**
     * Verdikt s místy `$checked`. Pole, která si druh kontroly přidal ({@see CheckKind::placeFields()}), doplní podle
     * schématu volání: kód je nečte a test je nemusí znát.
     *
     * @param  list<array<string, mixed>>  $checked  posouzená místa
     * @return Closure(Prompt): Reply
     */
    public static function verdict(array $checked): Closure
    {
        return function (Prompt $prompt) use ($checked): Reply {
            $schema = json_decode((string) $prompt->outputSchema?->schema, true, flags: JSON_THROW_ON_ERROR);
            $empty = array_map(fn (array $field): string|bool => $field['type'] === 'boolean' ? false : '', $schema['properties']['checked']['items']['properties']);

            return Reply::withText(json_encode(['checked' => array_map(fn (array $place): array => [...$empty, ...$place], $checked)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        };
    }

    /**
     * Verdikt volání stranou nad slovy řemeslníka u přesunů termínů (`SpokenAbout`, #1611): řekl něco o všech zákaznících
     * najednou (`$all`), jinak o termínech karty s pořadím `$named` (od 1); bez nich „o nikom nic neřekl“.
     */
    public static function spokenAbout(bool $all = false, int ...$named): Reply
    {
        $moves = array_map(fn (int $n): array => ['n' => $n, 'reason' => 'verdikt z testu', 'said_himself' => in_array($n, $named, true)], range(1, MoveAppointmentsCommand::MAX_ITEMS));

        return Reply::withText(json_encode(['about_all' => ['reason' => 'verdikt z testu', 'said_himself' => $all], 'moves' => $moves], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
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
    public static function checkCalls(FakeModel $model, string $purpose = CustomerReplyCheck::NAME): array
    {
        return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === $purpose));
    }

    /** Celé systémové instrukce kontroly. Zpráva s kontrolovaným textem a podklady se do nich nepočítá. */
    public static function checkInstructions(Prompt $check): string
    {
        $parts = array_column($check->stablePrefix, 'text');
        if ($check->system !== '') {
            $parts[] = $check->system;
        }

        return implode("\n", $parts);
    }

    /**
     * Výsledky nástrojů, které první kontrola odpovědi dostala jako podklad, v pořadí tahu (#137).
     *
     * @return list<array{string, string|array<string, mixed>}> jméno nástroje a údaje výsledku (bez údajů jeho text)
     */
    public static function checkedResults(FakeModel $model): array
    {
        $facts = array_filter(self::checkInput(self::checkCalls($model)[0])['facts'], fn (array $fact): bool => $fact['kind'] === ClaimCheck::TOOL_RESULT);

        return array_values(array_map(fn (array $fact): array => [$fact['content']['tool'], $fact['content']['result']], $facts));
    }

    /**
     * Zakázky, kterých se výsledky z {@see checkedResults()} týkají; `null` u výsledku bez zakázky.
     *
     * @return list<?string>
     */
    public static function checkedJobs(FakeModel $model): array
    {
        $facts = array_filter(self::checkInput(self::checkCalls($model)[0])['facts'], fn (array $fact): bool => $fact['kind'] === ClaimCheck::TOOL_RESULT);

        return array_values(array_map(fn (array $fact): ?string => $fact['content'][ClaimCheck::JOB_TITLE] ?? null, $facts));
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

    /** Text výsledku posledního volání nástroje v promptu: odvozený fake z něj bere id, které model opravdu dostal. */
    public static function lastResult(Prompt $prompt): string
    {
        foreach (array_reverse($prompt->messages) as $message) {
            foreach (array_reverse($message->content) as $block) {
                if ($block instanceof ToolResult) {
                    return $block->text();
                }
            }
        }

        throw new LogicException('V promptu není výsledek nástroje.');
    }

    /**
     * Text výsledku bez věty o čekajícím kroku s id karty ({@see WaitingStepNote}, #1714): id je náhodné, větu hlídají
     * `WaitingStepNoteTest` a `ToolMemoryCardMarkerTest`, ostatní testy výsledků se jí nedotýkají.
     */
    public static function withoutCardId(string $text): string
    {
        $waiting = implode('|', array_map(fn (string $sentence) => preg_quote($sentence, '~'), [WaitingStepNote::BY_WORD, WaitingStepNote::IN_PHONE, WaitingStepNote::IN_PHONE_AFTER_YES]));

        return preg_replace('~ (?:'.$waiting.') '.str_replace('%s', '[0-9a-f-]{36}', preg_quote(ToolOutcome::CARD_ID, '~')).'(?=\n\n|$)~u', '', $text) ?? $text;
    }

    /**
     * Výsledky volání nástrojů, jak je dostal model v posledním volání tahu (kontrolní volání je samostatné); bez věty
     * o id čekající karty ({@see withoutCardId()}).
     *
     * @return list<array{string, bool}> text a jestli je to chyba
     */
    public static function results(FakeModel $model): array
    {
        return array_map(fn (ToolResult $result) => [self::withoutCardId($result->content), $result->isError], self::toolResults($model));
    }

    /** Výsledek musí v historii tahu patřit právě jednomu volání s tímto id. */
    public static function toolResult(FakeModel $model, string $callId): ToolResult
    {
        return collect(self::toolResults($model))->sole('toolCallId', '===', $callId);
    }

    /**
     * Všechny výsledky v posledním promptu tahu, jak je četl model. Pozor, `content` tu na rozdíl od aplikace znamená
     * plný text i s poznámkami ({@see ToolResult::text()}) a `notes` jsou prázdné; kdo zkouší původ poznámek, bere
     * výsledek přímo z promptu.
     *
     * @return list<ToolResult>
     */
    public static function toolResults(FakeModel $model): array
    {
        $prompts = array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN);
        $results = [];

        foreach ($prompts[array_key_last($prompts)]->messages as $message) {
            foreach ($message->content as $block) {
                if ($block instanceof ToolResult) {
                    $results[] = new ToolResult($block->toolCallId, $block->text(), $block->isError);
                }
            }
        }

        return $results;
    }
}
