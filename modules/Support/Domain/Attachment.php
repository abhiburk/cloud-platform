<?php

declare(strict_types=1);

namespace Modules\Support\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file attached to a message, kept on the private disk (never a public URL).
 *
 * @property string $id
 * @property string $message_id
 * @property string $path
 * @property string $name
 * @property string $mime
 * @property int $size
 * @property CarbonImmutable $created_at
 * @property-read Message $message
 */
class Attachment extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'support_attachments';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['size' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Message, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'message_id');
    }
}
