<?php

namespace App\Models\Scopes;

use App\Models\Question;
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
            $builder->whereNotIn($model->qualifyColumn('id'), $model instanceof Question
                ? $access->lockedQuestionIds() : $access->lockedGenerationIds());
        }
    }
}
