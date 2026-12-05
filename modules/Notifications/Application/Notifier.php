<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Throwable;

/**
 * Sends notifications the way each person chose: inbox and/or email per category and organization. A failure to send
 * never breaks what caused it (a machine still starts if the mail server is down).
 */
final readonly class Notifier
{
    public function __construct(private Preferences $preferences, private ChannelMessages $texts) {}

    public function toUser(User $user, PortalMessage $message): void
    {
        $channels = $this->preferences->channels($user, $message->category, $message->organizationId);
        if (! $message->email) {
            $channels = array_values(array_diff($channels, ['mail']));
        }
        if ($channels === []) {
            return;
        }
        $message->channels = $channels;
        try {
            $user->notify($message);
            if (in_array('mail', $channels, true)) {
                $this->texts->forUser($user, $message);   // SMS, WhatsApp, push where staff wrote this message for them
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Every member of the organization who has the permission (all members without one), except `$except`. */
    public function toMembers(Organization $organization, PortalMessage $message, ?Permission $permission = null, ?string $except = null): void
    {
        Member::query()->where('organization_id', $organization->id)->with('user')->get()
            ->filter(fn (Member $m): bool => ($permission === null || $m->can($permission)) && $m->user_id !== $except)
            ->each(fn (Member $m) => $this->toUser($m->user, $message));
    }

    /** An email to an address that is no longer the account's (a changed email): security, so always sent. */
    public function toAddress(string $email, PortalMessage $message): void
    {
        $message->channels = ['mail'];
        try {
            Notification::route('mail', $email)->notify($message);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
