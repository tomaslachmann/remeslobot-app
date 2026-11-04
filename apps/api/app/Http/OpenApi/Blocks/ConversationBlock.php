<?php

namespace App\Http\OpenApi\Blocks;

/**
 * Blok v rozhovoru (`block` v záznamu rozhovoru, #219). Pole s PHPDoc typem `ConversationBlock`
 * kontrakt popíše sjednocením bloků všech druhů z registru ({@see ConversationBlockToSchema}):
 * podle `type` klient pozná druh a tvar `slots`. Jen značka pro kontrakt, instance nevzniká.
 */
interface ConversationBlock {}
