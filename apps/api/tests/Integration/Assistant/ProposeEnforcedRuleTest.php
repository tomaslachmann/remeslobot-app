<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ProposeRule\KindParams;
use App\Domain\Assistant\Tools\ProposeRule\Learning\LearningOffer;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\ProposeRule\RuleScopes;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rules\Kinds\BriefingTime\BriefingTimeKind;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Zápis vynucené dohody větou (#260 b3) přes šev tahu s fake modelem: řemeslník řekne větu, Bára zavolá `propose_rule`
 * s druhem a parametry (`params`), kód je ověří a kanonickou větu karty složí druh. Dohoda vznikne až po „ano“.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Panu Novákovi sama nepiš o penězích“ (člověk, `forbids` a `money`) | karta „Sama nezahajuj zprávy o penězích.“ pro Nováka; po „ano“ zákaz s parametry |
 * | „Porady dělej v šest a v pět“ (`briefing_time`, celá firma) | karta „Poradu máme ráno v 6:00 a večer v 17:00.“; po „ano“ platí |
 * | zákaz na zakázce | karta pro zakázku |
 * | zrušení zákazu na zakázce (do #137 nefunguje, review #1426 S1) | karta nevznikne, Bára dostane proč |
 * | parametry, které druh nepřijme (bez `forbids`), žádné, nebo `params` jako text | karta nevznikne, Bára dostane proč |
 * | parametr jiného druhu (`morning` u `never_initiate`), parametry u volné věty | nepoužijí se, karta vznikne |
 * | platí zákaz peněz; zrušení zákazu peněz (i s `none`) | výpis s ID a pokyn nahradit |
 * | stejná dohoda už platí (zákaz peněz, čas porad); zrušení zákazu, který pro rozsah neplatí (žádný, jen jiné oblasti, jen na konkrétnějším rozsahu) | karta nevznikne, Bára dostane, že se nic nemění a karty zůstávají |
 * | stejná dohoda platí jen na firmě (parametry i volná věta), návrh pro člověka | karta |
 * | stejná dohoda s `supersedes`, nebo která ukončí odporující | karta, nebo výpis k nahrazení; ne „nic se nemění“ |
 * | zákaz čeká na kartě z téhož tahu, výjimka pro člověka | karta i pro výjimku |
 * | platí zákaz peněz; nový zákaz termínů nebo zákaz bez oblasti | karta, platí vedle sebe |
 * | platí zákaz peněz; „piš“ bez oblasti (i s `none`) | karta řekne „Ukončí dohodu …“, výpis ne |
 * | platí zákaz peněz; „piš“ bez oblasti, po „ano“ | zákaz peněz skončí, platí jen nová |
 * | platí zákaz peněz i termínů; „piš“ bez oblasti, po „ano“ | karta jmenuje oba, skončí oba |
 * | platí „o penězích psát můžeš“; zákaz bez oblasti, po „ano“ | zrušení peněz skončí |
 * | platí „nabídky připomínej“; zákaz peněz, po „ano“ | karta jmenuje výjimku a ta skončí |
 * | platí zákaz peněz; „nabídky ale připomínej“, pak znovu tentýž zákaz | výjimka platí vedle zákazu, nový zákaz nahradí starý a výjimku ukončí |
 * | platí zákaz bez oblasti i zákaz peněz; „piš“ nahradí zákaz bez oblasti | karta řekne nahrazení i ukončení, po „ano“ platí jen nová |
 * | karta „piš“ ukončí zákaz termínů, před „ano“ přibyl zákaz peněz | `rule_contradicted_changed`, oba zákazy platí |
 * | karta „piš“ ukončí zákaz peněz, ten před „ano“ zanikl | zápis projde |
 * | platí zákaz bez oblasti; „o penězích piš“ | karta bez ukončení, platí obě |
 * | nahrazení zákazu téže oblasti | karta řekne, co nahrazuje; po „ano“ platí jen nový |
 * | nahrazení zákazu jiné oblasti nebo odporující dohody (karta i zápis) | odmítnuté `supersede_unrelated` |
 * | „balíky pro účetní nepotřebuju“ | karta nahradí výchozí „chystej“; po „ano“ platí „nechystej“ |
 * | každá kombinace zákazu a zrušení s oblastí | kanonická věta doslova |
 * | nabídka z pozorování (`evidence`) u vynuceného druhu | karta nevznikne, Bára dostane proč |
 * | schéma nástroje | `params` s vlastnostmi obou druhů a pokynem doptat se; porady jen pro firmu s výchozími časy |
 * | dva druhy se stejným parametrem | `LogicException` |
 * | příkaz s `params`, které nejsou objekt | `invalid_payload` |
 *
 * Že model větu do parametrů převede správně a na nejasnou se zeptá, měří eval (TODO(#746)).
 */

// Vlastní migrace: soubor musí projít i jako první na čerstvé databázi (CI po částech).
uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    $company = $this->scene->company;
    // Řemeslník řekne `$said` a Bára zavolá `propose_rule` s `$input`.
    $this->call = function (string $said, array $input): void {
        TradesmanTurns::ask($this->scene, $said, [Reply::withToolCall(ProposeRuleTool::NAME, ['about_price_or_discount' => false, ...$input], id: 'call_rule'), Reply::withText('Potvrď to na kartě.')]);
        Turns::drainEvents();
    };
    // Odvozený fake: Bára navrhne `$input` bez supersedes, z výpisu platných dohod ve výsledku vezme id první a navrhne znovu s ním.
    $this->replace = function (string $said, array $input): void {
        $input = ['about_price_or_discount' => false, ...$input];
        TradesmanTurns::ask($this->scene, $said, [
            Reply::withToolCall(ProposeRuleTool::NAME, $input, id: 'call_rule'),
            fn (Prompt $prompt) => Reply::withToolCall(ProposeRuleTool::NAME, [...$input, 'supersedes' => Rules::listed(ReplyTurns::lastResult($prompt))[0]], id: 'call_rule_again'),
            Reply::withText('Potvrď to na kartě.'),
        ]);
        Turns::drainEvents();
    };
    // Karty dohod firmy.
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [AgreeRuleCommand::NAME])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'payload' => json_decode($card->payload, true)])->all());
    // „Ano“ k nejstarší kartě, která ještě čeká.
    $this->approve = function (): void {
        $waiting = array_find(($this->cards)(), fn (array $card): bool => $card['status'] === 'pending');
        Proposals::answer($this->scene->company, $this->scene->workerId, $waiting['id'], ['decision' => 'approve']);
        Turns::drainEvents();
    };
    // Tah rozhovoru s řemeslníkem pro volání mimo schéma vstupu.
    $this->turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    // Volání `propose_rule` přímo, mimo schéma vstupu.
    $this->defer = function (array $input): Deferral|ToolOutcome {
        $run = new ToolRun($this->turn, TurnKey::call($this->turn->id, 1, 0), Actor::assistantFor($this->scene->company->id, $this->scene->workerId));

        return app(ProposeRuleTool::class)->defer(new ToolCall('call_direct', ProposeRuleTool::NAME, json_encode(['about_price_or_discount' => false, ...$input], JSON_THROW_ON_ERROR)), $run);
    };
    // Zákaz peněz platný na celé firmě; vrátí ID verze.
    $this->moneyBan = fn (): string => Rules::id(Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']));
});

afterEach(fn () => Turns::repairInserts());

it('„Panu Novákovi sama nepiš o penězích“: karta s kanonickou větou, po „ano“ zákaz s parametry', function () {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');
    BlindFake::knows($novak, 'člověk z přípravy testu; Bára ho v rozhovoru najde přes search_records (ProposeRuleToolTest), tady ten krok test vynechává');

    ($this->call)('Panu Novákovi sama nepiš o penězích.', ['kind' => 'never_initiate', 'sentence' => 'Panu Novákovi sama nepiš o penězích.', 'scope' => 'person', 'scope_id' => $novak, 'params' => ['forbids' => true, 'topic' => 'money']]);
    $card = ($this->cards)()[0];
    ($this->approve)();
    $rule = Rules::inEffect($this->scene->company, 'never_initiate', Rules::customer($novak));

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „Sama nezahajuj zprávy o penězích.“ Platí pro: Jan Novák, +420 777 888 999.')
        ->and($card['payload']['command']['input']['params'])->toEqual(['forbids' => true, 'topic' => 'money'])
        ->and([$rule?->sentence, $rule?->params])->toEqual(['Sama nezahajuj zprávy o penězích.', ['forbids' => true, 'topic' => 'money']]);
});

it('„Porady dělej v šest a v pět“: čas porad pro celou firmu', function () {
    ($this->call)('Porady dělej v šest a v pět.', ['kind' => 'briefing_time', 'sentence' => 'Porady v šest a v pět.', 'scope' => 'company', 'params' => ['morning' => '06:00', 'evening' => '17:00']]);
    $card = ($this->cards)()[0];
    ($this->approve)();

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „Poradu máme ráno v 6:00 a večer v 17:00.“ Platí pro: celá firma.')
        ->and(Rules::inEffect($this->scene->company, 'briefing_time')?->params)->toEqual(['morning' => '06:00', 'evening' => '17:00']);
});

it('„Než zákazníkovi odpovíš, ukaž mi to“: karta nahradí výchozí dohodu a po „ano“ platí „napřed ukaž“ (#1446)', function () {
    Rules::agree($this->scene->company, 'customer_replies', 'company', null, Rules::COMPOSED, ['show_first' => false], origin: 'default');

    ($this->replace)('Než zákazníkovi odpovíš, ukaž mi to.', ['kind' => 'customer_replies', 'sentence' => 'Odpovědi mi napřed ukaž.', 'scope' => 'company', 'params' => ['show_first' => true]]);
    $cards = ($this->cards)();
    ($this->approve)();

    expect($cards)->toHaveCount(1)
        ->and($cards[0]['payload']['text'])->toBe('Mám se tím řídit? „Odpovědi zákazníkům mi napřed ukaž.“ Nahradí dohodu „Zákazníkům odpovídej rovnou, jen co potřebuje můj souhlas, mi napřed ukaž.“ Platí pro: celá firma.')
        ->and(Rules::inEffect($this->scene->company, 'customer_replies')?->params)->toBe(['show_first' => true]);
});

it('zákaz na zakázce jde navrhnout, zrušení zákazu na zakázce do #137 ne', function (bool $forbids, ?string $outcome) {
    $job = Jobs::create($this->scene->company, $this->scene->customerId);

    $result = ($this->defer)(['kind' => 'never_initiate', 'sentence' => 'Na té zakázce.', 'scope' => 'job', 'scope_id' => $job, 'params' => ['forbids' => $forbids]]);

    expect($result instanceof Deferral ? $result->summary : $result->text)->toStartWith($outcome);
})->with([
    'zákaz' => [true, 'Mám se tím řídit? „Sama nezahajuj zprávy.“ Platí pro: zakázka'],
    'zrušení' => [false, ProposeRuleTool::NOT_PROPOSED.'zrušení zákazu jen pro jednu zakázku zatím neumím'],
]);

it('parametry, které druh nepřijme, ani žádné kartu nezaloží a Bára dostane proč', function (array $params) {
    $outcome = ($this->defer)(['kind' => 'never_initiate', 'sentence' => 'Zákazníkům nepiš.', 'scope' => 'company', ...$params]);

    expect($outcome)->toBeInstanceOf(ToolOutcome::class)
        ->and($outcome->text)->toContain('forbids')
        ->and(($this->cards)())->toBe([]);
})->with([
    'bez forbids' => [['params' => ['topic' => 'money']]],
    'bez parametrů' => [[]],
    'params jako text' => [['params' => 'forbids']],
]);

it('parametr jiného druhu se nepoužije a volná věta parametry nedostane', function (array $input, ?array $params) {
    $outcome = ($this->defer)(['scope' => 'company', ...$input]);

    expect($outcome)->toBeInstanceOf(Deferral::class)
        ->and($outcome->command->input['params'] ?? null)->toBe($params);
})->with([
    'čas porady u zákazu' => [['kind' => 'never_initiate', 'sentence' => 'Nepiš.', 'params' => ['forbids' => true, 'morning' => '06:00', 'topic' => null]], ['forbids' => true]],
    'volná věta' => [['kind' => 'free', 'sentence' => 'Nabídky urguj po pěti dnech.', 'params' => ['forbids' => true]], null],
]);

it('platí zákaz peněz: výpis jen u dohody, kterou nová nahradit musí; odporující řekne karta', function (array $params, string $supersedes, string $expected) {
    $old = ($this->moneyBan)();

    $outcome = ($this->defer)(['kind' => 'never_initiate', 'sentence' => 'Nepiš.', 'scope' => 'company', 'params' => $params, 'supersedes' => $supersedes]);

    expect($outcome instanceof ToolOutcome ? [str_contains($outcome->text, $old), str_ends_with($outcome->text, ProposeRuleTool::SAME_SCOPE_SINGLE)] : $outcome->summary)
        ->toBe($expected === 'list' ? [true, true] : $expected);
})->with([
    'zrušení téže oblasti: nahradit' => [['forbids' => false, 'topic' => 'money'], '', 'list'],
    'zrušení téže oblasti s none: nahradit musí' => [['forbids' => false, 'topic' => 'money'], ProposeRuleTool::NO_REPLACEMENT, 'list'],
    'zákaz jiné oblasti: vedle sebe' => [['forbids' => true, 'topic' => 'appointments'], '', 'Mám se tím řídit? „Sama nezahajuj zprávy o termínech.“ Platí pro: celá firma.'],
    'zákaz bez oblasti: vedle sebe' => [['forbids' => true], '', 'Mám se tím řídit? „Sama nezahajuj zprávy.“ Platí pro: celá firma.'],
    '„piš“ bez oblasti: karta ukončí' => [['forbids' => false], '', 'Mám se tím řídit? „Zákazníkům psát můžeš.“ Ukončí dohodu „Sama nezahajuj zprávy o penězích.“ Platí pro: celá firma.'],
    '„piš“ bez oblasti s none: karta ukončí stejně' => [['forbids' => false], ProposeRuleTool::NO_REPLACEMENT, 'Mám se tím řídit? „Zákazníkům psát můžeš.“ Ukončí dohodu „Sama nezahajuj zprávy o penězích.“ Platí pro: celá firma.'],
]);

it('návrh, který by nic nezměnil, kartu nezaloží a Bára dostane, že se nic nemění a karty zůstávají', function (Closure $inEffect, array $input, string $reason) {
    $inEffect($this->scene->company);

    $outcome = ($this->defer)(['sentence' => 'Na nabídky nechtěj potvrzení.', 'scope' => 'company', ...$input]);

    expect($outcome)->toBeInstanceOf(ToolOutcome::class)
        ->and([$outcome->text, $outcome->isError])->toBe([sprintf(RuleScopes::NO_CHANGE, $reason), false])
        ->and($outcome->text)->toContain('Karty ke schválení proto zůstávají')
        ->and(($this->cards)())->toBe([]);
})->with([
    'stejný zákaz peněz' => [fn (Company $company) => Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']), ['kind' => 'never_initiate', 'params' => ['forbids' => true, 'topic' => 'money']], 'stejná dohoda už platí: „Sama nezahajuj zprávy o penězích.“'],
    'stejný čas porad' => [fn (Company $company) => Rules::agree($company, 'briefing_time', 'company', null, Rules::COMPOSED, ['morning' => '06:00', 'evening' => '17:00']), ['kind' => 'briefing_time', 'params' => ['morning' => '06:00', 'evening' => '17:00']], 'stejná dohoda už platí: „Poradu máme ráno v 6:00 a večer v 17:00.“'],
    'zrušení, žádný zákaz neplatí' => [fn () => null, ['kind' => 'never_initiate', 'params' => ['forbids' => false]], 'žádná dohoda, kterou by změnila, pro ten rozsah neplatí ani nečeká na kartě; stejně se chováš i bez ní'],
    'zrušení peněz, platí jen zákaz termínů' => [fn (Company $company) => Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'appointments']), ['kind' => 'never_initiate', 'params' => ['forbids' => false, 'topic' => 'money']], 'žádná dohoda, kterou by změnila, pro ten rozsah neplatí ani nečeká na kartě; stejně se chováš i bez ní'],
    // Uložená dohoda má oblast jako `topic`, vstup karty jako `area` (review #1804 L1).
    'totéž znovu: termíny jedná sama' => [fn (Company $company) => Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']), ['kind' => 'autonomy', 'params' => ['level' => 'act', 'area' => 'appointments']], 'stejná dohoda už platí: „Ve věcech o termínech jednej sama.“'],
    'zeptej se, žádná dohoda o samostatnosti' => [fn () => null, ['kind' => 'autonomy', 'params' => ['level' => 'ask', 'area' => 'appointments']], 'žádná dohoda, kterou by změnila, pro ten rozsah neplatí ani nečeká na kartě; stejně se chováš i bez ní'],
    'zeptej se o termínech, sama jen v penězích' => [fn (Company $company) => Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'topic' => 'money']), ['kind' => 'autonomy', 'params' => ['level' => 'ask', 'area' => 'appointments']], 'žádná dohoda, kterou by změnila, pro ten rozsah neplatí ani nečeká na kartě; stejně se chováš i bez ní'],
    'zeptej se o penězích, žádná dohoda o samostatnosti' => [fn () => null, ['kind' => 'autonomy', 'params' => ['level' => 'ask', 'area' => 'money']], 'žádná dohoda, kterou by změnila, pro ten rozsah neplatí ani nečeká na kartě; stejně se chováš i bez ní'],
    // Dohoda o zprávách u člověka je konkrétnější, firemní „zeptej se“ ve zprávách ji nemění.
    'zeptej se ve zprávách na firmě, sama jen u člověka' => [fn (Company $company) => Rules::agree($company, 'autonomy', 'person', People::create($company, 'Jan Novák', '+420777888999'), Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']), ['kind' => 'autonomy', 'params' => ['level' => 'ask', 'area' => 'messages']], 'žádná dohoda, kterou by změnila, pro ten rozsah neplatí ani nečeká na kartě; stejně se chováš i bez ní'],
    // Zákaz na člověku je konkrétnější a pro něj rozhodne dál (review #1783 S2).
    'zrušení na firmě, zákaz jen u člověka' => [fn (Company $company) => Rules::agree($company, 'never_initiate', 'person', People::create($company, 'Jan Novák', '+420777888999'), Rules::COMPOSED, ['forbids' => true]), ['kind' => 'never_initiate', 'params' => ['forbids' => false]], 'žádná dohoda, kterou by změnila, pro ten rozsah neplatí ani nečeká na kartě; stejně se chováš i bez ní'],
]);

// Zprávy vlastními slovy pouští dohoda o zprávách a „zeptej se“ v kterékoli oblasti zprávy o ní zadrží (#1617; zakladatel
// 22. 12. 2026 k penězům: „Ano, a říct to slovy (Doporučeno)“; review #2185 kolo 3 L1): karta vznikne i bez povolení oblasti.
it('„v téhle oblasti se nejdřív zeptej“: karta vznikne, když zprávy o ní jinak pouští dohoda o zprávách', function (string $messagesScope, string $area, string $about) {
    $person = $messagesScope === 'person' ? People::create($this->scene->company, 'Jan Novák', '+420777888999') : null;
    Rules::id(Rules::agree($this->scene->company, 'autonomy', $messagesScope, $person, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']));

    $outcome = ($this->defer)(['kind' => 'autonomy', 'sentence' => 'Tady se nejdřív zeptej.', 'scope' => 'company', 'params' => ['level' => 'ask', 'area' => $area]]);

    expect($outcome)->toBeInstanceOf(Deferral::class)
        ->and($outcome->summary)->toBe("Mám se tím řídit? „Ve věcech {$about} se nejdřív zeptej.“ Platí pro: celá firma.");
})->with(['zprávy pro celou firmu' => 'company', 'zprávy jen u Nováka' => 'person'])->with([
    'peníze' => ['money', 'o vystavení faktur, jejich odeslání zákazníkovi, připomínání nabídek a zprávách o penězích vlastními slovy'],
    'termíny' => ['appointments', 'o termínech'],
]);

// Zakladatel 25. 12. 2026 (#56): „Ano, platí i pro připomenutí (Doporučeno)“. Karta řekne, co tím končí.
it('„u peněz se mě vždycky ptej“ ukončí výchozí „nabídky připomínej sama“ a karta to řekne', function () {
    Rules::agree($this->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups'], origin: 'default');

    $outcome = ($this->defer)(['kind' => 'autonomy', 'sentence' => 'U peněz se mě vždycky ptej.', 'scope' => 'company', 'params' => ['level' => 'ask', 'area' => 'money']]);

    expect($outcome)->toBeInstanceOf(Deferral::class)
        ->and($outcome->summary)->toBe('Mám se tím řídit? „Ve věcech o vystavení faktur, jejich odeslání zákazníkovi, připomínání nabídek a zprávách o penězích vlastními slovy se nejdřív zeptej.“ Ukončí dohodu „Ve věcech o připomínání odeslaných nabídek zákazníkům jednej sama.“ Platí pro: celá firma.');
});

// Review #1933 L4: oblast faktury tvrzení deklaruje (#1930), návrh „sama“ v ní tedy něco mění a karta vznikne.
it('„o faktuře jednej sama“: karta s kanonickou větou oblasti faktury, ne „nic se nemění“', function () {
    $outcome = ($this->defer)(['kind' => 'autonomy', 'sentence' => 'Částku faktury zákazníkovi říkej sama.', 'scope' => 'company', 'params' => ['level' => 'act', 'area' => 'invoice_facts']]);

    expect($outcome)->toBeInstanceOf(Deferral::class)
        ->and($outcome->summary)->toBe('Mám se tím řídit? „Ve věcech o částce, splatnosti a položkách vystavené faktury jednej sama.“ Platí pro: celá firma.');
});

it('stejná dohoda platí jen na firmě, návrh pro člověka: karta vznikne, ne „nic se nemění“', function (string $kind, array $params, string $sentence) {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');
    Rules::agree($this->scene->company, $kind, 'company', null, $params === [] ? $sentence : Rules::COMPOSED, $params);

    $outcome = ($this->defer)(['kind' => $kind, 'sentence' => $sentence, 'scope' => 'person', 'scope_id' => $novak, ...($params === [] ? [] : ['params' => $params])]);

    expect($outcome)->toBeInstanceOf(Deferral::class)
        ->and($outcome->summary)->toContain('Platí pro: Jan Novák, +420 777 888 999.');
})->with([
    'stejné parametry' => ['never_initiate', ['forbids' => true, 'topic' => 'money'], 'O penězích nepiš.'],
    'druh bez parametrů, stejná věta' => ['free', [], 'Nabídky urguj po pěti dnech.'],
]);

it('stejná dohoda, která nahrazuje nebo ukončí odporující, něco mění: „nic se nemění“ nedostane (review #1783 S1)', function (bool $supersedes) {
    $company = $this->scene->company;
    $same = $supersedes
        ? Rules::id(Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => false]))
        : Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => false]);
    $supersedes || Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);

    $outcome = ($this->defer)(['kind' => 'never_initiate', 'sentence' => 'Piš.', 'scope' => 'company', 'params' => ['forbids' => false], ...($supersedes ? ['supersedes' => $same] : [])]);

    // S nahrazením karta; bez něj výpis platné dohody k nahrazení, jako u každé dohody, která na rozsahu už platí.
    expect($outcome instanceof Deferral ? $outcome->summary : $outcome->text)->not->toContain('by se nic nezměnilo')
        ->and($supersedes ? $outcome instanceof Deferral && str_contains($outcome->summary, 'Nahradí dohodu') : str_ends_with($outcome->text, ProposeRuleTool::SAME_SCOPE_SINGLE))->toBeTrue();
})->with(['nahrazení' => [true], 'ukončí odporující' => [false]]);

// Review #2594 S1: rozhoduje výsledné chování, i když druh sám nic měnit nevidí nebo stejná dohoda už platí.
it('dohoda, po které by Bára rozhodla jinak, „nic se nemění“ nedostane', function (array $inEffect, array $input, string $expected) {
    foreach ($inEffect as [$kind, $params]) {
        Rules::agree($this->scene->company, $kind, 'company', null, Rules::COMPOSED, $params);
        $this->travel(1)->minutes();
    }

    $outcome = ($this->defer)(['scope' => 'company', ...$input]);

    expect($outcome instanceof Deferral ? $outcome->summary : $outcome->text)->not->toContain('by se nic nezměnilo')->toContain($expected);
})->with([
    'nepiš, potom ve všem se ptej' => [[['never_initiate', ['forbids' => true]]], ['kind' => 'autonomy', 'sentence' => 'Vždycky se mě zeptej.', 'params' => ['level' => 'ask']], 'Mám se tím řídit? „Ve všem se nejdřív zeptej.“'],
    'nabídky sama, zákaz nabídek, znovu nabídky sama' => [[['autonomy', ['level' => 'act', 'area' => 'quote_follow_ups']], ['never_initiate', ['forbids' => true, 'topic' => 'quote_follow_ups']]], ['kind' => 'autonomy', 'sentence' => 'Nabídky připomínej sama.', 'params' => ['level' => 'act', 'area' => 'quote_follow_ups']], ProposeRuleTool::SAME_SCOPE_SINGLE],
]);

it('zákaz čeká na kartě z téhož tahu: výjimka pro člověka kartu dostane (review #1783 B1)', function () {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');
    BlindFake::knows($novak, 'člověk z přípravy testu; Bára ho v rozhovoru najde přes search_records, test ten krok vynechává');
    $rule = fn (string $id, array $input) => Reply::withToolCall(ProposeRuleTool::NAME, ['about_price_or_discount' => false, 'kind' => 'never_initiate', ...$input], id: $id);

    TradesmanTurns::ask($this->scene, 'Sama zákazníkům nepiš, jen Novákovi ano.', [
        $rule('call_ban', ['sentence' => 'Sama zákazníkům nepiš.', 'scope' => 'company', 'params' => ['forbids' => true]]),
        $rule('call_except', ['sentence' => 'Novákovi piš.', 'scope' => 'person', 'scope_id' => $novak, 'params' => ['forbids' => false]]),
        Reply::withText('Potvrď to na kartách.'),
    ]);
    Turns::drainEvents();

    expect(array_map(fn (array $card) => $card['payload']['text'], ($this->cards)()))->toBe([
        'Mám se tím řídit? „Sama nezahajuj zprávy.“ Platí pro: celá firma.',
        'Mám se tím řídit? „Zákazníkům psát můžeš.“ Platí pro: Jan Novák, +420 777 888 999.',
    ]);
});

it('dohoda na čekající kartě náhled neovlivní: střet s ní se řekne, až když platí', function () {
    $ban = ['kind' => 'never_initiate', 'scope_type' => 'company', 'sentence' => 'Věta.', 'params' => ['forbids' => true, 'topic' => 'money']];
    TradesmanTurns::ask($this->scene, 'Nabídky připomínej sama.', [
        Reply::withToolCall(ProposeRuleTool::NAME, ['about_price_or_discount' => false, 'kind' => 'autonomy', 'sentence' => 'Nabídky připomínej sama.', 'scope' => 'company', 'params' => ['level' => 'act', 'area' => 'quote_follow_ups']], id: 'call_act'),
        Reply::withText('Potvrď to na kartě.'),
    ]);
    Turns::drainEvents();
    $crossed = fn (): ?string => CompanyContext::run($this->scene->company->id, fn () => app(AgreeRuleCommand::class)->crossing($ban)?->sentence);

    expect(($this->cards)())->toHaveCount(1)->and($crossed())->toBeNull();
    ($this->approve)();
    expect($crossed())->toBe('Ve věcech o připomínání odeslaných nabídek zákazníkům jednej sama.');
});

it('odporující dohody: karta je jmenuje a po „ano“ skončí všechny, platí jen nová', function (array $old, array $params, string $text) {
    foreach ($old as $oldParams) {
        Rules::agree($this->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, $oldParams);
    }

    ($this->call)('Zákazníkům klidně piš.', ['kind' => 'never_initiate', 'sentence' => 'Piš.', 'scope' => 'company', 'params' => $params]);
    $card = ($this->cards)()[0];
    ($this->approve)();

    expect($card['payload']['text'])->toBe($text)
        ->and(CompanyContext::run($this->scene->company->id, fn () => array_map(fn (RuleInEffect $rule) => $rule->sentence, app(RulesInEffect::class)->onScope('never_initiate', 'company', $this->scene->company->id))))
        ->toBe([app(NeverInitiateKind::class)->sentence($params)]);
})->with([
    'zákaz peněz, „piš“' => [[['forbids' => true, 'topic' => 'money']], ['forbids' => false],
        'Mám se tím řídit? „Zákazníkům psát můžeš.“ Ukončí dohodu „Sama nezahajuj zprávy o penězích.“ Platí pro: celá firma.'],
    'zákaz peněz i termínů, „piš“' => [[['forbids' => true, 'topic' => 'money'], ['forbids' => true, 'topic' => 'appointments']], ['forbids' => false],
        'Mám se tím řídit? „Zákazníkům psát můžeš.“ Ukončí dohodu „Sama nezahajuj zprávy o penězích.“ Ukončí dohodu „Sama nezahajuj zprávy o termínech.“ Platí pro: celá firma.'],
    'zrušení peněz, zákaz bez oblasti' => [[['forbids' => false, 'topic' => 'money']], ['forbids' => true],
        'Mám se tím řídit? „Sama nezahajuj zprávy.“ Ukončí dohodu „O penězích psát můžeš.“ Platí pro: celá firma.'],
    // Připomínání nabídek patří do peněz (#56): poslední slovo řemeslníka je zákaz.
    'nabídky připomínej, zákaz peněz' => [[['forbids' => false, 'topic' => 'quote_follow_ups']], ['forbids' => true, 'topic' => 'money'],
        'Mám se tím řídit? „Sama nezahajuj zprávy o penězích.“ Ukončí dohodu „Nabídky zákazníkům připomínat můžeš.“ Platí pro: celá firma.'],
]);

// Nejběžnější pořadí (review #2367 kolo 2 S1 a L1): výjimku Bára navrhne, jen když nějaký zákaz platí.
it('zákaz peněz, „nabídky ale připomínej“ a znovu tentýž zákaz: pokaždé platí poslední slovo', function () {
    $followUps = fn (): ?string => Rules::ban($this->scene->company, $this->scene->customerId, 'quote_follow_ups')?->sentence;
    $ban = ($this->moneyBan)();

    ($this->call)('Nabídky ale připomínej.', ['kind' => 'never_initiate', 'sentence' => 'Nabídky připomínej.', 'scope' => 'company', 'params' => ['forbids' => false, 'topic' => 'quote_follow_ups']]);
    ($this->approve)();
    $afterException = $followUps();
    ($this->replace)('O penězích už zase nepiš.', ['kind' => 'never_initiate', 'sentence' => 'O penězích nepiš.', 'scope' => 'company', 'params' => ['forbids' => true, 'topic' => 'money']]);
    $texts = array_map(fn (array $card): string => $card['payload']['text'], ($this->cards)());
    $replaced = ($this->cards)()[1]['payload']['command']['input']['supersedes'];
    ($this->approve)();

    expect($texts)->toBe([
        'Mám se tím řídit? „Nabídky zákazníkům připomínat můžeš.“ Platí pro: celá firma.',
        'Mám se tím řídit? „Sama nezahajuj zprávy o penězích.“ Nahradí dohodu „Sama nezahajuj zprávy o penězích.“ Ukončí dohodu „Nabídky zákazníkům připomínat můžeš.“ Platí pro: celá firma.',
    ])->and($replaced)->toBe($ban)
        ->and($afterException)->toBeNull()
        ->and($followUps())->toBe('Sama nezahajuj zprávy o penězích.')
        ->and(Rules::allInEffect($this->scene->company, 'never_initiate'))->toBe([['company', 'Sama nezahajuj zprávy o penězích.', 'agreement']]);
});

it('nahrazení zákazu bez oblasti ukončí i odporující zákaz s oblastí', function () {
    $general = Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]));
    ($this->moneyBan)();

    ($this->replace)('Zákazníkům klidně piš.', ['kind' => 'never_initiate', 'sentence' => 'Piš.', 'scope' => 'company', 'params' => ['forbids' => false]]);
    $card = ($this->cards)()[0];
    ($this->approve)();

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „Zákazníkům psát můžeš.“ Nahradí dohodu „Sama nezahajuj zprávy.“ Ukončí dohodu „Sama nezahajuj zprávy o penězích.“ Platí pro: celá firma.')
        ->and($card['payload']['command']['input']['supersedes'])->toBe($general)
        ->and(CompanyContext::run($this->scene->company->id, fn () => array_map(fn (RuleInEffect $rule) => $rule->sentence, app(RulesInEffect::class)->onScope('never_initiate', 'company', $this->scene->company->id))))
        ->toBe(['Zákazníkům psát můžeš.']);
});

it('dohody se mezi návrhem a „ano“ změnily: odporující, kterou karta neřekla, zápis zastaví; zaniklá nevadí', function (string $meanwhile, array $inEffect) {
    $company = $this->scene->company;
    $old = $meanwhile === 'zákaz peněz zanikl' ? ($this->moneyBan)() : null;
    if ($old === null) {
        // Zákaz termínů na firmě, ať zrušení něco mění a karta vznikne; karta ho ukončí, o zákazu peněz neví.
        Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'appointments']);
    }
    ($this->call)('Zákazníkům klidně piš.', ['kind' => 'never_initiate', 'sentence' => 'Piš.', 'scope' => 'company', 'params' => ['forbids' => false]]);
    $old === null
        ? Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money'])
        : Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => false, 'topic' => 'money'], supersedes: $old);

    ($this->approve)();

    expect(CompanyContext::run($company->id, fn () => array_map(fn (RuleInEffect $rule) => $rule->sentence, app(RulesInEffect::class)->onScope('never_initiate', 'company', $company->id))))
        ->toEqualCanonicalizing($inEffect);
})->with([
    // „Klidně piš, ale o penězích ne.“: karta „piš“ vznikla nad zákazem termínů, pak řemeslník schválil zákaz peněz.
    'přibyl zákaz peněz' => ['přibyl zákaz peněz', ['Sama nezahajuj zprávy o termínech.', 'Sama nezahajuj zprávy o penězích.']],
    'zákaz peněz zanikl' => ['zákaz peněz zanikl', ['O penězích psát můžeš.', 'Zákazníkům psát můžeš.']],
]);

it('platí zákaz bez oblasti, „o penězích piš“: nic se neukončí, platí obě', function () {
    Rules::agree($this->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);

    ($this->call)('O penězích klidně piš.', ['kind' => 'never_initiate', 'sentence' => 'Piš.', 'scope' => 'company', 'params' => ['forbids' => false, 'topic' => 'money']]);
    $card = ($this->cards)()[0];
    ($this->approve)();

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „O penězích psát můžeš.“ Platí pro: celá firma.')
        ->and(CompanyContext::run($this->scene->company->id, fn () => array_map(fn (RuleInEffect $rule) => $rule->sentence, app(RulesInEffect::class)->onScope('never_initiate', 'company', $this->scene->company->id))))
        ->toEqualCanonicalizing(['Sama nezahajuj zprávy.', 'O penězích psát můžeš.']);
});

it('nahrazení zákazu téže oblasti: karta řekne, co nahrazuje, po „ano“ platí jen nový', function () {
    $old = ($this->moneyBan)();

    ($this->replace)('O penězích klidně piš.', ['kind' => 'never_initiate', 'sentence' => 'Piš.', 'scope' => 'company', 'params' => ['forbids' => false, 'topic' => 'money']]);
    $card = ($this->cards)()[0];
    ($this->approve)();

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „O penězích psát můžeš.“ Nahradí dohodu „Sama nezahajuj zprávy o penězích.“ Platí pro: celá firma.')
        ->and($card['payload']['command']['input']['supersedes'])->toBe($old)
        ->and(Rules::allInEffect($this->scene->company, 'never_initiate'))->toBe([['company', 'O penězích psát můžeš.', 'agreement']]);
});

it('nahradit zákaz jiné oblasti ani odporující dohodu nejde kartou ani zápisem', function (array $params) {
    $old = ($this->moneyBan)();

    $card = ($this->defer)(['kind' => 'never_initiate', 'sentence' => 'Nepiš.', 'scope' => 'company', 'supersedes' => $old, 'params' => $params]);
    $written = Rules::agree($this->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, $params, supersedes: $old);

    expect($card instanceof Deferral ? $card->summary : $card->text)->toContain('Nahradit jde jen dohodu téže oblasti')
        ->and($written->data['code'] ?? null)->toBe('supersede_unrelated')
        ->and(Rules::allInEffect($this->scene->company, 'never_initiate'))->toBe([['company', 'Sama nezahajuj zprávy o penězích.', 'agreement']]);
})->with([
    'jiná oblast' => [['forbids' => true, 'topic' => 'appointments']],
    'odporující bez oblasti' => [['forbids' => false]],
]);

it('kanonická věta každé kombinace zákazu a zrušení s oblastí (#1430)', function (array $params, string $sentence) {
    expect(app(NeverInitiateKind::class)->sentence($params))->toBe($sentence);
})->with([
    'zákaz termínů' => [['forbids' => true, 'topic' => 'appointments'], 'Sama nezahajuj zprávy o termínech.'],
    'zrušení peněz' => [['forbids' => false, 'topic' => 'money'], 'O penězích psát můžeš.'],
    'zrušení ostatních' => [['forbids' => false, 'topic' => 'messages'], 'Běžné zprávy zákazníkům psát můžeš.'],
]);

it('nabídka z pozorování u vynuceného druhu: Bára dostane proč, karta nevznikne', function (string $kind) {
    $outcome = ($this->defer)(['kind' => $kind, 'sentence' => 'Nepiš.', 'evidence' => ['proposals/'.Str::uuid7()], 'basis' => 'answer', 'change' => 'Příště nenapíšu.', 'scopes' => [['scope' => 'company']]]);

    expect($outcome)->toBeInstanceOf(ToolOutcome::class)
        ->and($outcome->text)->toBe(sprintf(LearningOffer::FROM_SENTENCE_ONLY, $kind))
        ->and(($this->cards)())->toBe([]);
})->with([NeverInitiateKind::NAME, BriefingTimeKind::NAME]);

it('schéma nabízí params s vlastnostmi všech druhů z věty a pokynem doptat se; porady jen pro firmu s výchozími časy', function () {
    $schema = json_decode(app(TurnTools::class)->get(ProposeRuleTool::NAME)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect(array_keys($schema['properties']['params']['properties']))->toEqualCanonicalizing(['forbids', 'topic', 'level', 'area', 'mode', 'about', 'initiated_only', 'activity', 'enabled', 'morning', 'evening', 'show_first'])
        ->and($schema['properties']['params']['properties']['topic']['enum'])->toBe(['appointments', 'money', 'invoice_facts', 'messages', 'message_receipts', 'accountant_pack', 'quote_follow_ups', 'papers'])
        ->and($schema['properties']['params']['description'])->toContain('never_initiate, autonomy, notify, activity, briefing_time, customer_replies')->toContain('zeptej se ho')
        // „Nabídky ale připomínej“ po zákazu o penězích: bez užší oblasti by model sáhl po jiném druhu dohody (#56).
        ->and($schema['properties']['params']['properties']['forbids']['description'])->toContain('nebo užší oblast')
        ->and($schema['properties']['kind']['description'])->toContain('nebo užší oblast (forbids false)')->toContain('money = zprávy o penězích')->toContain('jen pro celou firmu (scope company)')->toContain('ráno v 07:00 a večer v 18:00');
});

// Živé zkoušení 11. 12. 2026 (#1930): s výčtem „jen termíny“ Bára navrhla dohodu o faktuře jako volnou větu. Výčet je
// z registru: každá oblast, kterou nějaký úkon deklaruje, v popisu je, oblast bez úkonu ne.
it('popis nástroje vyjmenuje přesně oblasti, ve kterých samostatnost něco pustí', function () {
    $description = app(TurnTools::class)->get(ProposeRuleTool::NAME)->definition()->description;
    $declared = app(ActionAreas::class)->declared();

    // Oblast zpráv deklaruje vlastní text, který Bára zahajuje sama (#2023), oblast peněz vystavení faktury (#1617).
    expect($declared)->toBe(['appointments', 'money', 'invoice_facts', 'messages', 'message_receipts', 'accountant_pack', 'quote_follow_ups', 'papers'])
        ->and($description)->toContain('je to dohoda autonomy s oblastí v area, ne volná věta')
        ->toContain('jen tyhle oblasti: appointments = věci o termínech, money = věci o vystavení faktur, jejich odeslání zákazníkovi a připomínání nabídek, invoice_facts = věci o částce, splatnosti a položkách vystavené faktury, messages = věci o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv, message_receipts = věci o potvrzení, že jsi zprávu od zákazníka předala, accountant_pack = věci o podkladech pro účetní, quote_follow_ups = věci o připomínání odeslaných nabídek zákazníkům, papers = věci o poslání dokumentů zákazníkovi.')
        // Šablony v tom výčtu nejsou: připomenutí nabídky pustí dohoda (#56), upomínka faktury jde vždy na kartu.
        ->toContain('Ostatní (ceny, dobropisy, platby, upomínky faktur a jiné zprávy s cenou, slevou nebo slibem) dál schvaluje na kartách');
    foreach (array_diff(app(MessageAreas::class)->names(), $declared) as $undeclared) {
        expect($description)->not->toContain("{$undeclared} =");
    }
});

it('„Balíky pro účetní nepotřebuju“: karta nahradí výchozí „chystej“ a po „ano“ platí „nechystej“ (#2538)', function () {
    $on = Rules::activity($this->scene->company, true);

    ($this->replace)('Jsem v paušálu, balíky pro účetní nepotřebuju.', ['kind' => 'activity', 'sentence' => 'Balíky nechystej.', 'scope' => 'company', 'params' => ['activity' => 'accountant_pack', 'enabled' => false]]);
    $card = ($this->cards)()[0];
    ($this->approve)();

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „Podklady pro účetní nechystej.“ Nahradí dohodu „Podklady pro účetní chystej každý měsíc.“ Platí pro: celá firma.')
        ->and($card['payload']['command']['input']['supersedes'])->toBe($on)
        ->and(Rules::allInEffect($this->scene->company, 'activity'))->toBe([['company', 'Podklady pro účetní nechystej.', 'agreement']]);
});

it('dva druhy se stejným parametrem schéma nesloží', function () {
    $kind = app(NeverInitiateKind::class);

    expect(fn () => KindParams::schema([$kind, $kind]))->toThrow(LogicException::class);
});

it('příkaz dohody odmítne params, které nejsou objekt', function (mixed $params) {
    $subject = app(TurnSubjects::class)->proposalSubjectOf($this->turn);
    $input = ['kind' => 'never_initiate', 'scope_type' => 'company', 'sentence' => 'Nepiš.', 'params' => $params];

    $code = CompanyContext::run($this->scene->company->id, function () use ($input, $subject) {
        try {
            app(AgreeRuleCommand::class)->validate($input, $subject);
        } catch (Rejection $rejection) {
            return $rejection->reasonCode;
        }

        return null;
    });

    expect($code)->toBe('invalid_payload');
})->with(['text' => 'forbids', 'seznam' => [[true]]]);
