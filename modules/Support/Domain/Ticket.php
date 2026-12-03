<?php

declare(strict_types=1);

namespace Modules\Support\Domain;

use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Organizations\Domain\Organization;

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
 * @property string|null $assigned_to the staff member handling it
 * @property CarbonImmutable|null $respond_by when staff should answer (null: not our turn)
 * @property string|null $target_plan
 * @property int|null $target_minutes
 * @property bool $target_around_the_clock
 * @property CarbonImmutable|null $first_response_at
 * @property CarbonImmutable|null $due_soon_noticed_at
 * @property CarbonImmutable|null $overdue_noticed_at
 * @property-read Staff|null $assignee
 * @property-read Organization $organization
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
        return ['number' => 'integer', 'respond_by' => 'immutable_datetime', 'first_response_at' => 'immutable_datetime', 'due_soon_noticed_at' => 'immutable_datetime', 'overdue_noticed_at' => 'immutable_datetime', 'target_minutes' => 'integer', 'target_around_the_clock' => 'boolean', 'last_message_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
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

    /** @return BelongsTo<Staff, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'assigned_to');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return HasMany<Message, $this> every message in order, staff notes too (the admin's view) */
    public function conversation(): HasMany
    {
        return $this->messages()->with('attachments')->orderBy('created_at')->orderBy('id');
    }
}
