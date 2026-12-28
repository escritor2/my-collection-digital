<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScriptoriumLink extends Model
{
    protected $fillable = [
        'user_id', 'scriptorium_user_id', 'link_code_hash',
        'link_code_expires_at', 'linked_at',
    ];

    protected $hidden = ['link_code_hash'];

    protected $casts = [
        'link_code_expires_at' => 'datetime',
        'linked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isLinked(): bool
    {
        return $this->linked_at !== null && $this->scriptorium_user_id !== null;
    }
}
