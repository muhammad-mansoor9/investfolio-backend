<?php

namespace App\Authentication\Verification;

use App\Authentication\AuthenticationHooks;
use App\Authentication\Notifications\VerifyEmailLink;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Throwable;

// Verification by an emailed signed link (config authentication.verification.mode = link). The app registers a GET
// route named config('authentication.verification.link_route') with {id} and {hash} parameters, calls verify() in it
// and redirects to its own page with the status.
class EmailLinks
{
    public function __construct(private AuthenticationHooks $hooks) {}

    public static function minutes(): int
    {
        return (int) config('authentication.verification.link_minutes', 60);
    }

    // Signed relative to the path, so the signature survives a TLS-terminating proxy; APP_URL supplies the host.
    public static function url(Model $user): string
    {
        return rtrim((string) config('app.url'), '/').URL::temporarySignedRoute(
            config('authentication.verification.link_route'),
            now()->addMinutes(self::minutes()),
            ['id' => $user->getKey(), 'hash' => sha1((string) $user->email)],
            false,
        );
    }

    // False when the email could not be sent (logged).
    public function send(Model $user): bool
    {
        try {
            $user->notify(new VerifyEmailLink);

            return true;
        } catch (Throwable $e) {
            Log::error('Verification email failed', ['user_id' => $user->getKey(), 'error' => $e->getMessage()]);

            return false;
        }
    }

    // 'verified' | 'invalid' | 'expired'. A link for an address the account no longer has is invalid.
    public function verify(Request $request, string $id, string $hash): string
    {
        if (! URL::hasCorrectSignature($request, false)) {
            return 'invalid';
        }

        if (! URL::signatureHasNotExpired($request)) {
            return 'expired';
        }

        $model = config('authentication.user_model');
        $user = $model::find($id);

        if (! $user || ! hash_equals(sha1((string) $user->email), $hash)) {
            return 'invalid';
        }

        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
            $this->hooks->emailVerified($user);
        }

        return 'verified';
    }
}
