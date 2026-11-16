<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Context;

class BrandScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $brandId = Context::get('brand_id');

        if (is_string($brandId) && $brandId !== '') {
            $builder->where($model->getTable().'.brand_id', $brandId);
        }
    }
}
