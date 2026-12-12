<?php

namespace App\Domain\Assistant\Tools\AnswerContactQuestion;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\ContactQuestions\ContactQuestionBrief;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Contacts\Actions\ResolveContactConflict;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Contacts;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;

/**
 * Zápisový nástroj `answer_contact_question(person_id, use_for_work)` (#1571, příběh 74): řemeslník odpoví na otázku,
 * kterou mu Bára položila ({@see ContactQuestionBrief}), jestli člověk ze soukromých kontaktů je pro práci. Zapíše
 * stejná akce jako `PUT /contacts/questions/{person}` ({@see ResolveContactConflict}) za vlastníka rozhovoru, nikdy
 * za jiného člena; pracovní znamená, že se jeho zprávy ukládají, soukromý, že ne. Rozhoduje řemeslník: zapíše jen
 * čekající otázku, bez ní nic. Kontakty parťák za uživatele zapíše rovnou (`FreeForUser`); jen v rozhovoru
 * s řemeslníkem, zákazník o kontaktech řemeslníka nic neví (`CustomerNever`).
 */
final readonly class AnswerContactQuestionTool implements TurnTool
{
    public const string NAME = 'answer_contact_question';

    /** TODO(#746): texty pro model bez evalu. */
    public const string WORK = 'Zapsáno: zprávy od něj jsou pracovní a ukládají se.';

    public const string PRIVATE = 'Zapsáno: je to soukromý kontakt, zprávy od něj se neukládají.';

    /** Důvod a čekající otázky vlastníka rozhovoru (prázdný seznam, když žádná nečeká). */
    public const string NOT_WRITTEN = 'Nic se nezapsalo: %s Čekající otázky: %s';

    public const string UNKNOWN_PERSON = 'Takového člověka mezi lidmi firmy nemáš.';

    /** Za důvodem, když otázka už nečeká: odpověď změní jen řemeslník v aplikaci ({@see SetContactPrivacy}). */
    public const string CHANGE_IN_APP = 'Jestli chce řemeslník už zapsanou odpověď změnit, změní ji v aplikaci u kontaktu.';

    private const string DESCRIPTION = 'Zapíše odpověď řemeslníka na otázku, jestli člověk, kterého má v telefonu jako soukromý kontakt a u firmy je zákazník, je pro práci. '
        .'use_for_work true = pracovní, jeho zprávy se ukládají; false = soukromý, jeho zprávy se neukládají. '
        .'Volej jen s odpovědí řemeslníka; když neodpověděl, nevolej a nerozhoduj za něj.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"person_id":{"type":"string","description":"ID nebo adresa people/… člověka z otázky."},'
        .'"use_for_work":{"type":"boolean","description":"true = pracovní, false = soukromý."}'
        .'},"required":["person_id","use_for_work"]}';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, self::SCHEMA);
    }

    public function riskType(): string
    {
        return ResolveContactConflict::class;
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
        $owner = ConversationOwner::of($run->turn);
        $work = ($call->input['use_for_work'] ?? null) === true;

        return CompanyContext::run($run->turn->companyId, fn (): ToolOutcome => UserContext::run($owner, function () use ($call, $run, $owner, $work): ToolOutcome {
            $person = PersonTargets::byId($call);
            $result = $person === null ? null : app(Actions::class)->run($run->actor(), new ResolveContactConflict($owner, $person->id, $work), $run->idempotencyKey);

            return $result?->ok() === true ? ToolOutcome::fromAction($result, $work ? self::WORK : self::PRIVATE) : self::notWritten($result);
        }));
    }

    /** Chyba s důvodem a čekajícími otázkami vlastníka rozhovoru, ať model pošle správného člověka, nebo nechá být. */
    private static function notWritten(?Result $result): ToolOutcome
    {
        $pending = ContactQuestionBrief::people(array_column(app(Contacts::class)->pendingQuestions(), 'person_id'));
        $reason = $result === null ? self::UNKNOWN_PERSON : $result->reason.(($result->data['code'] ?? null) === 'question_not_pending' ? ' '.self::CHANGE_IN_APP : '');
        $text = sprintf(self::NOT_WRITTEN, $reason, json_encode($pending, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $result === null ? ToolOutcome::error($text) : ToolOutcome::fromAction($result, $text);
    }
}
