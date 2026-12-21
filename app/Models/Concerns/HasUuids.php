<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

trait HasUuids
{
    protected static function bootHasUuids(): void
    {
        static::creating(function ($model) {
            if ($model->uuid) {
                return;
            }

            $model->uuid = (string) Str::uuid();
        });
    }

    public function getKeyName(): string
    {
        return 'uuid';
    }

    public function getKeyType(): string
    {
        return 'string';
    }

    public function getIncrementing(): bool
    {
        return false;
    }

    /**
     * PostgreSQL rejects a query that compares a uuid column to anything else,
     * so a malformed uuid in a URL is a missing model without querying for it.
     *
     * @param  Model|Builder<*>|Relation<*, *, *>  $query
     * @param  mixed  $value
     * @param  string|null  $field
     * @return \Illuminate\Contracts\Database\Eloquent\Builder
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        if (($field ?? $this->getRouteKeyName()) === 'uuid' && ! Str::isUuid($value)) {
            throw (new ModelNotFoundException)->setModel(static::class, $value);
        }

        return parent::resolveRouteBindingQuery($query, $value, $field);
    }
}
