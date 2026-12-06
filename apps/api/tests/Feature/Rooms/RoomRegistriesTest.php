<?php

use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\Sms\SmsChannel;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Screening\SenderScreens;
use Illuminate\Support\Facades\DB;
use Tests\Support\CheckConstraints;
use Tests\Support\Rooms\BlockedSenders;

function channel(string $name, ?string $identifierType, ?string $replyVia = null): Channel
{
    return new class($name, $identifierType, $replyVia ?? $name) implements Channel
    {
        public function __construct(private string $channelName, private ?string $identifierType, private string $via) {}

        public function name(): string
        {
            return $this->channelName;
        }

        public function senderIdentifierType(): ?string
        {
            return $this->identifierType;
        }

        public function replyVia(): string
        {
            return $this->via;
        }

        public function undoable(): bool
        {
            return false;
        }

        public function maxQueueHours(): ?int
        {
            return null;
        }

        public function spokenReplies(): bool
        {
            return false;
        }

        public function viaWords(): string
        {
            return $this->channelName;
        }
    };
}

it('hodnoty v kódu a CHECK v databázi se shodují', function (string $constraint, array $values) {
    expect(CheckConstraints::values($constraint))->toEqualCanonicalizing($values);
})->with([
    'kanál' => fn () => ['room_messages_channel_check', app(Channels::class)->names()],
    'směr' => fn () => ['room_messages_direction_check', array_column(MessageDirection::cases(), 'value')],
    'autor' => fn () => ['room_messages_author_kind_check', array_column(AuthorKind::cases(), 'value')],
    'původ' => fn () => ['room_messages_initiated_by_check', array_column(InitiatedBy::cases(), 'value')],
]);

it('registr kanálů odmítne dva kanály se stejným jménem', function () {
    expect(fn () => new Channels([new SmsChannel, channel('sms', null)], app(IdentifierTypes::class)))
        ->toThrow(LogicException::class, 'Kanál sms je registrovaný dvakrát');
});

it('registr kanálů odmítne kanál, který označuje odesílatele neznámým druhem identifikátoru', function () {
    expect(fn () => new Channels([channel('fax', 'fax')], app(IdentifierTypes::class)))
        ->toThrow(LogicException::class, 'Kanál fax označuje odesílatele neznámým druhem identifikátoru fax.');
});

it('registr kanálů odmítne kanál, který odpovídá neznámým kanálem; na hovor se odpovídá SMS (ADR 0036)', function () {
    expect(fn () => new Channels([channel('fax', null, 'pigeon')], app(IdentifierTypes::class)))
        ->toThrow(LogicException::class, 'Kanál fax odpovídá neznámým kanálem pigeon.')
        ->and(app(Channels::class)->get('phone')->replyVia())->toBe('sms')
        ->and(app(Channels::class)->get('email')->replyVia())->toBe('email');
});

it('testovací kanál registrovaný jen v testu projde registrem beze změny jádra', function () {
    $channels = new Channels([channel('whatsapp', 'phone')], app(IdentifierTypes::class));

    expect($channels->find('whatsapp')?->senderIdentifierType())->toBe('phone')
        ->and($channels->names())->toBe(['whatsapp']);
});

it('registr filtrů odesílatelů odmítne modul nesprávného typu i dva filtry se stejným jménem', function () {
    expect(fn () => new SenderScreens([new stdClass]))->toThrow(LogicException::class, 'neimplementuje')
        ->and(fn () => new SenderScreens([new BlockedSenders([], 'private_contact'), new BlockedSenders([], 'private_contact')]))
        ->toThrow(LogicException::class, 'Filtr odesílatelů private_contact je registrovaný dvakrát');
});

it('čas zprávy má mikrosekundy, aby pořadí (created_at, id) drželo i ve stejné sekundě', function () {
    expect(DB::scalar("select datetime_precision from information_schema.columns where table_name = 'room_messages' and column_name = 'created_at'"))->toBe(6);
});

it('registr kanálů ověří i typ modulu a tvar jména před kontrolou identifikátoru', function () {
    $types = app(IdentifierTypes::class);

    expect(fn () => new Channels([new stdClass], $types))->toThrow(LogicException::class, 'neimplementuje')
        ->and(fn () => new Channels([channel('Invalid-Name', null)], $types))->toThrow(LogicException::class, 'mimo tvar');
});
