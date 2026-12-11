<?php

namespace App\Domain\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Akce narazila na cizí nebo neexistující agregát a {@see Actions::run()} její odmítnutí už zapsal do záznamu
 * příkazu (`not_found`, #756 A7). Navenek je to dál `ModelNotFoundException` (HTTP 404) se stejným modelem a ID;
 * kdo potřebuje výsledek místo 404 (exekutor návrhů, #1874), vezme zapsané odmítnutí z {@see self::$rejection}.
 * Jinou `ModelNotFoundException` (vyhledání mimo akci) tahle třída neznačí. `not_found` dostane i vedlejší hledání
 * uvnitř akce, nejen její cíl, takže karta i tehdy skončí `failed` s obecnou větou místo opakování (záměr, #756 A7).
 *
 * @extends ModelNotFoundException<Model>
 */
final class RejectedMissingAggregate extends ModelNotFoundException
{
    /**
     * @param  ModelNotFoundException<Model>  $missing
     */
    public function __construct(public readonly Result $rejection, ModelNotFoundException $missing)
    {
        parent::__construct($missing->getMessage(), 0, $missing);
        $this->model = $missing->getModel();
        $this->ids = $missing->getIds();
    }

    /**
     * Chyběl právě agregát `$model` s ID `$id` (ne jiný záznam, který akce hledala cestou).
     *
     * @param  class-string<Model>  $model
     */
    public function concerns(string $model, string $id): bool
    {
        return $this->model === $model && in_array(strtolower($id), array_map(fn (mixed $missing) => strtolower((string) $missing), (array) $this->ids), true);
    }
}
