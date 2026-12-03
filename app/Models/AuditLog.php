<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    protected $table = 'audit_log';

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    protected $fillable = [
        'event_type', 'entity_type', 'entity_id', 'order_id', 'actor_staff_id', 'authorizing_staff_id',
        'reason', 'before_json', 'after_json', 'payload', 'request_id', 'ip_address',
    ];

    protected function casts(): array
    {
        return ['payload' => 'array', 'before_json' => 'array', 'after_json' => 'array'];
    }
}
