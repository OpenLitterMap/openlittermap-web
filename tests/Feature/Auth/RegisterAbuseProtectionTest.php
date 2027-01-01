<?php

namespace Tests\Feature\Auth;

use App\Models\Users\User;
use App\Services\RecaptchaVerifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegisterAbuseProtectionTest extends TestCase
{
    private const string CAPTCHA_MESSAGE = 'Create your account at https://openlittermap.com/signup, then sign in to the app.';

    private const string UNAVAILABLE_MESSAGE = 'We could not verify you right now. Please try again in a moment.';

    private const array ROUTES = ['/api/auth/register', '/api/register'];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Http::preventStrayRequests();

        config([
            'app.url' => 'https://openlittermap.com',
            'captcha.secret' => 'test-secret',
            'auth.signup.captcha' => true,
            'auth.signup.captcha_hostnames' => ['openlittermap.com'],
        ]);
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'email' => 'test@example.com',
            'password' => 'secret1234',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function fakeGoogle(array $body, int $status = 200): void
    {
        Http::fake([RecaptchaVerifier::VERIFY_URL => Http::response($body, $status)]);
    }

    private function assertNothingCreated(): void
    {
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertFalse(Auth::check());
        Mail::assertNothingQueued();
    }

    public static function malformedTokens(): array
    {
        return [
            'missing' => [[]],
            'empty' => [['g-recaptcha-response' => '']],
            'array' => [['g-recaptcha-response' => ['a', 'b']]],
            'number' => [['g-recaptcha-response' => 123]],
        ];
    }

    #[DataProvider('malformedTokens')]
    public function test_missing_or_malformed_tokens_are_rejected_locally(array $fields): void
    {
        Http::fake();
        foreach (self::ROUTES as $route) {
            $this->postJson($route, $this->validPayload($fields))
                ->assertStatus(422)
                ->assertJsonPath('message', self::CAPTCHA_MESSAGE)
                ->assertJsonValidationErrors(['g-recaptcha-response']);
        }

        Http::assertNothingSent();
        $this->assertNothingCreated();
    }

    public static function rejectedReplies(): array
    {
        return [
            'invalid token' => [['success' => false, 'error-codes' => ['invalid-input-response']], 422],
            'expired or reused token' => [['success' => false, 'error-codes' => ['timeout-or-duplicate']], 422],
            'another site' => [['success' => true, 'hostname' => 'other.example'], 422],
            'no hostname' => [['success' => true], 422],
            'bad secret' => [['success' => false, 'error-codes' => ['invalid-input-secret']], 503],
            'missing secret' => [['success' => false, 'error-codes' => ['missing-input-secret']], 503],
            'bad request' => [['success' => false, 'error-codes' => ['bad-request']], 503],
            'unknown error' => [['success' => false, 'error-codes' => ['something-new']], 503],
            'quota exhausted' => [['success' => true, 'hostname' => 'openlittermap.com', 'error-codes' => ['over-free-quota']], 503],
            'failure without reason' => [['success' => false], 503],
            'unreadable reply' => [[], 503],
            'provider HTTP error' => [['success' => true, 'hostname' => 'openlittermap.com'], 503, 500],
        ];
    }

    #[DataProvider('rejectedReplies')]
    public function test_both_routes_reject_unsuccessful_verification(array $reply, int $status, int $googleStatus = 200): void
    {
        $this->fakeGoogle($reply, $googleStatus);
        foreach (self::ROUTES as $route) {
            $this->postJson($route, $this->validPayload(['g-recaptcha-response' => 'token']))
                ->assertStatus($status)
                ->assertJsonPath('message', $status === 422 ? self::CAPTCHA_MESSAGE : self::UNAVAILABLE_MESSAGE)
                ->assertJsonValidationErrors([$status === 422 ? 'g-recaptcha-response' : 'general']);
        }

        $this->assertNothingCreated();
    }

    public function test_signup_returns_503_when_google_cannot_be_reached(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->postJson('/api/auth/register', $this->validPayload(['g-recaptcha-response' => 'token']))
            ->assertStatus(503)
            ->assertJsonPath('message', self::UNAVAILABLE_MESSAGE);

        $this->assertNothingCreated();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function incompleteConfigurations(): array
    {
        return [
            'no secret' => [['captcha.secret' => null]],
            'no hostnames' => [['auth.signup.captcha_hostnames' => []]],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    #[DataProvider('incompleteConfigurations')]
    public function test_signup_returns_503_without_calling_google_when_it_is_not_configured(array $config): void
    {
        config($config);
        Http::fake();

        $this->postJson('/api/auth/register', $this->validPayload(['g-recaptcha-response' => 'token']))
            ->assertStatus(503)
            ->assertJsonPath('message', self::UNAVAILABLE_MESSAGE);

        Http::assertNothingSent();
        $this->assertNothingCreated();
    }

    public static function signupRoutes(): array
    {
        return array_map(fn ($route) => [$route], self::ROUTES);
    }

    #[DataProvider('signupRoutes')]
    public function test_signup_accepts_a_valid_token_and_sends_google_no_ip_address(string $route): void
    {
        $this->fakeGoogle(['success' => true, 'hostname' => 'openlittermap.com']);

        $this->postJson($route, $this->validPayload(['g-recaptcha-response' => 'good-token']))
            ->assertStatus(200)
            ->assertJsonStructure(['token', 'user']);

        $this->assertDatabaseHas('users', ['email' => 'test@example.com']);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === RecaptchaVerifier::VERIFY_URL
            && $request->data() === ['secret' => 'test-secret', 'response' => 'good-token']);
    }

    public function test_a_bad_email_is_reported_without_spending_the_token(): void
    {
        Http::fake();

        $this->postJson('/api/auth/register', $this->validPayload([
            'email' => 'not-an-email',
            'g-recaptcha-response' => 'token',
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email'])
            ->assertJsonMissingValidationErrors(['g-recaptcha-response']);

        Http::assertNothingSent();
    }

    public function test_a_refused_signup_is_logged_with_its_reason_and_nothing_else(): void
    {
        Http::fake();
        Log::spy();

        $this->postJson('/api/auth/register', $this->validPayload())->assertStatus(422);

        Log::shouldHaveReceived('warning')->once()->with('signup.blocked', ['reason' => 'captcha_invalid']);
    }

    public function test_with_the_captcha_off_the_token_is_ignored_and_google_is_never_called(): void
    {
        config(['auth.signup.captcha' => false]);
        Http::fake();

        $this->postJson('/api/auth/register', $this->validPayload(['g-recaptcha-response' => 'anything']))
            ->assertStatus(200);

        Http::assertNothingSent();
        $this->assertSame(1, User::count());
    }

    public function test_the_page_receives_the_site_key_only_when_the_captcha_is_on(): void
    {
        $this->withoutVite();
        config(['captcha.sitekey' => 'public-site-key']);

        $this->get('/signup')->assertOk()
            ->assertSee('public-site-key')
            ->assertSee('"enabled":true', false);

        config(['auth.signup.captcha' => false]);
        $this->get('/signup')->assertOk()->assertDontSee('public-site-key');
    }
}
