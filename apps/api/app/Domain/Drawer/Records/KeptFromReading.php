<?php

namespace App\Domain\Drawer\Records;

use Illuminate\Database\Eloquent\Model;

/**
 * Druh {@see KeptFromAssistant}, jehož záznamy nemají číslo, kterým by je řemeslník sám jmenoval (nabídky, dokumenty):
 * záznam vymazaného zákazníka proto Bára nepřečte ani podle adresy, kterou má z dřívějška (#297). Doklad s číslem
 * podle adresy přečte. Uplatní ho {@see OfferedRecords::readable()}.
 *
 * @template TModel of Model
 *
 * @extends KeptFromAssistant<TModel>
 */
interface KeptFromReading extends KeptFromAssistant {}
