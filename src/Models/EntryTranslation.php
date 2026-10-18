<?php

declare(strict_types=1);

namespace Sunrice\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Sunrice\Database\Factories\EntryTranslationFactory;
use Sunrice\Models\Scopes\HiddenWithParent;
use Sunrice\Support\Locales;

/**
 * @property int $id
 * @property int $entry_id
 * @property int $collection_id
 * @property string $locale
 * @property string $title
 * @property string $slug
 * @property array<string,mixed> $data
 * @property array<string,mixed> $seo
 * @property array<string,mixed>|null $draft
 * @property bool $is_ready
 * @property bool $is_outdated
 * @property Carbon|null $content_published_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @use HasFactory<EntryTranslationFactory>
 */
class EntryTranslation extends Model
{
    /** @use HasFactory<EntryTranslationFactory> */
    use HasFactory;

    protected $table = 'sunrice_entry_translations';

    protected $guarded = [];

    /** Derived from data for site search: not part of what the entry says. */
    protected $hidden = ['search_text'];

    protected $attributes = [
        'data' => '{}',
        'seo' => '{}',
    ];

    protected $casts = [
        'data' => 'array',
        'seo' => 'array',
        'draft' => 'array',
        'is_ready' => 'boolean',
        'content_published_at' => 'datetime',
    ];

    protected static function newFactory(): EntryTranslationFactory
    {
        return EntryTranslationFactory::new();
    }

    protected static function booted(): void
    {
        // Hidden while its collection is deleted (see HiddenWithParent).
        static::addGlobalScope(new HiddenWithParent('collection_id', 'sunrice_collections'));

        // What site search reads: the field values, without handles or markup.
        static::saving(function (EntryTranslation $translation): void {
            if ($translation->isDirty('data') || ! $translation->exists || $translation->getAttribute('search_text') === null) {
                $translation->setAttribute('search_text', static::searchText((array) $translation->data));
            }
        });
    }

    /**
     * Field values as plain text: every string and number, HTML tags and
     * entities removed, whitespace collapsed.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function searchText(array $data): string
    {
        $parts = [];
        array_walk_recursive($data, function (mixed $value) use (&$parts): void {
            if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                return;
            }
            // A space before each tag keeps "<p>a</p><p>b</p>" two words.
            $text = html_entity_decode(strip_tags(str_replace('<', ' <', (string) $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = trim((string) preg_replace('/\s+/u', ' ', $text));
            if ($text !== '') {
                $parts[] = $text;
            }
        });

        return implode(' ', $parts);
    }

    /** @return BelongsTo<Entry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class);
    }

    /** @return HasMany<Revision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(Revision::class)->orderByDesc('created_at');
    }

    /**
     * Whether this translation's live content has unsaved draft changes.
     */
    public function hasUnpublishedChanges(): bool
    {
        return $this->draft !== null;
    }

    /**
     * Main language was published more recently than this translation —
     * shown as the "Outdated" badge in the admin. Always false on the
     * main translation itself.
     */
    public function isOutdated(): bool
    {
        if (Locales::isMain($this->locale) || ! $this->is_ready) {
            return false;
        }

        $main = $this->entry?->mainTranslation();

        return $main?->content_published_at !== null
            && $this->content_published_at !== null
            && $main->content_published_at->gt($this->content_published_at);
    }
}
