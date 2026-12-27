<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\Paper;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\Tools\ChannelWish\ChannelWish;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Papers\Paper;
use App\Domain\Papers\Papers;
use App\Domain\Papers\PaperVersion;
use App\Domain\Papers\Pdf\PaperRenders;
use App\Domain\Papers\Sending\AttachedPaper;
use App\Domain\Rooms\Outbound\ChannelOffer;

/**
 * Dokument, který Bára posílá zákazníkovi se svou zprávou (`paper_id` nástroje `write_customer`, #2288): poslední verze
 * dokumentu příjemce a pod jejím textem místo na odkaz do portálu, který se vydá až po souhlasu. Zákazník dostane verzi, kterou řemeslník viděl
 * na kartě; po úpravě dokumentu se karta neprovede ({@see AttachedPaper::refusal()}). Zpráva s dokumentem jde e-mailem,
 * kdykoli zákazníkovi e-mailem psát jde, i když by jiná zpráva šla jinudy ({@see self::$channel}).
 */
final readonly class PaperAttachment
{
    public const string FIELD = 'paper_id';

    /** TODO(#746): texty pro model bez evalu. */
    public const string DESCRIPTION = 'Jen v rozhovoru s řemeslníkem. ID nebo adresa papers/… dokumentu, který má zákazník s touhle zprávou dostat („pošli mu ten záruční list“). Do text napiš krátkou průvodní zprávu, že mu dokument posíláš. Dokument k ní přidá kód: do e-mailu jako přílohu, vždy i jako odkaz pod text. Kde ho najde, do zprávy nepiš. Když má zákazník e-mail, jde zpráva s dokumentem e-mailem sama, channel kvůli tomu nevyplňuj. Co v dokumentu stojí, v ní neopakuj. Bez vaší dohody, že dokumenty posíláš sama, neodejde hned, až po jeho souhlasu. Dokument jde poslat jen zákazníkovi, pro kterého je psaný; pro jiného je potřeba připravit vlastní. Jinak vynech.';

    public const string NOT_HERE = 'Nic neodešlo: dokument jde poslat jen z rozhovoru s řemeslníkem.';

    public const string NO_PAPER = 'Nic neodešlo: takový dokument ve firmě nenajdu. Najdi ho přes search_records (kinds papers) a pošli jeho paper_id.';

    public const string OTHER_CUSTOMER = 'Nic neodešlo: ten dokument je psaný pro jiného zákazníka a jsou v něm jeho údaje, takže tomuhle ho nejde poslat ani beze změny. Pro tohohle je potřeba vlastní dokument, může mít stejné znění. Řekni to řemeslníkovi a nabídni mu, že ho připravíš.';

    /** Zakázka přešla na jiného zákazníka, ale dokument je pořád psaný pro původního a nese jeho údaje. */
    public const string WRITTEN_FOR_OTHER = 'Nic neodešlo: ten dokument je psaný pro jiného zákazníka, než komu píšeš, a jsou v něm jeho údaje; zakázka mezitím přešla na někoho jiného. Řekni to řemeslníkovi a zeptej se, jestli má tenhle zákazník dostat nový dokument.';

    public const string NO_PDF = 'Nic neodešlo: PDF dokumentu se nepodařilo vytvořit. Řekni to řemeslníkovi; když chce, zkus ho vytvořit znovu přes draft_paper jen s paper_id.';

    /** Podklad kontroly: že zpráva dokument posílá, je doložené; co v něm stojí, si Bára napsala sama a nic nedokládá. */
    private const string FACT = 'Tenhle dokument zákazník dostane s touhle zprávou: v e-mailu jako přílohu, vždy i jako odkaz pod textem. Že ho zpráva posílá, je doložené; co v něm stojí, doložené není.';

    /** @param  string|null  $channel  kanál zprávy: o který si řeklo volání, jinak e-mail, když jím jde zákazníkovi psát; `null` = výchozí pravidlo kanálu */
    private function __construct(private Paper $paper, private PaperVersion $version, private bool $ready, public ?string $channel) {}

    /** Chce volání poslat dokument? */
    public static function requested(ToolCall $call): bool
    {
        return self::given($call) !== null;
    }

    private static function given(ToolCall $call): ?string
    {
        $given = $call->input[self::FIELD] ?? null;

        return is_string($given) && trim($given) !== '' ? $given : null;
    }

    /** Dokument z volání pro příjemce `$personId`, kterému jde psát kanály `$offer`; `null` bez dokumentu, jinak proč ho poslat nejde. Čte ve firmě tahu. */
    public static function of(ToolCall $call, CustomerWriting $writing, ?string $personId, ChannelOffer $offer): self|ToolOutcome|null
    {
        $given = self::given($call);
        if ($given === null) {
            return null;
        }
        if (! array_key_exists(self::FIELD, $writing->fields())) {
            return ToolOutcome::error(self::NOT_HERE);
        }
        $paper = Papers::offered()->find(RecordAddress::idOf($given, Papers::RECORD_KIND));
        if (! $paper instanceof Paper) {
            return ToolOutcome::error(self::NO_PAPER);
        }
        $customer = $paper->customer();
        if ($customer === null || $customer->id !== $personId) {
            return ToolOutcome::error(self::OTHER_CUSTOMER);
        }
        $version = $paper->latestVersion();
        if ($version->customerId() !== $personId) {
            return ToolOutcome::error(self::WRITTEN_FOR_OTHER);
        }
        $ready = PaperRenders::pdfOf($version->id) !== null;

        return ! $ready && PaperRenders::failed($paper->id, $version->number, PaperRenders::PDF)
            ? ToolOutcome::error(self::NO_PDF)
            : new self($paper, $version, $ready, ChannelWish::of($call) ?? (in_array(AttachedPaper::CHANNEL, $offer->channels, true) ? AttachedPaper::CHANNEL : null));
    }

    public function title(): string
    {
        return $this->version->title;
    }

    /** Je PDF hotové? Bez něj dohoda kartu nevyřídí: čeká na řemeslníka a do jeho potvrzení se PDF dodělá. */
    public function ready(): bool
    {
        return $this->ready;
    }

    /** @return list<array{kind: string, content: array<string, mixed>}> */
    public function facts(): array
    {
        return [['kind' => 'attached_paper', 'content' => ['title' => $this->title(), 'note' => self::FACT]]];
    }

    /** Text zprávy s místem na odkaz pod ním. */
    public static function withLink(string $text): string
    {
        return str_contains($text, PortalMessageLink::PLACEHOLDER) ? $text : rtrim($text)."\n\n".PortalMessageLink::PLACEHOLDER;
    }

    /** Zakázka dokumentu; `null` u dokumentu bez zakázky. */
    public function jobId(): ?string
    {
        return $this->paper->job_id;
    }

    public function attached(): AttachedPaper
    {
        return new AttachedPaper($this->paper->id, $this->version->id);
    }
}
