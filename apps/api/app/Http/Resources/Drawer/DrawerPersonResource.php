<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Roles\PersonRole;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Celý člověk ze šuplíku, jak ho přečetl druh záznamu ({@see PeopleRecordKind::read()}), a k němu
 * jeho místnost (`room_id`), kterou dostává jen aplikace. Co si o něm Bára pamatuje, čte aplikace
 * z druhu `memories` filtrem `person_id`.
 *
 * @property array{address: string, name: string|null, short_name: string|null, initial: string|null, name_forms: array{genitive: string, dative: string, accusative: string, instrumental: string}|null, identifier: string|null, kind: string, roles: list<PersonRole>, identifiers: list<array{type: string, value: string}>, unverified_contacts: list<array{type: string, value: string}>, contact_refused: bool, billing: array{name: string|null, address: array{street: string|null, building_number: string|null, city: string|null, postal_code: string|null, country: string|null}|null, ico: string|null, dic: string|null}|null, created_at: string|null, jobs_count: int, jobs: list<array{address: string, title: string, status: string, state: string, job_site_address: string|null, money: array{currency: string, quote: array{address: string, payable_hellers: int|null, state: string}|null, paid_hellers: int}|null}>, room_id: string|null} $resource
 */
final class DrawerPersonResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{address: string, name: string|null, short_name: string|null, initial: string|null, name_forms: array{genitive: string, dative: string, accusative: string, instrumental: string}|null, identifier: string|null, kind: string, roles: list<PersonRole>, identifiers: list<array{type: string, value: string}>, unverified_contacts: list<array{type: string, value: string}>, contact_refused: bool, billing: array{name: string|null, address: array{street: string|null, building_number: string|null, city: string|null, postal_code: string|null, country: string|null}|null, ico: string|null, dic: string|null}|null, created_at: string|null, jobs_count: int, jobs: list<array{address: string, title: string, status: string, state: string, job_site_address: string|null, money: array{currency: string, quote: array{address: string, payable_hellers: int|null, state: string}|null, paid_hellers: int}|null}>, room_id: string|null} */
    public function toArray(Request $request): array
    {
        $person = $this->resource;

        // Tvar pole bere kontrakt z inline `@var`: čtení druhu je pro něj jen pole bez typů.
        return [
            /** @var string */
            'address' => $person['address'],
            /** @var string|null */
            'name' => $person['name'],
            /** @var string|null */
            'short_name' => $person['short_name'],
            /** @var string|null */
            'initial' => $person['initial'],
            /** @var array{genitive: string, dative: string, accusative: string, instrumental: string}|null */
            'name_forms' => $person['name_forms'],
            /** @var string|null */
            'identifier' => $person['identifier'],
            /** @var string */
            'kind' => $person['kind'],
            /** @var list<PersonRole> */
            'roles' => $person['roles'],
            /** @var list<array{type: string, value: string}> */
            'identifiers' => $person['identifiers'],
            /** @var list<array{type: string, value: string}> */
            'unverified_contacts' => $person['unverified_contacts'],
            /** @var bool */
            'contact_refused' => $person['contact_refused'],
            /** @var array{name: string|null, address: array{street: string|null, building_number: string|null, city: string|null, postal_code: string|null, country: string|null}|null, ico: string|null, dic: string|null}|null */
            'billing' => $person['billing'],
            /** @var string|null */
            'created_at' => $person['created_at'],
            /** @var int */
            'jobs_count' => $person['jobs_count'],
            /** @var list<array{address: string, title: string, status: JobStatus, state: 'open'|'closed', job_site_address: string|null, money: array{currency: string, quote: array{address: string, payable_hellers: int|null, state: string}|null, paid_hellers: int}|null}> */
            'jobs' => $person['jobs'],
            /** @var string|null */
            'room_id' => $person['room_id'],
        ];
    }
}
