<?php

declare(strict_types=1);

namespace Modules\Support\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A support ticket (docs/SUPPORT.md).
 *
 * @property string $id
 * @property string $organization_id
 * @property int $number
 * @property string $subject
 * @property 'machines'|'network'|'storage'|'billing'|'account'|'other' $category
 * @property 'low'|'normal'|'high'|'urgent' $priority
 * @property 'open'|'waiting_on_customer'|'resolved' $status
 * @property string|null $resource_type
 * @property string|null $resource_id
 * @property string|null $resource_label
 * @property string|null $created_by
 * @property CarbonImmutable $last_message_at
 * @property 'customer'|'staff' $last_message_by
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable $created_at
 */
class Ticket extends Model
{
    use HasUuids;

    public const array CATEGORIES = ['machines' => 'Machines', 'network' => 'Network', 'storage' => 'Storage', 'billing' => 'Billing', 'account' => 'Account', 'other' => 'Something else'];

    public const array PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'];

    public const array STATUSES = ['open' => 'Open', 'waiting_on_customer' => 'Waiting on you', 'resolved' => 'Resolved'];

    protected $table = 'support_tickets';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['number' => 'integer', 'last_message_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'ticket_id');
    }

    public function reference(): string
    {
        return "T-{$this->number}";
    }
}
