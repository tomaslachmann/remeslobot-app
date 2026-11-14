<?php

namespace Tests\Support\Users;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Users\Actions\CorrectAccountNameForms;
use App\Models\User;
use LogicException;
use Tests\Support\Companies;

/** Člen firmy s rodem a tvary jména (#1060), za kterého Bára mluví se zákazníkem (#1061). */
final class NamedMembers
{
    public const array HAJEK = ['short_name' => 'Hájek', 'initial' => 'H', 'genitive' => 'Hájka', 'dative' => 'Hájkovi', 'accusative' => 'Hájka', 'instrumental' => 'Hájkem'];

    public const array HAJKOVA = ['short_name' => 'Hájková', 'initial' => 'H', 'genitive' => 'Hájkové', 'dative' => 'Hájkové', 'accusative' => 'Hájkovou', 'instrumental' => 'Hájkovou'];

    /**
     * Člen s rodem a tvary, jak je zapíše oprava v Nastavení; `null` = účet je nemá.
     *
     * @param  array<string, string>|null  $forms
     */
    public static function add(Company $company, string $name, ?string $gender, ?array $forms, string $role = 'owner'): User
    {
        $user = Companies::user(array_filter(['name' => $name, 'gender' => $gender]));
        Companies::addMember($company, $user, $role);
        if ($forms !== null) {
            self::correct($user, $forms);
        }

        return $user;
    }

    /** @param  array<string, string>  $forms */
    public static function correct(User $user, array $forms): void
    {
        app(Actions::class)->run(Actor::user($user->id), new CorrectAccountNameForms($forms))->ok() ?: throw new LogicException('Tvary jména se nezapsaly.');
    }
}
