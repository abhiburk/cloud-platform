<?php

declare(strict_types=1);

namespace Modules\Support\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A message on a ticket: the customer's, or staff's (an internal note is staff-only).
 *
 * @property string $id
 * @property string $ticket_id
 * @property 'customer'|'staff' $author_type
 * @property string|null $user_id
 * @property string|null $staff_id
 * @property string $author_name
 * @property string $body
 * @property bool $internal
 * @property CarbonImmutable $created_at
 * @property-read Ticket $ticket
 */
class Message extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'support_messages';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['internal' => 'boolean', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Ticket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }

    /** @return HasMany<Attachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class, 'message_id');
    }

    /** Staff's Markdown as safe HTML: HTML in it is removed, unsafe links (javascript:, data:) dropped. */
    public static function html(string $markdown): string
    {
        return Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }

    /** Staff's Markdown as plain text (emails, excerpts): the words without the marks. */
    public static function plain(string $markdown): string
    {
        return trim(html_entity_decode(strip_tags(self::html($markdown)), ENT_QUOTES | ENT_HTML5));
    }
}
