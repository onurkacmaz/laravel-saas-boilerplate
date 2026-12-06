<?php

namespace Features\Auth\SocialLogin\Application;

use App\Models\User;
use Features\Audit\Infrastructure\Support\AuditLogger;
use Features\Auth\Login\Application\LoginUserHandler;
use Features\Auth\Login\Events\LoginSucceeded;
use Features\Auth\Register\Events\UserRegisterSucceeded;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\SocialIdentity;
use Features\Auth\Shared\Notifications\SignInMethodAddedNotification;
use Features\Auth\SocialLogin\Infrastructure\ProviderUser;
use Features\Auth\SocialLogin\Infrastructure\SocialProviders;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Decides what a social sign-in does. Every rule about which account a
 * Google or GitHub identity may reach lives here:
 *
 * - an address the provider did not verify is refused;
 * - an identity already linked signs in its user (matched on the provider's
 *   user id, never on the e-mail);
 * - an unknown address creates an account without a password;
 * - `connect` links the identity to the signed-in user who started the flow.
 */
class SocialSignIn
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{provider: string, redirect_uri: string, intent: string, user_id: ?string, verifier: string}  $state
     *
     * @throws ValidationException
     */
    public function handle(ProviderUser $account, array $state): SocialSignInResult
    {
        if (! $account->emailVerified) {
            throw ValidationException::withMessages([
                'email' => [__('Your :provider e-mail address is not verified. Verify it there, then try again.', ['provider' => SocialProviders::label($account->provider)])],
            ]);
        }

        if ($state['intent'] === 'connect') {
            return $this->connect($account, $state['user_id']);
        }

        $identity = $this->identity($account);

        if ($identity !== null) {
            return $this->signIn($identity->user, $account->provider);
        }

        $existing = User::query()->withTrashed()->where('email', $account->email)->first();

        if ($existing !== null) {
            return $this->existingAccount($existing, $account);
        }

        return $this->signIn($this->signUp($account), $account->provider, newUser: true);
    }

    /**
     * An account already uses the provider's address.
     *
     * @throws ValidationException
     */
    protected function existingAccount(User $user, ProviderUser $account): SocialSignInResult
    {
        throw ValidationException::withMessages([
            'email' => [__('An account with this e-mail address already exists.')],
        ]);
    }

    public function signIn(User $user, string $provider, bool $newUser = false): SocialSignInResult
    {
        if ($user->hasTwoFactorEnabled()) {
            return SocialSignInResult::twoFactorRequired($user, $user->createJwtToken());
        }

        $token = LoginUserHandler::issueToken($user);

        LoginSucceeded::dispatch('social:'.$provider, $user, false);

        return SocialSignInResult::authenticated($user, $token, $newUser);
    }

    public function link(User $user, ProviderUser $account): SocialIdentity
    {
        /** @var SocialIdentity $identity */
        $identity = $user->socialIdentities()->create([
            'provider' => $account->provider,
            'provider_user_id' => $account->id,
            'email' => $account->email,
        ]);

        $user->notify(new SignInMethodAddedNotification(SocialProviders::label($account->provider)));

        $this->audit->action('auth.social.linked', $user, ['provider' => $account->provider]);

        return $identity;
    }

    private function identity(ProviderUser $account): ?SocialIdentity
    {
        return SocialIdentity::query()
            ->with('user')
            ->where('provider', $account->provider)
            ->where('provider_user_id', $account->id)
            ->first();
    }

    /**
     * @throws ValidationException
     */
    private function connect(ProviderUser $account, ?string $userId): SocialSignInResult
    {
        $user = $userId ? User::query()->find($userId) : null;

        if ($user === null) {
            throw ValidationException::withMessages(['state' => [__('This sign-in has expired. Please start again.')]]);
        }

        $identity = $this->identity($account);

        if ($identity !== null && $identity->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'provider' => [__('This :provider account is already linked to another user.', ['provider' => SocialProviders::label($account->provider)])],
            ]);
        }

        if ($identity === null && $user->socialIdentities()->where('provider', $account->provider)->exists()) {
            throw ValidationException::withMessages([
                'provider' => [__('Your account is already connected to :provider. Disconnect it first.', ['provider' => SocialProviders::label($account->provider)])],
            ]);
        }

        if ($identity === null) {
            $this->link($user, $account);
        }

        return SocialSignInResult::connected($user);
    }

    private function signUp(ProviderUser $account): User
    {
        return DB::transaction(function () use ($account) {
            $user = new User;
            $user->forceFill([
                'name' => $account->name,
                'email' => $account->email,
                'password' => null,
                'locale' => app()->getLocale(),
                'email_verified_at' => now(),
                'email_first_verified_at' => now(),
            ])->save();

            $user->assignDefaultRole();

            $user->socialIdentities()->create([
                'provider' => $account->provider,
                'provider_user_id' => $account->id,
                'email' => $account->email,
            ]);

            $this->audit->action('auth.social.signed_up', $user, ['provider' => $account->provider]);

            UserRegisterSucceeded::dispatch($user);

            return $user->refresh();
        });
    }
}
