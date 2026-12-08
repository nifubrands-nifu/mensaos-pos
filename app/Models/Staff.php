<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A staff member. Signs in with a PIN (stored bcrypt-hashed in `pin_hash`),
 * so the "password" for the auth system is that column.
 */
class Staff extends Authenticatable
{
    protected $table = 'staff';

    public $timestamps = false;

    protected $fillable = ['name', 'role', 'pin_hash', 'is_active', 'last_login_at', 'external_code', 'synced_at', 'username', 'password_hash', 'attendance_exempt'];

    protected $hidden = ['pin_hash', 'password_hash'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'attendance_exempt' => 'boolean',
            'menu_scope' => 'array',
            'last_login_at' => 'datetime',
            'synced_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function getAuthPassword(): string
    {
        return $this->pin_hash;
    }

    public function getAuthPasswordName(): string
    {
        return 'pin_hash';
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'waiter_id');
    }

    public function attendanceSessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class);
    }

    public function activeAttendanceSession(): HasOne
    {
        return $this->hasOne(AttendanceSession::class)->whereNull('clock_out_at');
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'staff_permissions', 'staff_id', 'permission_code', 'id', 'code');
    }

    public function hasPermission(string $code): bool
    {
        return $this->permissions()->where('permissions.code', $code)->exists();
    }

    /** @return list<string> permission codes this employee holds */
    public function permissionCodes(): array
    {
        return $this->permissions()->pluck('permissions.code')->all();
    }

    /** Screens a person may be sent to after signing in (key => page). */
    public const HOMES = ['orders' => 'orders', 'host' => 'host', 'menu' => 'menu', 'till' => 'till'];

    /** The page this person lands on after signing in. Anything unknown, or a screen they have no right to use, falls back to the advanced menu. */
    public function homeHref(): string
    {
        $home = $this->home_screen ?: 'menu';
        if ($home === 'host' && ! $this->hasPermission('RESERVATION_MANAGE')) {
            return 'menu';
        }

        return self::HOMES[$home] ?? 'menu';
    }

    public function isManager(): bool
    {
        return $this->role === 'manager';
    }

    /** Orders-section views this staff member's role may open. */
    public function allowedViews(): array
    {
        return config('pos.role_views.'.$this->role, []);
    }
}
