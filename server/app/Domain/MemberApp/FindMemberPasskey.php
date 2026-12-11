<?php

namespace App\Domain\MemberApp;

use App\Models\MemberPasskey;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Spatie\LaravelPasskeys\Models\Passkey;
use Webauthn\PublicKeyCredential;

/** spatie's passkey check, looking only among members' passkeys (never staff's). */
final class FindMemberPasskey extends FindPasskeyToAuthenticateAction
{
    protected function findPasskey(PublicKeyCredential $publicKeyCredential): ?Passkey
    {
        return MemberPasskey::query()->firstWhere('credential_id', MemberPasskey::encodeCredentialId($publicKeyCredential->rawId));
    }
}
