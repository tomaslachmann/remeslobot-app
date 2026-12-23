<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeTemplateWording\ProposeTemplateWordingTool;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Proposals\Commands\SetTemplateWording\SetTemplateWordingCommand;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Domain\Rooms\Outbound\TemplateWordings\SetTemplateWording;
use App\Domain\Rooms\Outbound\TemplateWordings\TemplateWordings;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/*
 * Tón šablon jako data firmy (#56): Bára šablonu převede do tónu řemeslníka jednou nástrojem `propose_template_wording`,
 * řemeslník vidí celé znění na kartě a platit začne až po souhlasu (`set_template_wording` → `SetTemplateWording`).
 * Za běhu kód do schváleného znění jen dosazuje hodnoty z tvrzení (`QuoteFollowUpTest`).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | volání bez `text` | výpis šablon se zněním: výchozí, po souhlasu i schválené; karta žádná |
 * | znění se stejnými zástupnými místy | karta s celým zněním; uloží se až po souhlasu; událost bez textu |
 * | karta odmítnutá | znění se neuloží |
 * | prázdné znění | karta „vrátit k původnímu“; po souhlasu řádek zmizí |
 * | chybí, přebývá nebo je přehozené zástupné místo; osamělá závorka; řídicí znak; přes 600 znaků; číslice; odkaz slovy | karta nevznikne a model ví proč |
 * | znění, které už chodí (i prázdné bez schváleného) | karta nevznikne; čekající s jiným zněním se stáhne |
 * | šablona bez vlastního znění, neznámá šablona | karta nevznikne |
 * | výchozí vzor má po změně kódu jiná zástupná místa | schválené znění neplatí, chodí výchozí |
 * | znění jedné firmy | druhá firma ho nevidí a má výchozí |
 */

uses(CleanDatabase::class);

const WORDING_INFORMAL = 'Připomínám {quote}{validity}. Když k ní máš otázky, napiš mi. Najdeš ji tady a můžeš ji tam rovnou přijmout: {link}';

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    $this->call = function (array $input): array {
        $model = TradesmanTurns::ask($this->scene, 'Zákazníkům tykám.', [Reply::withToolCall(ProposeTemplateWordingTool::NAME, $input, id: 'call_wording'), Reply::withText('Máš to na kartě.')]);
        Turns::drainEvents();

        return ReplyTurns::results($model)[0];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetTemplateWordingCommand::NAME])->orderBy('created_at', 'desc')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());
    $this->stored = fn (): ?string => CompanyContext::run($this->scene->company->id, fn () => app(TemplateWordings::class)->approved(new QuoteFollowUpTemplate));
    $this->answer = function (string $decision): void {
        $card = collect(($this->cards)())->firstWhere('outcome', null) ?? throw new LogicException('Chybí čekající karta.');
        Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => $decision]);
        Turns::drainEvents();
    };
    $this->listed = fn (): array => json_decode(($this->call)([])[0], true)['templates'];
});

afterEach(fn () => Turns::repairInserts());

it('„zákazníkům tykám“: výpis s výchozím zněním, karta s celým zněním, po souhlasu platí a výpis ho nese', function () {
    $default = (new QuoteFollowUpTemplate)->pattern();
    $samples = ['quote' => 'nabídku na 12 500 Kč', 'validity' => ', která platí do 31. března', 'link' => '[odkaz do portálu]'];
    $before = ($this->listed)();
    $tone = json_decode(($this->call)([])[0], true)['tone'];

    [, $error] = ($this->call)(['template_id' => QuoteFollowUpTemplate::NAME, 'text' => ' '.WORDING_INFORMAL.' ']);
    [$card] = ($this->cards)();
    $pending = ($this->stored)();
    ($this->answer)('approve');

    expect($before)->toBe([['template_id' => QuoteFollowUpTemplate::NAME, 'about' => 'připomenutí nabídky', 'default' => $default, 'samples' => $samples]])
        ->and($error)->toBeFalse()
        ->and($card['payload']['text'])->toBe('Psát zákazníkům připomenutí nabídky takhle? „Připomínám nabídku na 12 500 Kč, která platí do 31. března. Když k ní máš otázky, napiš mi. Najdeš ji tady a můžeš ji tam rovnou přijmout: [odkaz do portálu]“ Údaje v ukázce jsou jen příklad, zpráva ponese skutečné.')
        ->and($tone)->toContain('Zákazníkovi vykáš.')
        ->and($card['payload']['command'])->toEqual(['type' => SetTemplateWordingCommand::NAME, 'input' => ['template' => QuoteFollowUpTemplate::NAME, 'text' => WORDING_INFORMAL]])
        ->and($pending)->toBeNull()
        ->and(($this->stored)())->toBe(WORDING_INFORMAL)
        ->and(($this->listed)())->toBe([['template_id' => QuoteFollowUpTemplate::NAME, 'about' => 'připomenutí nabídky', 'default' => $default, 'samples' => $samples, 'approved' => WORDING_INFORMAL]])
        ->and(array_column(CompanyActions::events($this->scene->company, 'template_wording.changed'), 'payload'))->toEqual([['template' => QuoteFollowUpTemplate::NAME, 'approved' => true]]);
});

it('odmítnutá karta znění neuloží', function () {
    ($this->call)(['template_id' => QuoteFollowUpTemplate::NAME, 'text' => WORDING_INFORMAL]);

    ($this->answer)('decline');

    expect(($this->stored)())->toBeNull()
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Declined->value);
});

it('prázdné znění vrátí šablonu k výchozímu; stejné znění podruhé událost nepřidá', function () {
    $set = fn (string $text) => CompanyActions::run($this->scene->company, new SetTemplateWording(QuoteFollowUpTemplate::NAME, $text));
    expect($set(WORDING_INFORMAL)->ok())->toBeTrue()->and($set(WORDING_INFORMAL)->ok())->toBeTrue();

    [, $error] = ($this->call)(['template_id' => QuoteFollowUpTemplate::NAME, 'text' => '']);
    $card = ($this->cards)()[0];
    ($this->answer)('approve');

    expect($error)->toBeFalse()
        ->and($card['payload']['text'])->toBe('Vrátit připomenutí nabídky zákazníkům k původnímu znění?')
        ->and(($this->stored)())->toBeNull()
        ->and($set('')->ok())->toBeTrue()
        ->and(array_column(CompanyActions::events($this->scene->company, 'template_wording.changed'), 'payload'))
        ->toEqual([['template' => QuoteFollowUpTemplate::NAME, 'approved' => true], ['template' => QuoteFollowUpTemplate::NAME, 'approved' => false]]);
});

it('znění s jinou stavbou kartu nezaloží a akce ho odmítne', function (string $text) {
    [$said, $error] = ($this->call)(['template_id' => QuoteFollowUpTemplate::NAME, 'text' => $text]);
    $direct = CompanyActions::run($this->scene->company, new SetTemplateWording(QuoteFollowUpTemplate::NAME, $text));

    expect($error)->toBeTrue()->and($said)->not->toBe('')
        ->and(($this->cards)())->toBe([])
        ->and($direct->ok())->toBeFalse()->and($direct->data['code'] ?? null)->toBe('invalid_wording')
        ->and(($this->stored)())->toBeNull();
})->with([
    'chybí zástupné místo' => ['Připomínám {quote}{validity}. Když k ní máš otázky, napiš mi.'],
    'zástupné místo dvakrát' => [WORDING_INFORMAL.' {link}'],
    'přehozené pořadí' => ['Tady: {link}. Připomínám {quote}{validity}.'],
    'cizí zástupné místo' => [WORDING_INFORMAL.' {price}'],
    'osamělá závorka' => [WORDING_INFORMAL.' }'],
    'řídicí znak' => [WORDING_INFORMAL."\x07"],
    'o znak přes strop' => [WORDING_INFORMAL.str_repeat('a', 601 - mb_strlen(WORDING_INFORMAL))],
    'pevná částka' => [WORDING_INFORMAL.' Teď o 500 Kč levněji.'],
    'pevné datum' => [WORDING_INFORMAL.' Sleva platí do 5. ledna.'],
    'odkaz slovy' => [WORDING_INFORMAL.' Je to [odkaz do portálu].'],
]);

it('znění delší než jméno projde až po strop 600 znaků', function (int $length) {
    $text = WORDING_INFORMAL.str_repeat('a', $length - mb_strlen(WORDING_INFORMAL));

    expect(CompanyActions::run($this->scene->company, new SetTemplateWording(QuoteFollowUpTemplate::NAME, $text))->ok())->toBeTrue()
        ->and(($this->stored)())->toBe($text);
})->with([121, 600]);

it('znění, které už chodí, kartu nezaloží; čekající kartu s jiným zněním stáhne', function () {
    $default = (string) (new QuoteFollowUpTemplate)->pattern();
    [, $empty] = ($this->call)(['template_id' => QuoteFollowUpTemplate::NAME, 'text' => '']);
    [, $same] = ($this->call)(['template_id' => QuoteFollowUpTemplate::NAME, 'text' => $default]);
    $none = ($this->cards)();

    ($this->call)(['template_id' => QuoteFollowUpTemplate::NAME, 'text' => WORDING_INFORMAL]);
    [$said, $error] = ($this->call)(['template_id' => QuoteFollowUpTemplate::NAME, 'text' => '']);

    expect([$empty, $same])->toBe([true, true])
        ->and($none)->toBe([])
        ->and($error)->toBeFalse()->and($said)->toStartWith('Tohle znění už zákazníkům chodí')
        ->and(array_column(($this->cards)(), 'outcome'))->toBe([SettlementOutcome::Withdrawn->value])
        ->and(($this->stored)())->toBeNull();
});

it('šablona bez vlastního znění a neznámá šablona kartu nezaloží', function (string $template, string $code) {
    [$said, $error] = ($this->call)(['template_id' => $template, 'text' => 'Ozvu se ti.']);
    $direct = CompanyActions::run($this->scene->company, new SetTemplateWording($template, 'Ozvu se ti.'));

    expect($error)->toBeTrue()->and($said)->toStartWith('Nic se nenavrhlo: ')
        ->and(($this->cards)())->toBe([])
        ->and($direct->data['code'] ?? null)->toBe($code);
})->with(['bez znění firmy' => ['handoff', 'wording_not_supported'], 'neznámá' => ['no_such_template', 'unknown_template']]);

it('schválené znění, jehož zástupná místa po změně výchozího vzoru nesedí, neplatí a chodí výchozí', function () {
    expect(CompanyActions::run($this->scene->company, new SetTemplateWording(QuoteFollowUpTemplate::NAME, WORDING_INFORMAL))->ok())->toBeTrue();
    $changed = new readonly class extends MessageTemplate
    {
        public function name(): string
        {
            return QuoteFollowUpTemplate::NAME;
        }

        public function area(): ?string
        {
            return null;
        }

        public function pattern(): string
        {
            return 'Připomínám {offer}.';
        }

        public function slots(TemplateClaims $claims, AssistantPersona $persona): array
        {
            return ['offer' => 'nabídku'];
        }

        public function text(TemplateClaims $claims, AssistantPersona $persona): string
        {
            return self::fill($this->pattern(), $this->slots($claims, $persona));
        }
    };
    $company = $this->scene->company->id;

    expect(CompanyContext::run($company, fn (): string => app(TemplateWordings::class)->text($changed, new TemplateClaims, app(CustomerPersonas::class)->of($company))))->toBe('Připomínám nabídku.')
        ->and(($this->stored)())->toBe(WORDING_INFORMAL);
});

it('znění jedné firmy druhá nevidí a má výchozí', function () {
    $other = Companies::create('Jiná firma');
    expect(CompanyActions::run($this->scene->company, new SetTemplateWording(QuoteFollowUpTemplate::NAME, WORDING_INFORMAL))->ok())->toBeTrue();

    expect(CompanyContext::run($other->id, fn () => [app(TemplateWordings::class)->approved(new QuoteFollowUpTemplate), DB::table('template_wordings')->count()]))->toBe([null, 0])
        ->and(($this->stored)())->toBe(WORDING_INFORMAL);
});
