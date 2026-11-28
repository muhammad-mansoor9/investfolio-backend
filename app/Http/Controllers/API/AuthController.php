<?php

namespace App\Http\Controllers\API;

use App\Models\User;
use App\Services\EntitlementService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Mansoor\Shared\Authentication\Accounts;
use Mansoor\Shared\Authentication\AuthFailure;
use Mansoor\Shared\Authentication\Google\GoogleAccounts;
use Mansoor\Shared\Authentication\Google\GoogleOAuth;
use Mansoor\Shared\Authentication\Passwords;
use Mansoor\Shared\Authentication\Verification\EmailLinks;

// Investfolio's auth endpoints. The rules (email lookup, password checks, Google linking, reset, verification
// links, the emails) are the shared Authentication module's (package mansoor/laravel-shared, config/authentication.php,
// App\Auth\AuthenticationHooks); this controller keeps the routes, the JSON and the Sanctum web tokens.
class AuthController extends BaseController
{
    // MCP connection tokens (mcp:*) live alongside these and are left alone, except when an account is
    // proven to have been unverified (Google linking or a password reset) and may belong to a squatter.
    public const WEB_TOKEN = 'psx-web';

    // Web and mobile (account API) session tokens: what the user lists, revokes and signs out everywhere.
    private const SESSION_TOKENS = [self::WEB_TOKEN, 'psx-mobile'];

    private const MAX_WEB_SESSIONS = 5;

    private const WEB_TOKEN_DAYS = 30;

    private const GOOGLE_CODE_TTL_SECONDS = 60;

    public function __construct(private Accounts $accounts) {}

    public function register(Request $request, EmailLinks $verification): JsonResponse
    {
        $request->merge(['email' => Accounts::normalizeEmail($request->input('email'))]);

        $data = $request->validate([
            'name'     => 'required|string|max:150',
            'email'    => [
                'required',
                'email',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (is_string($value) && $this->accounts->emailTaken($value)) {
                        $fail('The email has already been taken.');
                    }
                },
            ],
            'password' => ['required', 'string', 'confirmed', ...Accounts::passwordRules()],
        ]);

        try {
            $user = User::create([
                'name'              => $data['name'],
                'email'             => $data['email'],
                'password'          => $data['password'],
                'is_active'         => true,
                'email_verified_at' => null,
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->validationErrorResponse(['email' => ['The email has already been taken.']]);
        }

        $verification->send($user);
        $user->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Account created. Check your inbox to verify your email address.',
            'data'    => ['user' => self::userPayload($user), 'token' => $this->issueWebToken($user)],
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $request->merge(['email' => Accounts::normalizeEmail($request->input('email'))]);

        $data = $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        try {
            $user = $this->accounts->attempt($data['email'], $data['password']);
        } catch (AuthFailure $e) {
            return $e->reason === 'account_inactive'
                ? response()->json(['success' => false, 'message' => 'Account is deactivated.'], 403)
                : response()->json(['success' => false, 'message' => 'Invalid credentials.'], 401);
        }

        return response()->json([
            'success' => true,
            'message' => 'Login successful',
            'data'    => ['user' => self::userPayload($user), 'token' => $this->issueWebToken($user)],
        ]);
    }

    // There is no session: the anti-forgery state is bound to this browser by a short-lived httpOnly cookie
    // (config authentication.google) and checked in the callback before the code is exchanged.
    public function googleRedirect(Request $request, GoogleOAuth $google)
    {
        return $google->redirect($request);
    }

    public function googleCallback(Request $request, GoogleOAuth $google, GoogleAccounts $accounts): RedirectResponse
    {
        try {
            [$identity] = $google->callback($request);
            [$user] = $accounts->resolve($identity);
        } catch (AuthFailure $e) {
            return $this->redirectToCallback($request, $google, ['error' => match ($e->reason) {
                'invalid_state'      => 'invalid_state',
                'email_not_verified' => 'email_unverified',
                'account_inactive'   => 'account_deactivated',
                default              => 'google_failed',
            }]);
        }

        $code = Str::random(64);
        Cache::put(self::googleCodeKey($code), $user->id, self::GOOGLE_CODE_TTL_SECONDS);

        return $this->redirectToCallback($request, $google, ['code' => $code]);
    }

    public function googleExchange(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|size:64']);

        // get + forget instead of pull: only the request whose forget actually removes the entry may use it,
        // so a code raced by two requests mints one token.
        $key    = self::googleCodeKey($data['code']);
        $userId = Cache::get($key);
        $user   = $userId && Cache::forget($key) ? User::find($userId) : null;

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'This sign-in link has expired. Please try again.'], 422);
        }

        if (!$user->is_active) {
            return response()->json(['success' => false, 'message' => 'Account is deactivated.'], 403);
        }

        return response()->json([
            'success' => true,
            'message' => 'Login successful',
            'data'    => ['user' => self::userPayload($user), 'token' => $this->issueWebToken($user)],
        ]);
    }

    public function verifyEmail(Request $request, EmailLinks $verification, string $id, string $hash): RedirectResponse
    {
        return $this->redirectToVerifyPage($verification->verify($request, $id, $hash));
    }

    public function resendVerification(Request $request, EmailLinks $verification): JsonResponse
    {
        $user = $request->user();

        if ($user->email_verified_at !== null) {
            return response()->json(['success' => true, 'message' => 'Your email address is already verified.']);
        }

        if (!$verification->send($user)) {
            return response()->json(['success' => false, 'message' => 'We could not send the email right now. Please try again shortly.'], 503);
        }

        return response()->json(['success' => true, 'message' => 'Verification email sent.']);
    }

    // Always the same answer, sent after the response (Passwords::sendResetLink), so it reveals no accounts.
    public function forgotPassword(Request $request, Passwords $passwords): JsonResponse
    {
        $request->merge(['email' => Accounts::normalizeEmail($request->input('email'))]);
        $data = $request->validate(['email' => 'required|email']);

        $passwords->sendResetLink($data['email']);

        return response()->json(['success' => true, 'message' => 'If that email exists, a reset link has been sent.']);
    }

    // An unknown email and a bad token fail alike. The reset also proves the address; an account that was
    // unverified loses every token, MCP ones included (AuthenticationHooks::signOutEverywhere).
    public function resetPassword(Request $request, Passwords $passwords): JsonResponse
    {
        $data = $request->validate([
            'token'    => 'required|string',
            'email'    => 'required|email',
            'password' => ['required', 'string', 'confirmed', ...Accounts::passwordRules()],
        ]);

        try {
            $passwords->reset($data['email'], $data['token'], $data['password'], $request->ip());
        } catch (AuthFailure $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Password reset successfully. Please sign in again.']);
    }

    public function user(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => ['user' => self::userPayload($request->user())]]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['success' => true, 'message' => 'Logged out successfully']);
    }

    public function logoutAll(Request $request): JsonResponse
    {
        $request->user()->tokens()->whereIn('name', self::SESSION_TOKENS)->delete();
        return response()->json(['success' => true, 'message' => 'Logged out from all devices']);
    }

    public function sessions(Request $request): JsonResponse
    {
        $currentId = $request->user()->currentAccessToken()->id;

        $sessions = $request->user()
            ->tokens()
            ->whereIn('name', self::SESSION_TOKENS)
            ->orderByDesc('last_used_at')
            ->get(['id', 'last_used_at', 'expires_at', 'created_at'])
            ->map(fn ($token) => [
                'id'           => $token->id,
                'last_used_at' => $token->last_used_at,
                'expires_at'   => $token->expires_at,
                'created_at'   => $token->created_at,
                'is_current'   => $token->id === $currentId,
            ]);

        return response()->json(['success' => true, 'data' => $sessions]);
    }

    public function revokeSession(Request $request, string $id): JsonResponse
    {
        $deleted = $request->user()->tokens()->whereIn('name', self::SESSION_TOKENS)->where('id', $id)->delete();

        if (!$deleted) {
            return response()->json(['success' => false, 'message' => 'Session not found.'], 404);
        }

        return response()->json(['success' => true, 'message' => 'Session revoked.']);
    }

    private function issueWebToken(User $user): string
    {
        $token = $user->createToken(self::WEB_TOKEN, ['web'], now()->addDays(self::WEB_TOKEN_DAYS));
        $newId = $token->accessToken->getKey();

        $stale = $user->tokens()
            ->where('name', self::WEB_TOKEN)
            ->where('id', '!=', $newId)
            ->orderByDesc('created_at')
            ->skip(self::MAX_WEB_SESSIONS - 1)
            ->pluck('id');

        $user->tokens()
            ->where('name', self::WEB_TOKEN)
            ->where('id', '!=', $newId)
            ->where(fn ($query) => $query->whereIn('id', $stale)->orWhere('expires_at', '<', now()))
            ->delete();

        return $token->plainTextToken;
    }

    // The account as every auth answer returns it (also the account API, App\Auth\AuthenticationHooks::userPayload).
    public static function userPayload(User $user): array
    {
        return [
            'id'             => $user->id,
            'name'           => $user->name,
            'email'          => $user->email,
            'image'          => $user->image,
            'provider'       => $user->provider,
            'is_active'      => $user->is_active,
            'created_at'     => $user->created_at,
            'email_verified' => $user->email_verified_at !== null,
            'phone'          => $user->phone,
            'phone_verified' => $user->phone_verified_at !== null,
            'entitlements'   => app(EntitlementService::class)->entitlements($user),
        ];
    }

    private function redirectToCallback(Request $request, GoogleOAuth $google, array $fragment): RedirectResponse
    {
        // The Google state is single-use.
        return redirect(self::frontendUrl() . '/auth/callback#' . http_build_query($fragment))
            ->withCookie($google->forgetCookie($request));
    }

    private function redirectToVerifyPage(string $status): RedirectResponse
    {
        return redirect(self::frontendUrl() . '/auth/verify-email?status=' . $status);
    }

    private static function frontendUrl(): string
    {
        return rtrim(config('app.frontend_url'), '/');
    }

    private static function googleCodeKey(string $code): string
    {
        return 'google_login:' . hash('sha256', $code);
    }
}
