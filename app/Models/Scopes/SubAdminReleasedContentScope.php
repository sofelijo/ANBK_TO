<?php

namespace App\Models\Scopes;

use App\Services\SubAdminContentAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class SubAdminReleasedContentScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $access = app(SubAdminContentAccess::class);
        if ($access->restricted()) {
            // No question or generated payload may be exposed to Sub Admin, regardless of status.
            $builder->whereRaw('1 = 0');
        }
    }
}
