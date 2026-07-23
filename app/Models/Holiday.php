<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Holiday extends Model
{
    protected $fillable = ['date', 'name', 'type'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    /**
     * Only the types that mean nobody is at work — "Observance" is not one.
     */
    public function scopeDaysOff(Builder $query): Builder
    {
        return $query->whereIn('type', config('holidays.day_off_types'));
    }

    public function scopeForYear(Builder $query, int $year): Builder
    {
        return $query->whereBetween('date', ["$year-01-01", "$year-12-31"]);
    }
}
