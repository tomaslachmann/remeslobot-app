<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid;

use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\ClaimChecks\Facts\TradesmanWords;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Subjects\Conversation\AnsweredQuestion;
use App\Domain\Assistant\Subjects\Conversation\CardAnswers;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ForTradesman;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Str;

/**
 * Tvrzení `tradesman_said` (návrh §2.2 diktát řemeslníka V2, #181): zpráva zákazníkovi stojí na tom, co řemeslník
 * Báře řekl v rozhovoru. Opora je jeho záznam rozhovoru: text a u odpovědi na otázku Báry i znění té otázky, na kartě
 * i v její poslední zprávě ({@see AnsweredQuestion}), aby „Ano“ něco znamenalo, a kdy to napsal (`at` s kalendářem dnů od
 * toho dne, {@see TradesmanWords::week()}), aby kontrola převod „zítra“ na den posoudila bez počítání (#2064). Kontrolní
 * volání pak porovná zprávu s tímhle diktátem, ne se scénářem. Oporu jednoho záznamu dává {@see said()} a skládá ji
 * server (`TradesmanSaid`, `write_customer` i nástroje termínů): jedna kontrola, jeden tvar `at`. Otázka Báry je jen
 * kontext jeho odpovědi, jeho tvrzení to není.
 *
 * Opora je jen záznam, který napsal řemeslník (druh záznamu s autorem řemeslník, ne odpověď Báry ani blok), nebo
 * výsledek karty od systému, kterou na kartě vyřídil on sám, s jeho odpovědí ({@see CardAnswers::answers()}, `said_on_card`),
 * v rozhovoru uživatele, za kterého tah běží (`UserContext` volajícího a jeho firma z RLS). Cizí, podvržené
 * nebo neexistující ID oporu nemá a všechna dopadnou stejně: model se nedozví, jestli cizí záznam existuje.
 * Bez `UserContext` (tah zákazníka) oporu nemá nikdy. Strana řemeslníka ({@see ForTradesman}): odpověď
 * zákazníkovi tvrzení nezná.
 *
 * Jestli zpráva odejde hned, nebo čeká na ano řemeslníka, rozhoduje nástroj termínu přes dohodu (`CardByAgreement`,
 * #2064), ne tahle třída. Druhy strany řemeslníka brána u tvrzení nečte;
 * `AlwaysConfirm` je jen pojistka, kdyby se druh dostal na stranu zákazníka. Fráze nemá: co řemeslník řekl, Bára
 * předá vlastními slovy.
 *
 * TODO(#61): opora segmentem přepisu (`segment_id`), až hlas v rozhovoru přinese segmenty, na které tah řemeslníka
 * vidí; dnes je zná jen tah diktátu, který zprávu zákazníkovi nepíše.
 */
final readonly class TradesmanSaidClaim implements AlwaysConfirm, ClaimKind, ForTradesman
{
    public const string NAME = 'tradesman_said';

    public function __construct(private EntryKinds $entries, private AnsweredQuestion $asked) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** TODO(#2064): model tvrzení od D2 neposílá (oporu dodá server, {@see said()}); schéma i stranu řemeslníka v `ClaimKinds` zjednoduší krok 2. */
    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME], 'description' => 'Co má zákazník dostat, ti řekl řemeslník. Zpráva smí říct jen to, co je v jeho slovech.'],
            'conversation_entry_id' => ['type' => 'string', 'description' => 'id jeho zprávy (pole id u vstupu nebo v historii), ve které ti to řekl. Řekl-li to ve víc zprávách, dej tvrzení za každou.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $id = $claim['conversation_entry_id'] ?? null;
        $owner = UserContext::current();
        if (! is_string($id) || ! Str::isUuid($id) || $owner === null) {
            return null;
        }
        // `where user_id` je pojistka: totéž hlídá v databázi RLS `company_user_owner`, test ho proto bez vypnutí RLS neodliší.
        $entry = ConversationEntry::query()->whereKey($id)->where('user_id', $owner)->first();

        // Z kontejneru až při čtení: návrhy, které digest čte, schvalují odpovědi přes registr tvrzení (cyklus závislostí).
        return $entry === null ? null : $this->said($entry, app(CardAnswers::class)->answers([$entry])[$entry->id] ?? null);
    }

    /**
     * Jediná definice, co z jeho záznamu `$entry` je opora: jeho slova, otázka Báry, na kterou odpovídal, a kdy to napsal;
     * `null`, když záznam jeho slova nenese. `$answer` je odpověď na kartu u záznamu z {@see CardAnswers::answers()}.
     * Odpověď na kartu, která se neprovedla, jeho slova nejsou, v tahu, který ji vzal, ani později ({@see TurnInput::FROM_FAILED_DECISION},
     * stejně jako `HisWordsInTurn::inputs()`). Volající dává jen záznamy rozhovoru vlastníka tahu.
     *
     * @param  array{in_reply_to: array<string, mixed>|null, from: string|null, said_on_card: string|null}|null  $answer
     * @return array{said: string, question?: string, at: array<string, mixed>}|null
     */
    public function said(ConversationEntry $entry, ?array $answer): ?array
    {
        $kinds = [...$this->entries->writtenBy(EntryAuthor::Tradesman), ...$this->entries->systemInputs()];
        if (! in_array($entry->kind, $kinds, true) || ($answer['from'] ?? null) === TurnInput::FROM_FAILED_DECISION) {
            return null;
        }
        // Výsledek karty od systému je jeho výrok jen jako jeho odpověď na kartě (`said_on_card`, ADR 0049 zásada 9, #1828).
        $said = $this->entries->stored($entry->kind)->view($entry)->text ?? $answer['said_on_card'] ?? null;
        if ($said === null || trim($said) === '') {
            return null;
        }
        $question = $this->asked->of($entry, $answer);

        // Kontrola potřebuje jen slova a čas, ne ID záznamu.
        return ['said' => $said, ...($question === null ? [] : ['question' => $question]), 'at' => TradesmanWords::week($entry->created_at, TurnClock::timezone())];
    }

    /** Fráze nemá: co řemeslník řekl, Bára předá vlastními slovy. */
    public function phrase(array $claim, ScriptContent $script): ?string
    {
        return null;
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Záznam mimo jeho rozhovor je omyl modelu: dostane chybu a další pokus, nic nevzniklo. */
    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }
}
