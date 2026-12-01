<?php

namespace App\Http\Controllers\Auth;

use App\Models\Users\User;
use App\Mail\WelcomeToOpenLitterMap;
use App\Events\UserSignedUp;
use App\Services\RecaptchaVerifier;
use App\Services\UsernameGeneratorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Traits\ResolvesUserProfile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Auth\Events\Registered;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class RegisterController extends Controller
{
    use ResolvesUserProfile;
    protected string $redirectTo = '/upload';

    public function __construct()
    {
        $this->middleware('guest')->except(['confirmEmail']);
    }

    protected function create(array $data): User
    {
        $username = ! empty($data['username'])
            ? $data['username']
            : UsernameGeneratorService::generate();

        return User::create([
            'name' => null,
            'username' => $username,
            'email' => $data['email'],
            'password' => $data['password'],
            'remaining_teams' => 1,
        ]);
    }

    /**
     * Handle a registration request for both web and API.
     *
     * Returns a Sanctum token for mobile clients and also logs in
     * the session for SPA clients.
     *
     * @throws ValidationException
     */
    public function register(Request $request, RecaptchaVerifier $captcha): JsonResponse
    {
        if ($this->hasBlockedUserAgent($request)) {
            return $this->rejectSignup(
                'user_agent',
                'We could not create your account. Please update your browser and try again.'
            );
        }

        $this->validate($request, [
            'username' => 'sometimes|nullable|string|min:3|max:255|unique:users|regex:/^[a-zA-Z0-9_-]+$/',
            'email' => 'required|email|max:75|unique:users',
            'password' => ['required', Password::min(8)],
        ]);

        if ($refusal = $this->refuseWithoutValidCaptcha($request, $captcha)) {
            return $refusal;
        }

        event(new Registered($user = $this->create($request->all())));

        if ($user->emailsub !== 0) {
            Mail::to($request->email)->send(new WelcomeToOpenLitterMap($user));
        }

        event(new UserSignedUp(now()));

        Auth::login($user);

        $token = $user->createToken('mobile');

        // Build full profile data (same shape as POST /api/auth/token)
        $profileData = $this->buildFullProfileData($user);

        return response()->json([
            'token' => $token->plainTextToken,
            ...$profileData,
        ]);
    }

    /**
     * True when the client claims to be a browser on the configured block list.
     * A missing User-Agent header is never blocked.
     */
    private function hasBlockedUserAgent(Request $request): bool
    {
        $pattern = (string) config('auth.signup.blocked_user_agents');
        $userAgent = (string) $request->userAgent();

        if ($pattern === '' || $userAgent === '') {
            return false;
        }

        return preg_match($pattern, $userAgent) === 1;
    }

    /**
     * Apply the signup captcha rule for the configured mode: `off` skips it,
     * `report` verifies and logs the result, `enforce` also refuses anything
     * that is not a valid token.
     */
    private function refuseWithoutValidCaptcha(Request $request, RecaptchaVerifier $captcha): ?JsonResponse
    {
        $mode = config('auth.signup.captcha_mode');

        if ($mode === 'off') {
            return null;
        }

        $result = $captcha->verify($request->input('g-recaptcha-response'));

        Log::info('signup.captcha', ['mode' => $mode, 'result' => $result]);

        if ($mode === 'report' || $result === RecaptchaVerifier::VALID) {
            return null;
        }

        if ($result === RecaptchaVerifier::UNAVAILABLE) {
            return $this->rejectSignup(
                'captcha_unavailable',
                'We could not verify you right now. Please try again in a moment.',
                'general',
                503
            );
        }

        return $this->rejectSignup(
            'captcha_'.$result,
            'Create your account at '.rtrim((string) config('app.url'), '/').'/signup, then sign in to the app.',
            'g-recaptcha-response'
        );
    }

    /**
     * Refuse a signup before anything is created. The mobile app shows the
     * top-level `message`; the web form reads `errors`.
     */
    private function rejectSignup(
        string $reason,
        string $message,
        string $errorKey = 'general',
        int $status = 422
    ): JsonResponse {
        Log::warning('signup.blocked', ['reason' => $reason]);

        return response()->json([
            'message' => $message,
            'errors' => [$errorKey => [$message]],
        ], $status);
    }

    /**
     * The user clicked the confirm email link.
     */
    public function confirmEmail($token)
    {
        /** @var User $user */
        $user = User::whereToken($token)->first();

        $verified = $user && $user->confirmEmail();

        return redirect('/?verified=' . ($verified ? '1' : '0'));
    }
}
