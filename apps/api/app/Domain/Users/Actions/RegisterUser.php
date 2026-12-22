<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\CreatesOwner;
use App\Domain\Actions\UserAction;
use App\Domain\Users\Consents\Consents;
use App\Domain\Users\Consents\GivenConsents;
use App\Domain\Users\DocumentViews\DocumentViews;
use App\Domain\Users\Gender\AccountGender;
use App\Domain\Users\LegalDocuments\RegistrationScreen;
use App\Domain\Users\SignIn\SignIn;
use App\Domain\Users\SignIn\SignInRejected;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registrace: založí uživatele s ID z kontextu, jeho ověřenou identitu (podle způsobu
 * přihlášení) a povinné souhlasy. Bez všech souhlasů v aktuálním znění neprojde.
 *
 * K přijetí souhlasu se ukládá verze, otisk a jazyk znění a čas (zakladatel v #163: „Verze,
 * hash, jazyk, čas“) a verze a otisk textů obrazovky registrace (zakladatel u #176, Z3).
 * Ukládají se hodnoty serveru; klientské jen musí sedět ({@see Consents::assertGiven()}).
 * Dokumenty k přečtení, které obrazovka nabídla a které uživatel otevřel, se zapíšou zvlášť
 * jako zobrazení, ne mezi souhlasy ({@see DocumentViews}, #178).
 *
 * Moje rozhodnutí (implementace): jazyk určuje server podle znění, kterému sedí verze
 * a otisk (klient ho neposílá). Verze a otisk textů obrazovky registrace jsou ve sloupcích
 * každého přijatého souhlasu, ne zvláštní řádek: texty registrace nejsou souhlas a každý
 * řádek tak sám doloží znění dokumentu i políčka.
 */
final readonly class RegisterUser implements CreatesOwner, UserAction
{
    /**
     * @param  string  $identityKind  jméno způsobu přihlášení
     * @param  string  $identifier  ověřený identifikátor (E.164, `sub` poskytovatele)
     * @param  GivenConsents  $consents  souhlasy, texty obrazovky registrace a nabídnuté a otevřené dokumenty od klienta
     * @param  AccountGender|null  $gender  rod z registrace; že je povinný, hlídá přihlášení ({@see SignIn}), seed evalů ho nemá
     * @param  string|null  $email  e-mail z registrace v jednom zápisu; neověřený, proto není identita a nepřihlašuje se jím (#210)
     */
    public function __construct(
        public string $identityKind,
        public string $identifier,
        public GivenConsents $consents,
        public ?string $name = null,
        public ?AccountGender $gender = null,
        public ?string $email = null,
    ) {}

    /** @throws SignInRejected */
    public function handle(ActionContext $context): array
    {
        // Jediná kontrola souhlasů; odmítnutí (`consents_required`, `consents_outdated`) vrátí přihlášení aplikaci.
        $registry = app(Consents::class);
        $screen = app(RegistrationScreen::class)->current();
        $registry->assertGiven($this->consents, $screen);
        $userId = $context->actor->id ?? throw new \LogicException('Registrace potřebuje ID uživatele.');
        $now = now();
        DB::table('users')->insert(['id' => $userId, 'name' => $this->name, 'gender' => $this->gender?->value, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('user_identities')->insert([
            'id' => (string) Str::uuid7(), 'user_id' => $userId, 'kind' => $this->identityKind,
            'identifier' => $this->identifier, 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($this->email !== null) {
            DB::table('user_emails')->insert(['user_id' => $userId, 'email' => $this->email, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach ($this->consents->names() as $name) {
            $text = $registry->get($name)->current();
            DB::table('user_consents')->insert([
                'id' => (string) Str::uuid7(), 'user_id' => $userId, 'kind' => $name, ...$text->columns(),
                'registration_texts_version' => $screen->version, 'registration_texts_hash' => $screen->hash(),
                'given_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        app(DocumentViews::class)->record($userId, $this->consents->documents, $now);

        return ['user_id' => $userId];
    }
}
