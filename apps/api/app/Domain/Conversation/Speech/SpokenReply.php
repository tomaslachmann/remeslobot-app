<?php

namespace App\Domain\Conversation\Speech;

use App\Domain\Company\Persona\CompanyAssistant;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use Illuminate\Support\Facades\Config;

/**
 * Co se z rozhovoru smí přečíst nahlas a jakým hlasem (#2446); jediné místo pravidla. Čte se jen text, který napsal
 * parťák; co v záznamu je a kdo ho psal, říká modul druhu. Karta, blok ani vymazaný záznam text nemají. Hlas patří dvojici
 * firmy, ne jménu: parťák s vlastním jménem mluví dál. Text nese značky tučného a seznamů, odstraní je společná
 * `heardSentence` z kontraktu, stejně jako pro čtečku obrazovky.
 */
final readonly class SpokenReply
{
    /** Kód odmítnutí čtení na tvrdém stropu útraty. */
    public const string HARD_CAP = 'read_aloud_hard_cap';

    /** Proč se na tvrdém stropu nečte (#2471); totéž ukáže tlačítko v aplikaci i odmítnutí. */
    public const string HARD_CAP_REASON = 'Útrata za AI dosáhla tvrdého stropu. Začátkem dalšího měsíce se to samo vrátí.';

    private function __construct(public string $text, public string $voice, public string $language) {}

    /** `null`, když se záznam nečte nebo dvojice firmy hlas nemá. Volá se v kontextu firmy záznamu. */
    public static function of(ConversationEntry $entry): ?self
    {
        $text = self::textOf($entry);
        $voice = $text === null ? null : self::voiceOf($entry->company_id);

        return $text === null || $voice === null ? null : new self($text, $voice, Config::string('speech.language'));
    }

    /** Text, který se ze záznamu čte; `null`, když se nečte. */
    public static function textOf(ConversationEntry $entry): ?string
    {
        $kind = app(EntryKinds::class)->stored($entry->kind);
        $text = $kind->author() === EntryAuthor::Assistant ? $kind->view($entry)->text : null;

        return $text === null || trim($text) === '' ? null : $text;
    }

    /** Hlas parťáka firmy, pro všechny její záznamy stejný; `null`, když ho nemá. */
    public static function voiceOf(string $companyId): ?string
    {
        return CompanyAssistant::of($companyId)->providerVoice;
    }

    /**
     * Proč firma teď nečte nahlas; `null`, když číst smí. Čtení je placené jako tah modelu, platí pro něj tentýž
     * tvrdý strop ({@see SpendingCap}). Volá se v kontextu firmy.
     */
    public static function blockedFor(string $companyId): ?string
    {
        return app(SpendingCap::class)->state($companyId) === SpendingCapState::Hard ? self::HARD_CAP_REASON : null;
    }
}
