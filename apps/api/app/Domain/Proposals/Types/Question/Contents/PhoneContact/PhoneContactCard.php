<?php

namespace App\Domain\Proposals\Types\Question\Contents\PhoneContact;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Membership;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\PhoneContact\PhoneContactQuestion;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder;

/** Karta „Je to zákazník?“ ({@see PhoneContactContent}), jak ji založí příjem zprávy a jak ji kód pozná podle čísla. */
final readonly class PhoneContactCard implements PhoneContactQuestion
{
    public function __construct(private Actions $actions) {}

    public function card(string $userId, string $phone, string $heldId): RaiseProposal
    {
        return new RaiseProposal(
            QuestionType::NAME,
            ConversationSubject::NAME,
            $userId,
            PhoneContactContent::content($phone),
            "contact_held:{$heldId}",
            groupKey: RaiseProposal::groupKey(QuestionType::NAME, new SubjectRef(ConversationSubject::NAME, $userId), PhoneContactContent::NAME.':'.$phone),
            about: About::card(),
        );
    }

    public function asked(string $phone): bool
    {
        return self::about($phone)->whereIn('subject_id', Membership::activeUserIds())
            ->where(fn (Builder $query) => $query->whereIn('status', ProposalStatus::open())
                ->orWhere(fn (Builder $answered) => $answered->where('status', ProposalStatus::Answered)->whereNull('outcome')))
            ->exists();
    }

    public function withdraw(string $phone): void
    {
        foreach (self::about($phone)->whereIn('status', ProposalStatus::open())->orderBy('id')->get() as $card) {
            // Bez klíče, stahuje se i uvnitř akce (výmaz). Kartu rozhodnutou mezitím mine podmíněný zápis stažení.
            $this->actions->run(Actor::assistant(CompanyContext::active()), new WithdrawProposal($card->id, anyOpen: true));
        }
    }

    /** @return Builder<Proposal> karty čísla ve firmě z kontextu */
    private static function about(string $phone): Builder
    {
        return Proposal::query()->where('type', QuestionType::NAME)->where('subject_type', ConversationSubject::NAME)
            ->where('payload->kind', PhoneContactContent::NAME)->where('payload->phone', $phone);
    }
}
