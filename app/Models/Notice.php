<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A manager's announcement. Shown on the sign-in screen while its window is open. */
class Notice extends Model
{
    public const LEVELS = ['info', 'warning', 'critical'];

    protected $fillable = ['level', 'title', 'body', 'starts_at', 'ends_at', 'show_on_login', 'created_by_staff_id'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'show_on_login' => 'boolean'];
    }

    /** Inside its window right now. */
    public function scopeLive(Builder $q, $now = null): Builder
    {
        $now ??= now();

        return $q->where(fn ($w) => $w->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }
}
