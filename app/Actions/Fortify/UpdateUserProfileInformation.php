<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Site\Application\SignUpRules;

class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    /**
     * Validate and update the given user's profile information.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],

            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('users')->ignore($user->id),
                ...($input['email'] ?? null) !== $user->email ? [app(SignUpRules::class)->emailRule()] : [],   // a new address only
            ],
        ])->validateWithBag('updateProfileInformation');

        // Every user must verify a new email address again (User implements MustVerifyEmail).
        if ($input['email'] !== $user->email) {
            $this->updateVerifiedUser($user, $input);
        } else {
            $user->forceFill([
                'name' => $input['name'],
                'email' => $input['email'],
            ])->save();
        }
    }

    /**
     * Update the given verified user's profile information.
     *
     * @param  array<string, string>  $input
     */
    protected function updateVerifiedUser(User $user, array $input): void
    {
        $old = $user->email;
        $user->forceFill([
            'name' => $input['name'],
            'email' => $input['email'],
            'email_verified_at' => null,
        ])->save();

        $user->sendEmailVerificationNotification();

        // Security: the old address hears about it too, in case someone else made the change.
        $notice = static fn (): PortalMessage => new PortalMessage(Category::Security, 'Your sign-in email was changed',
            "The email for signing in changed from {$old} to {$input['email']}.", '/account/profile', 'warning', template: 'security.email_changed', vars: ['old_email' => $old, 'new_email' => $input['email']]);
        $notifier = app(Notifier::class);
        $notifier->toAddress($old, $notice());
        $notifier->toUser($user, $notice());
    }
}
