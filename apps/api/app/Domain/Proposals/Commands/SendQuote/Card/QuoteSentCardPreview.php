<?php

namespace App\Domain\Proposals\Commands\SendQuote\Card;

use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageText;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\CardPreview\DocumentCardPreview;
use App\Domain\Proposals\Commands\Quotes\QuoteCardTarget;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\Sent\JobTitle\JobTitleText;
use App\Domain\Quotes\Messages\Sent\JobTitle\ProposedJobTitle;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Quotes\Quote;

/**
 * Náhled karty „Poslat nabídku?“ (#1532, #2011, #2004): položky a součty poslední verze, název zakázky a znění zprávy,
 * které po souhlasu odejde. Jen skládá, nic neodesílá (Arch: nepoužívá odchozí zprávy); jediné místo, kde vzniká
 * název zakázky z náhledu ({@see ProposedJobTitle}). Odeslání ({@see QuoteSentMessage::send()}) bere název jen ze
 * schválené karty. Karta i její ověření při vzniku berou tvar odsud.
 */
final readonly class QuoteSentCardPreview
{
    public function __construct(private PortalMessageText $text) {}

    /**
     * Náhled poslední verze nabídky `$quote` (bez `unsent`): znění zprávy je to, které po souhlasu odejde kanálem
     * `$channel` (tatáž šablona a tvrzení jako odeslání, {@see PortalMessageText}), `null`, když kanál není a nic
     * neodejde. Název zakázky (`job_title`) karta nese, aby ho kryl otisk příkazu: zpráva po souhlasu řekne ten, který
     * řemeslník na kartě viděl (`ApprovedJobTitle`). Čte ve firmě z kontextu volajícího.
     *
     * @return array<string, mixed>
     */
    public function of(Quote $quote, ?string $channel): array
    {
        $revision = $quote->latestRevision();
        $title = Job::query()->findOrFail($quote->job_id, ['id', 'title'])->title;
        $claim = QuoteMessageClaim::ofRevision($revision, Company::current()->timezone, ProposedJobTitle::of($title));
        $message = $channel === null ? null : $this->text->of($quote->company_id, QuoteSentTemplate::NAME, $claim);

        return [...DocumentCardPreview::of($revision->lines(), $revision->totals, QuoteCardTarget::customer($quote)), JobTitleText::PREVIEW_KEY => $title, 'message' => $message];
    }
}
