<?php

namespace App\Domain\Proposals\Commands\SendAccountantPack;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Messages\Accountants;
use App\Domain\Exports\Messages\PackLink;
use App\Domain\Exports\MonthlyPack\MonthlyPackActivity;
use App\Domain\Exports\MonthlyPack\MonthlyPackOffer;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Execution\CommandKey;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Export\ExportSubject;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rules\Activities\Activities;
use App\Domain\Rules\Authorization\TypeAuthorization;
use Illuminate\Support\Arr;
use LogicException;

/**
 * Hotový měsíční balík nabídne účetní kartou {@see SendAccountantPackCommand} nad balíkem samotným
 * (#2442, #2538): vidí a schválí ji každý člen firmy. Skládá ji kód, protože měsíc, balík i adresu určují data; model
 * nevolá. Smí-li balík, který Bára složila sama, podle dohod i poslat, kartu hned vyřídí dohoda ({@see AnswerCardByAgreement}); jinak čeká, i když
 * řemeslník psaní účetní zakázal. Bez jediné účetní s e-mailem karta nejde složit a vrátí se otázka.
 */
final readonly class OfferMonthlyPack implements MonthlyPackOffer
{
    /** Na co se zeptat, když není komu poslat: tykání a vykání. Znění zakladatel 30. 12. 2026. */
    private const array NO_ACCOUNTANT = ['Účetní zatím nemám zapsanou. Napiš mi její jméno a e-mail.', 'Účetní zatím nemám zapsanou. Napište mi její jméno a e-mail.'];

    /** `%s` jsou jména v 1. pádě oddělená čárkou. */
    private const array WHICH = ['Máš zapsaných víc účetních: %s. Které mám balík poslat?', 'Máte zapsaných víc účetních: %s. Které mám balík poslat?'];

    /** Proč účetní nejde napsat a na co se zeptat, podle kódu odmítnutí. */
    private const array QUESTIONS = [
        SendAccountantPackCommand::NO_EMAIL => ['Chybí mi e-mail na účetní. Napiš mi ho, prosím.', 'Chybí mi e-mail na účetní. Napište mi ho, prosím.'],
        SendAccountantPackCommand::REFUSED => ['Účetní si nepřeje dostávat zprávy. Komu mám balík poslat?', 'Účetní si nepřeje dostávat zprávy. Komu mám balík poslat?'],
    ];

    public function __construct(private Actions $actions, private Activities $activities, private SendAccountantPackCommand $command, private TypeAuthorization $authorization, private AssistantPersonas $personas) {}

    public function offer(CompanyExport $export): ?array
    {
        // Než Bára s balíkem přišla (skládal se, čekal na ráno), řemeslník činnost vypnul, nebo si balík vyřídil sám.
        if ($export->self_started && (! $this->activities->enabled(MonthlyPackActivity::NAME) || ! self::outstanding($export))) {
            return null;
        }
        $accountants = Accountants::all();
        if (count($accountants) !== 1) {
            $names = implode(', ', array_map(fn (Person $person): string => $person->display_name ?? 'bez jména', $accountants));

            return [sprintf($this->asked($export, $accountants === [] ? self::NO_ACCOUNTANT : self::WHICH), $names), array_map(fn (Person $person): string => $person->id, $accountants)];
        }
        [$accountant] = $accountants;
        try {
            $address = $this->command->addressOf($accountant);
        } catch (Rejection $rejection) {
            $question = self::QUESTIONS[$rejection->reasonCode] ?? throw new LogicException("Účetní nejde oslovit: {$rejection->getMessage()}", previous: $rejection);

            return [$this->asked($export, $question), [$accountant->id]];
        }
        $actor = Actor::assistantFor($export->company_id, Membership::eldestOwner($export->company_id) ?? $export->requested_by);
        $key = self::key($export);
        $payload = ['command' => ['type' => SendAccountantPackCommand::NAME, 'input' => ['export_id' => $export->id, 'person_id' => $accountant->id, 'email' => $address]]];
        $card = RaisedProposal::require($this->actions->run($actor, new RaiseProposal(ApprovalType::NAME, ExportSubject::NAME, $export->id, $payload, $key, about: $export->self_started ? $this->about($export, $accountant->id) : About::always(AlwaysAlert::AskedFor)), $key), "Nabídka balíku pro účetní ({$key})");
        // Kdo si řekl jen o přípravu, o odeslání rozhodne sám. Bez povolení se odpověď odmítne a karta počká na řemeslníka.
        if ($export->self_started) {
            $this->actions->run($actor, new AnswerCardByAgreement($card), "{$key}:agreement");
        }

        return null;
    }

    public function aboutSent(CompanyExport $export, ?string $messageKey): ?About
    {
        // Kartu balíku, o který si řekl řemeslník, vyřídí dohoda jen na jeho „pošli“; dozví se to rovnou v rozhovoru.
        $card = $export->self_started ? Proposal::query()->where('idempotency_key', self::key($export))->first() : null;
        if ($card === null || CommandKey::cardId((string) $messageKey) !== $card->id || ! Answer::byAgreement($card->answer ?? [])) {
            return null;
        }

        return $this->about($export, Arr::string($card->payload, 'command.input.person_id'));
    }

    /** Platí balík ještě, neodešel a není za týž měsíc novější? */
    private static function outstanding(CompanyExport $export): bool
    {
        return PackLink::available($export) && SharePack::messageWith($export->id) === null && CompanyExport::newest($export->kind, $export->month)?->id === $export->id;
    }

    /** @param  array{string, string}  $question */
    private function asked(CompanyExport $export, array $question): string
    {
        return $this->personas->of($export->company_id)->tradesmanAddress->pick(...$question);
    }

    /**
     * Poslání balíku účetní `$accountantId`, o které jde v kartě i v oznámení. Neúplný balík je problém jako nepovedené
     * odeslání: řemeslník ho uslyší vždycky (zakladatel 30. 12. 2026: „Ano, i na telefon“).
     */
    private function about(CompanyExport $export, string $accountantId): About
    {
        $act = $this->authorization->actOf(new SharePack($export->id, $accountantId)) ?? throw new LogicException('Poslání balíku nemá oblast.');

        return $export->missing > 0 ? About::always(AlwaysAlert::UnfinishedTask) : About::acts([$act]);
    }

    private static function key(CompanyExport $export): string
    {
        return "export:{$export->id}:offer";
    }
}
