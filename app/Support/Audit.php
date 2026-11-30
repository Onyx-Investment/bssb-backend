<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\DocumentAccessLog;
use Illuminate\Database\Eloquent\Model;

class Audit
{
    public static function log(string $action, ?Model $subject = null, array $data = []): void
    {
        AuditLog::create([
            'user_id' => auth()->id(),
            'action' => $action,
            'subject_type' => $subject ? $subject->getMorphClass() : null,
            'subject_id' => $subject?->getKey(),
            'data' => $data ?: null,
            'ip' => request()?->ip(),
        ]);
    }

    public static function access(string $type, int $id, string $action = 'view'): void
    {
        DocumentAccessLog::create([
            'user_id' => auth()->id(),
            'resource_type' => $type,
            'resource_id' => $id,
            'action' => $action,
            'ip' => request()?->ip(),
        ]);
    }
}
