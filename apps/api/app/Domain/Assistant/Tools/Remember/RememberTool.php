<?php

namespace App\Domain\Assistant\Tools\Remember;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubjects;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Memories\Actions\ForgetMemory;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\MemoryKind;
use App\Domain\Memories\MemoryOrigin;
use App\Support\Tenancy\CompanyContext;

/**
 * Zápisový nástroj `remember(subject, kind, text, affects_customer_or_money)` (#872, návrh §4.1):
 * Bára si zapamatuje drobnost, kterou jí řemeslník řekl, s původem `said` a k tomu, ke komu nebo
 * k čemu patří ({@see RememberSubjects}). Jen v rozhovoru s řemeslníkem: zákazník Báře nic
 * nenasadí, jeho slova jdou přes `relay_customer_note`.
 *
 * Co je drobnost a co se týká zákazníka nebo peněz, posoudí Bára a řekne to polem
 * `affects_customer_or_money`; kód směruje jen podle něj a text nečte (ADR 0041). Bez potvrzení
 * se pamatují jen drobnosti (K5). Co se týká zákazníka nebo peněz, se neuloží a Bára řemeslníkovi
 * po pravdě řekne, že si to zatím zapsat neumí (zakladatel 9. 11. 2026: „remember hned, dohody
 * s #261“).
 *
 * Obnovené volání vezme původní výsledek dřív, než cokoli hledá nebo zapisuje: když řemeslník
 * paměť mezitím nechal zapomenout ({@see ForgetMemory}), vstup příkazu je vyprázdněný a nový zápis
 * pod stejným klíčem by skončil jako cizí klíč (recenze #876).
 */
final readonly class RememberTool implements TurnTool
{
    public const string NAME = 'remember';

    /** TODO(#261): co se týká zákazníka nebo peněz, půjde jako návrh dohody (`propose_rule`). */
    public const string NOT_YET = 'Nic se neuložilo. Tohle se týká zákazníka nebo peněz a to si zatím zapsat neumíš. Řekni to řemeslníkovi po pravdě a neslibuj, že se tím budeš řídit.';

    public const string REMEMBERED = 'Zapamatováno.';

    private const string DESCRIPTION = 'Zapamatuješ si drobnost, kterou ti řemeslník řekl: fakt, jeho zvyk, nebo jeho slovo. '
        .'Řekni, ke komu nebo k čemu patří. Co mění, jak jednáš se zákazníkem, nebo jde o peníze, drobnost není: '
        .'pošli to s affects_customer_or_money true a podle výsledku to řemeslníkovi řekni.';

    public function __construct(private RememberSubjects $subjects) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'subject' => ['type' => 'string', 'enum' => $this->subjects->names(), 'description' => 'O kom nebo o čem to je: person o člověku (zvonit dvakrát, mají psa), job o zakázce (klíče jsou pod rohožkou), tradesman o řemeslníkovi, se kterým mluvíš (mezi 12 a 13 má klid), none když k ničemu z toho nepatří.'],
                'name' => ['type' => 'string', 'maxLength' => 120, 'description' => 'U person a job: celé jméno člověka nebo zákazníka zakázky v 1. pádě, nebo tolik z něj, kolik řemeslník řekl.'],
                'person_id' => ['type' => 'string', 'description' => 'ID člověka z předchozího výsledku s kandidáty.'],
                'job_id' => ['type' => 'string', 'description' => 'ID zakázky z předchozího výsledku, když jich má zákazník víc.'],
                'kind' => ['type' => 'string', 'enum' => array_column(MemoryKind::cases(), 'value'), 'description' => 'fact je fakt, preference je zvyk nebo přání, vocabulary je slovo, kterému řemeslník říká po svém (kolínko = přechodová lišta).'],
                'text' => ['type' => 'string', 'maxLength' => RememberMemory::MAX_TEXT_LENGTH, 'description' => 'Co si zapamatovat, jednou větou, aby dávala smysl i bez rozhovoru.'],
                'affects_customer_or_money' => ['type' => 'boolean', 'description' => 'true, když to mění, jak jednáš se zákazníkem, nebo jde o peníze (ceny, slevy, co komu slíbit nebo napsat). Fakt o člověku nebo zakázce je false. Když váháš, pošli true.'],
            ],
            'required' => ['subject', 'kind', 'text', 'affects_customer_or_money'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return RememberMemory::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Paměť vznikne jen s výslovným `false`; cokoli jiného se neuloží.
        if (($call->input['affects_customer_or_money'] ?? null) !== false) {
            return new ToolOutcome(self::NOT_YET);
        }
        $actions = app(Actions::class);
        $earlier = $actions->completed($run->actor(), RememberMemory::class, $run->idempotencyKey);
        if ($earlier !== null) {
            return self::outcome($earlier);
        }
        $subject = $this->subjects->find(self::text($call->input['subject'] ?? null));
        if ($subject === null) {
            return ToolOutcome::error('Neznámý subject. Nic se neuložilo.');
        }
        $subjectId = CompanyContext::run($run->turn->companyId, fn (): string|ToolOutcome|null => $subject->resolve($call, $run));
        if ($subjectId instanceof ToolOutcome) {
            return $subjectId;
        }

        return self::outcome($actions->run(
            $run->actor(),
            new RememberMemory($subject->name(), $subjectId, self::text($call->input['kind'] ?? null), self::text($call->input['text'] ?? null), MemoryOrigin::Said->value),
            $run->idempotencyKey,
        ));
    }

    /** Text je z výsledku akce, takže je po obnově stejný. */
    private static function outcome(Result $result): ToolOutcome
    {
        return ToolOutcome::fromAction($result, $result->ok() ? self::REMEMBERED : "Nic se neuložilo: {$result->reason}");
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
