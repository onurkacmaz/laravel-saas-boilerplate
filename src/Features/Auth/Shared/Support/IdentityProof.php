<?php

namespace Features\Auth\Shared\Support;

use App\Models\User;
use Features\Auth\TwoFactorAuth\Infrastructure\Support\TwoFactor;
use Illuminate\Support\Facades\Hash;

/**
 * Checks one proof that a person controls an account: its password, one of
 * its passkeys, a TOTP code or a code e-mailed to its address.
 *
 * Used to confirm a session before a sensitive action and to link a social
 * account to an existing user.
 */
class IdentityProof
{
    public const string PASSWORD = 'password';

    public const string PASSKEY = 'passkey';

    public const string TOTP = 'totp';

    public const string EMAIL_CODE = 'email_code';

    public function __construct(
        private readonly TwoFactor $twoFactor,
    ) {}

    /**
     * @param  array{password?: mixed, code?: mixed, email_code?: mixed, passkey?: mixed}  $proof
     */
    public function verify(User $user, array $proof, string $emailCodePurpose): bool
    {
        if (is_string($proof['password'] ?? null)) {
            return $user->hasPassword() && Hash::check($proof['password'], (string) $user->password);
        }

        if (is_string($proof['code'] ?? null)) {
            return $user->hasTwoFactorEnabled() && $this->twoFactor->verifyFreshCode($user, $proof['code']);
        }

        if (is_string($proof['email_code'] ?? null)) {
            return EmailCode::verify($user, $emailCodePurpose, $proof['email_code']);
        }

        if (is_array($proof['passkey'] ?? null)) {
            return $this->verifyPasskey($user, $proof['passkey']);
        }

        return false;
    }

    /**
     * The proofs this user can give, strongest first. An e-mailed code is
     * always possible.
     *
     * @return list<string>
     */
    public function methods(User $user): array
    {
        return array_values(array_filter([
            $user->hasPassword() ? self::PASSWORD : null,
            $user->passkeys()->exists() ? self::PASSKEY : null,
            $user->hasTwoFactorEnabled() ? self::TOTP : null,
            self::EMAIL_CODE,
        ]));
    }

    /**
     * Passkey assertions are verified once passkey support is in place.
     *
     * @param  array<string, mixed>  $passkey
     */
    protected function verifyPasskey(User $user, array $passkey): bool
    {
        return false;
    }
}
