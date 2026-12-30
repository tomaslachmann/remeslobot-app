<?php

namespace App\Domain\Proposals\Commands\TradesmanMessage;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CarriesMessageText;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\InformsCustomer;
use App\Domain\Proposals\Commands\OffersMorning;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Acts\JobKnownBy;
use App\Domain\Rooms\Outbound\Morning\MorningSend;

/**
 * Společný základ kroku řetězu „zpráva řemeslníka zákazníkovi po akci“ (#1599 nabídka času, #1602 zrušení termínu;
 * review #1792 L3). Krok sám nic neposílá: `customer_reply` krokem řetězu být nemůže ({@see ChainCommand::SUPPORTED}),
 * proto zprávu se schváleným `text` ověří a odešle {@see CustomerReplyCommand} jako zprávu na pokyn řemeslníka (původ
 * `tradesman`): stejná odchozí hranice, kanál, okno zpráv a klíč kroku, žádná druhá cesta odeslání. Modul určí jméno,
 * svá pole vstupu a jejich ověření a co musí platit před odesláním ({@see self::refusal()}); když to neplatí, krok vrátí
 * `claims_changed` jako odpověď, jejíž tvrzení přestala platit, a zpráva neodejde.
 *
 * Zpráva je následek úkonu karty a nikdo u ní nevybíral mezi „Poslat“ a „Ráno v …“: když kartu ťukl
 * řemeslník, v noci počká na ráno, a když ji vyřídila dohoda, na nejbližší začátek doby zpráv ({@see MorningSend::followUpAt()});
 * úkon karty proběhne hned.
 *
 * Zpráva je Bářina, ne řemeslníkova (zakladatel 21. 12. 2026 k #2064: „Ano, vše Bářino (Doporučeno)“): jde jako její
 * vlastní text ke schválení ({@see OwnTextReply}), takže ji převzetí začne oznámením AI (při prvním kontaktu i s firmou)
 * a drží ji zákaz kontaktu, „nikdy nezahajuj“ i „mluvím jen já“ jako každou její zprávu; původ zůstává `tradesman`.
 * Zákaz platí už při volání nástroje termínu, takže karta ani úkon nevzniknou (`CustomerBans`, review #2164 B1); tady
 * je jen pojistka pro zákaz, který přišel mezi kartou a schválením: úkon karty pak proběhl a zpráva neodejde.
 */
abstract readonly class TradesmanMessageStep implements CarriesMessageText, ChainableCommand, InformsCustomer
{
    protected const string CODE = 'invalid_payload';

    public function __construct(private CustomerReplyCommand $reply) {}

    /**
     * Pole vstupu modulu vedle `text`.
     *
     * @return list<string>
     */
    abstract protected function fields(): array;

    /**
     * Ověří pole modulu při vzniku karty.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection
     */
    abstract protected function validateFields(array $input, SubjectRef $subject): void;

    /** Proč zpráva teď neodejde (text pro řemeslníka a Báru), nebo `null`. Vstup je ověřený. */
    abstract protected function refusal(ApprovedCommand $command): ?string;

    /**
     * Zakázka, o které zpráva mluví; drží ji i dohody na jejím rozsahu (#137).
     *
     * @param  array<string, mixed>  $input  ověřený vstup
     */
    abstract protected function jobId(array $input): string;

    /** Text, který odejde: schválený `text`. Modul k němu smí připojit jen větu z kódu, kterou karta předem ohlásila. */
    protected function outgoingText(ApprovedCommand $command): string
    {
        return (string) $this->messageText($command->input);
    }

    final public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, [...$this->fields(), 'text'], [], self::CODE);
        PayloadFields::text($input, 'text', self::CODE);
        $this->validateFields($input, $subject);
        $this->reply->validate(self::reply($input), $subject);
    }

    /** Schválený text zprávy (`text`). */
    final public function messageText(array $input): ?string
    {
        return is_string($input['text'] ?? null) ? $input['text'] : null;
    }

    /** Zprávu odešle {@see CustomerReplyCommand}, okno má tedy jeho. */
    final public function messageWindows(array $input): array
    {
        return $this->reply->messageWindows($input);
    }

    final public function requiresSignature(): bool
    {
        return false;
    }

    final public function actor(ApprovedCommand $command): Actor
    {
        return $this->reply->actor($command);
    }

    final public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        $refusal = $this->refusal($command);
        if ($refusal !== null) {
            return new Result(Outcome::Rejected, null, ['code' => CustomerReplyCommand::CLAIMS_CHANGED], $refusal);
        }

        return $this->reply->execute($actor, new ApprovedCommand(
            $command->companyId,
            $command->approvedBy,
            $command->proposalId,
            $command->payloadHash,
            $command->subject,
            self::reply(['text' => $this->outgoingText($command)], $this->jobId($command->input)),
            [...$command->answer, OffersMorning::ANSWER => CustomerReplyCommand::followUpAt($command->companyId, $command->answer) !== null],
            $command->idempotencyKey,
            $command->signature,
        ));
    }

    /**
     * Vstup `customer_reply` se schváleným textem: Bářina zpráva na pokyn řemeslníka, která na nic neodpovídá. Její zakázku
     * říká termín, který předchozí krok řetězu právě zapsal; o něm dohody rozhodly.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function reply(array $input, ?string $jobId = null): array
    {
        return CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => $input['text'] ?? null, ...($jobId === null ? [] : ['job_id' => $jobId, JobKnownBy::FIELD => JobKnownBy::Record->value])], null, OwnTextReply::NAME)->input;
    }
}
