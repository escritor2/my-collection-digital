<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncedChapter extends Model
{
    protected $fillable = [
        'book_id', 'scriptorium_book_id', 'scriptorium_chapter_id', 'number',
        'title', 'content', 'paragraphs', 'word_count', 'content_hash',
        'published_at', 'scriptorium_updated_at', 'removed_at',
    ];

    protected $casts = [
        'paragraphs' => 'array',
        'published_at' => 'datetime',
        'scriptorium_updated_at' => 'datetime',
        'removed_at' => 'datetime',
    ];

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    public function scopeAvailable($query)
    {
        return $query->whereNull('removed_at');
    }
}
