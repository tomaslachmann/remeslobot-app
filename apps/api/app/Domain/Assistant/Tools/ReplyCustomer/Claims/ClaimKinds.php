<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;
use Illuminate\Support\Arr;
use LogicException;

/**
 * Registr druhů tvrzení (pod {@see AssistantServiceProvider::CLAIM_KINDS}). Druhy jsou na dvou stranách: zákazníka
 * (`reply_customer`) a řemeslníka ({@see ForTradesman}); nástroj bere jen druhy své strany.
 *
 * @extends NamedRegistry<ClaimKind>
 */
final class ClaimKinds extends NamedRegistry
{
    /**
     * Druhy jedné strany: řemeslníka (`$tradesman`), nebo zákazníka.
     *
     * @return list<ClaimKind>
     */
    public function side(bool $tradesman): array
    {
        return array_values(array_filter($this->all(), fn (ClaimKind $kind): bool => $kind instanceof ForTradesman === $tradesman));
    }

    /** Druh `$name` na straně řemeslníka (`$tradesman`), nebo zákazníka; druh druhé strany tu není. */
    public function onSide(string $name, bool $tradesman): ?ClaimKind
    {
        return array_find($this->side($tradesman), fn (ClaimKind $kind): bool => $kind->name() === $name);
    }

    /**
     * Větve strict schématu pro model. Zákaznické druhy se schopností `SingleIdClaim` sdílejí
     * větev `{kind, id}` a každý do popisu `id` přidá pokyny k vlastnímu identifikátoru.
     *
     * @return list<array<string, mixed>>
     */
    public function customerSchemas(): array
    {
        $schemas = [];
        $ids = [];

        foreach ($this->side(tradesman: false) as $kind) {
            $schema = $kind->schema();
            if (! $kind instanceof SingleIdClaim) {
                $schemas[] = $schema;

                continue;
            }

            $description = Arr::get($schema, "properties.{$kind->idKey()}.description");
            $guidance = Arr::get($schema, 'properties.kind.description', '');
            if (! is_string($description) || ! is_string($guidance)) {
                throw new LogicException("Tvrzení {$kind->name()} musí popsat identifikátor ve svém schématu.");
            }
            $ids[$kind->name()] = trim("{$kind->name()}: {$description} {$guidance}");
        }

        if ($ids !== []) {
            array_unshift($schemas, StrictSchema::object([
                'kind' => ['type' => 'string', 'enum' => array_keys($ids)],
                'id' => ['type' => 'string', 'description' => "Použij identifikátor podle hodnoty kind.\n".implode("\n", $ids)],
            ]));
        }

        return $schemas;
    }

    /**
     * Identifikátor z pole `id` přelož na jméno, které čte modul a nesou uložené zprávy a karty.
     * Při přehrání starého volání už je identifikátor pod interním jménem.
     *
     * @param  array<string, mixed>  $claim
     * @return array<string, mixed>
     */
    public function internalClaim(array $claim): array
    {
        $name = $claim['kind'] ?? null;
        $kind = is_string($name) && array_key_exists('id', $claim) ? $this->onSide($name, tradesman: false) : null;
        if ($kind instanceof SingleIdClaim) {
            $id = $claim['id'];
            unset($claim['id']);
            $claim[$kind->idKey()] = $id;
        }

        return $claim;
    }

    protected function kind(): string
    {
        return 'Druh tvrzení';
    }

    protected function type(): string
    {
        return ClaimKind::class;
    }
}
