<?php

namespace KoderiaCreativeLab\MoodleBridge\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class MoodleOAuthController extends Controller
{
    /**
     * OAuth 2 Authorization Endpoint: issues a short-lived code for the authenticated portal user.
     */
    public function authorize(Request $request): RedirectResponse
    {
        $configuredClientId = (string) config('moodle.oauth.client_id', '');
        $clientId           = (string) $request->query('client_id', '');
        $redirectUri        = (string) $request->query('redirect_uri', '');
        $state              = (string) $request->query('state', '');

        if ($configuredClientId !== '' && !hash_equals($configuredClientId, $clientId)) {
            abort(403, 'Invalid OAuth client_id.');
        }

        if ($redirectUri === '' || !filter_var($redirectUri, FILTER_VALIDATE_URL)) {
            abort(400, 'Invalid redirect_uri.');
        }

        $user = $this->resolveAuthenticatedUser();
        if (!$user) {
            return redirect()->guest(url('/login'));
        }

        $code = Str::random(64);
        $ttl  = (int) config('moodle.oauth.code_ttl', 120);

        Cache::put("moodle_oauth_code:{$code}", $this->buildUserClaims($user), now()->addSeconds($ttl));

        $separator = str_contains($redirectUri, '?') ? '&' : '?';
        $target    = $redirectUri . $separator . http_build_query(array_filter([
            'code'  => $code,
            'state' => $state,
        ], fn($v) => $v !== ''));

        return redirect()->away($target);
    }

    /**
     * OAuth 2 Token Endpoint: exchanges authorization code for a Bearer access token.
     */
    public function token(Request $request): JsonResponse
    {
        $clientId     = (string) ($request->getUser() ?: $request->input('client_id', ''));
        $clientSecret = (string) ($request->getPassword() ?: $request->input('client_secret', ''));

        $configuredClientId     = (string) config('moodle.oauth.client_id', '');
        $configuredClientSecret = (string) config('moodle.oauth.client_secret', '');

        if ($configuredClientId !== '' && !hash_equals($configuredClientId, $clientId)) {
            return response()->json(['error' => 'invalid_client'], 401);
        }

        if ($configuredClientSecret !== '' && !hash_equals($configuredClientSecret, $clientSecret)) {
            return response()->json(['error' => 'invalid_client'], 401);
        }

        $code = (string) $request->input('code', '');
        if ($code === '') {
            return response()->json(['error' => 'invalid_request'], 400);
        }

        $claims = Cache::pull("moodle_oauth_code:{$code}");
        if (!is_array($claims)) {
            return response()->json(['error' => 'invalid_grant'], 400);
        }

        $accessToken = Str::random(64);
        $ttl         = (int) config('moodle.oauth.token_ttl', 300);

        Cache::put("moodle_oauth_token:{$accessToken}", $claims, now()->addSeconds($ttl));

        return response()->json([
            'access_token' => $accessToken,
            'token_type'   => 'Bearer',
            'expires_in'   => $ttl,
        ]);
    }

    /**
     * OAuth 2 UserInfo Endpoint: returns Moodle-compatible user profile claims.
     */
    public function userinfo(Request $request): JsonResponse
    {
        $token = $request->bearerToken() ?: (string) $request->query('access_token', '');
        if ($token === '') {
            return response()->json(['error' => 'invalid_token'], 401);
        }

        $claims = Cache::get("moodle_oauth_token:{$token}");
        if (!is_array($claims)) {
            return response()->json(['error' => 'invalid_token'], 401);
        }

        return response()->json($claims);
    }

    protected function resolveAuthenticatedUser()
    {
        foreach ((array) config('moodle.oauth.guards', ['student', 'staff', 'web']) as $guard) {
            try {
                if (Auth::guard($guard)->check()) {
                    return Auth::guard($guard)->user();
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return Auth::user();
    }

    protected function buildUserClaims($user): array
    {
        $applicant = method_exists($user, 'applicant') ? $user->applicant : null;

        $username  = (string) ($user->username ?? $user->matric_number ?? $user->staffId ?? $user->email);
        $firstname = (string) ($user->firstname ?? $user->othernames ?? $applicant?->othernames ?? 'User');
        $lastname  = (string) ($user->lastname ?? $applicant?->lastname ?? 'Portal');

        return [
            'sub'       => (string) ($user->moodle_user_id ?? $user->getKey()),
            'username'  => $username,
            'email'     => (string) ($user->email ?? ''),
            'firstname' => $firstname,
            'lastname'  => $lastname,
        ];
    }
}
