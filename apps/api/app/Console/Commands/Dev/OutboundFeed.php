<?php

namespace App\Console\Commands\Dev;

use App\Domain\Company\Company;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Person;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Odchozí zprávy zákazníkům jedné firmy tak, jak je zapsala odchozí fronta (#36), pro
 * `dev:customer-messages` (#545). Jen čte a jen v kontextu firmy (RLS): nic neposílá, stav
 * fronty nemění. Příjemce určuje totéž pravidlo jako odeslání ({@see Addressee}).
 */
final readonly class OutboundFeed
{
    /**
     * O kolik sekund zpět se sledování dívá znovu: změna zapsaná těsně před dotazem může být
     * commitnutá až po něm. Co se nezměnilo, příkaz podruhé nevypíše.
     */
    public const int OVERLAP_SECONDS = 5;

    /** Odkud obsah je: sloupec odkazu zprávy a jak ho ukázat (šablona, nebo schválená odpověď `reply_customer`). */
    private const array ORIGINS = ['template' => 'šablona', 'proposal_id' => 'reply_customer z návrhu'];

    public function __construct(private IdentifierTypes $identifierTypes, private Channels $channels) {}

    /**
     * Posledních `$limit` odchozích zpráv od nejstarší.
     *
     * @return list<array{id: string, status: string, text: string}>
     */
    public function latest(string $companyId, int $limit): array
    {
        return array_reverse($this->entries($companyId, fn () => self::outbound()
            ->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get()));
    }

    /**
     * Odchozí zprávy zapsané nebo změněné od `$since`, od nejstarší.
     *
     * @return list<array{id: string, status: string, text: string}>
     */
    public function changedSince(string $companyId, CarbonImmutable $since): array
    {
        return $this->entries($companyId, fn () => self::outbound()
            ->where('updated_at', '>=', $since->format('Y-m-d H:i:s.uP'))->orderBy('created_at')->orderBy('id')->get());
    }

    /** @return Builder<RoomMessage> */
    private static function outbound(): Builder
    {
        return RoomMessage::query()->where('direction', MessageDirection::Outbound);
    }

    /**
     * Přečte zprávy v kontextu firmy a hned je popíše (líný výsledek by se četl bez kontextu).
     *
     * @param  Closure(): Collection<int, RoomMessage>  $read
     * @return list<array{id: string, status: string, text: string}>
     */
    private function entries(string $companyId, Closure $read): array
    {
        return CompanyContext::run($companyId, function () use ($read): array {
            $timezone = Company::current()->timezone->name;

            return array_values($read()->map(fn (RoomMessage $message) => [
                'id' => $message->id,
                'status' => (string) $message->status?->value,
                'text' => $this->describe($message, $timezone),
            ])->all());
        });
    }

    private function describe(RoomMessage $message, string $timezone): string
    {
        $status = (string) $message->status?->value.($message->status_reason !== null ? " ({$message->status_reason})" : '');

        return sprintf(
            "%s  %s → %s  [%s · %s · %s]\n    %s",
            $message->created_at?->setTimezone($timezone)->format('Y-m-d H:i:s'),
            $message->channel,
            $this->recipient($message),
            $status,
            (string) $message->initiated_by?->value,
            $this->origin($message),
            str_replace("\n", "\n    ", $message->body),
        );
    }

    /**
     * Komu zpráva patří: jméno člověka, kterého by dostalo odeslání, a jeho kontakt druhu, kterým
     * kanál zprávy označuje odesílatele (nejstarší, jako u odeslání SMS). Kanál bez druhu
     * (výloha) kontakt nemá.
     */
    private function recipient(RoomMessage $message): string
    {
        $personId = Addressee::recipient($message->company_id, $message->room_id, $message->reply_to_id)->personId;
        $person = $personId === null ? null : Person::query()->with('identifiers')->find($personId);
        if ($person === null) {
            return 'bez člověka';
        }
        $type = $this->channels->get($message->channel)->senderIdentifierType();
        $contact = $person->identifiers
            ->filter(fn (PersonIdentifier $identifier) => $identifier->type === $type)
            ->sortBy([['created_at', 'asc'], ['id', 'asc']])
            ->first();
        $shown = $contact === null ? null : $this->identifierTypes->get($contact->type)->shown($contact->value_normalized);

        return ($person->display_name ?? 'bez jména').($shown === null ? '' : " <{$shown}>");
    }

    private function origin(RoomMessage $message): string
    {
        $parts = [];
        foreach (self::ORIGINS as $column => $label) {
            $value = $message->getAttribute($column);
            if (is_string($value)) {
                $parts[] = "{$label} {$value}";
            }
        }

        return $parts === [] ? "autor {$message->author_kind->value}" : implode(', ', $parts);
    }
}
