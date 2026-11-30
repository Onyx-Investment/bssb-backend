<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentAccessLog extends Model
{
    protected $fillable = ['user_id', 'resource_type', 'resource_id', 'action', 'ip'];
}
