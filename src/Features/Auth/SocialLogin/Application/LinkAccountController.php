<?php

namespace Features\Auth\SocialLogin\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Auth\Shared\Support\EmailCode;
use Features\Auth\Shared\Support\IdentityProof;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

#[Group('Authentication')]
class LinkAccountController
{
    public const string EMAIL_CODE_PURPOSE = 'social-link';

    /**
     * Link a Google or GitHub account to an existing account and sign in.
     *
     * Takes the `ticket` of a `link_required` callback and a proof that the
     * existing account belongs to the person. Answers like the callback:
     * `authenticated`, or `two_factor_required` when the account has 2FA and
     * the proof was not a passkey.
     *
     * @throws InvalidLinkTicketException
     * @throws ValidationException
     */
    public function link(LinkAccountRequest $request, IdentityProof $proofs, SocialSignIn $signIn): JsonResponse
    {
        ['user' => $user, 'account' => $account, 'jti' => $jti] = LinkTicket::read((string) $request->validated('ticket'));
        $proof = $request->proof();

        if (! $proofs->verify($user, $proof, self::EMAIL_CODE_PURPOSE)) {
            throw ValidationException::withMessages([
                'proof' => [__('We could not confirm that it is you.')],
            ]);
        }

        if (! LinkTicket::markUsed($jti)) {
            throw new InvalidLinkTicketException;
        }

        $result = $signIn->linkConfirmed($user, $account, byPasskey: isset($proof['passkey']));

        return SocialSignInResponse::make($result, $account->provider);
    }

    /**
     * E-mail a code to the existing account, to prove it while linking.
     *
     * @throws InvalidLinkTicketException
     */
    public function sendEmailCode(Request $request): JsonResponse
    {
        $request->validate(['ticket' => ['required', 'string', 'max:4000']]);

        ['user' => $user] = LinkTicket::read((string) $request->input('ticket'));

        EmailCode::send($user, self::EMAIL_CODE_PURPOSE);

        return response()->json([
            'status' => 'success',
            'message' => __('We sent a code to your e-mail address.'),
        ], Response::HTTP_ACCEPTED);
    }
}
