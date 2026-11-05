<?php

use App\Models\UserIdentity;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Str;
use Tests\Support\Companies;

it('model uživatelských dat odmítne změnu i smazání v kontextu jiného uživatele', function () {
    $owner = Companies::user();
    $other = Companies::user();
    $model = new UserIdentity;
    $model->exists = true;
    $model->setRawAttributes(['id' => (string) Str::uuid7(), 'user_id' => $owner->id, 'identifier' => 'test'], true);
    UserContext::run($other->id, function () use ($model) {
        expect(fn () => $model->update(['identifier' => 'changed']))->toThrow(LogicException::class, 'jinému uživateli')
            ->and(fn () => $model->delete())->toThrow(LogicException::class, 'jinému uživateli');
    });
});
