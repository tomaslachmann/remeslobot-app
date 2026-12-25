<?php

namespace App\Domain\Conversation\Kinds\TextAssistant;

use App\Domain\Company\Persona\CompanyAssistant;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\TextBody;
use Illuminate\Support\Facades\Config;

/**
 * Co se z rozhovoru smí přečíst nahlas a jakým hlasem (#2446); jediné místo pravidla. Čte se jen uložená odpověď
 * parťáka, ne karta, blok ani text řemeslníka; vymazaný záznam má jiný druh, takže se nepřečte. Hlas patří dvojici
 * firmy, ne jménu: parťák s vlastním jménem mluví dál. Text nese značky tučného a seznamů, odstraní je společná
 * `heardSentence` z kontraktu, stejně jako pro čtečku obrazovky.
 */
final readonly class SpokenReply
{
    private function __construct(public string $text, public string $voice, public string $language) {}

    /** `null`, když se záznam nečte nebo dvojice firmy hlas nemá. Volá se v kontextu firmy záznamu. */
    public static function of(ConversationEntry $entry): ?self
    {
        $text = $entry->kind === TextAssistantKind::NAME ? TextBody::view($entry)->text : null;
        if ($text === null || trim($text) === '') {
            return null;
        }
        $voice = CompanyAssistant::of($entry->company_id)->providerVoice;

        return $voice === null ? null : new self($text, $voice, Config::string('speech.language'));
    }
}
