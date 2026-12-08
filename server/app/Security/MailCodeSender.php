<?php

namespace App\Security;

use Illuminate\Support\Facades\Mail;
use SensitiveParameter;
use Throwable;
use ZionEX\Platform\Identity\CodeSender;
use ZionEX\Platform\Identity\SignInCode;
use ZionEX\Platform\Identity\TwoStepUser;

/** Sign-in codes by e-mail. WhatsApp and SMS join in part 6 (communication). */
final class MailCodeSender implements CodeSender
{
    public function send(TwoStepUser $user, #[SensitiveParameter] string $code, int $minutes): ?string
    {
        $to = $user->getAppAuthenticationHolderName();
        $app = (string) config('ecclesia.name');
        try {
            Mail::raw("Your {$app} sign-in code is {$code}. It works once, for {$minutes} minutes. If you did not try to sign in, tell your administrator.",
                fn ($m) => $m->to($to)->subject("Your {$app} sign-in code"));
        } catch (Throwable) {
            return null;
        }

        return 'e-mail '.SignInCode::maskEmail($to);
    }
}
