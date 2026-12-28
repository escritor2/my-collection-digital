<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Book extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'author',
        'description',
        'isbn',
        'page_count',
        'cover_url',
        'language',
        'publisher',
        'published_date',
        'categories',
        'google_volume_id',
        'open_library_key',
        'preview_link',
        'web_reader_link',
        'pdf_link',
        'epub_link',
        'created_by',
        'source',
        'scriptorium_book_id',
        'scriptorium_author_id',
        'chapters_count',
        'scriptorium_updated_at',
        'removed_at',
    ];

    protected $casts = [
        'categories' => 'array',
        'scriptorium_updated_at' => 'datetime',
        'removed_at' => 'datetime',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function userBooks(): HasMany
    {
        return $this->hasMany(UserBook::class);
    }

    public function syncedChapters(): HasMany
    {
        return $this->hasMany(SyncedChapter::class)->orderBy('number');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(BookReview::class);
    }

    public function scopeFindByTitleAndAuthor($query, string $title, string $author)
    {
        return $query->whereRaw('LOWER(title) = ?', [strtolower($title)])
            ->whereRaw('LOWER(author) = ?', [strtolower($author)]);
    }
}
