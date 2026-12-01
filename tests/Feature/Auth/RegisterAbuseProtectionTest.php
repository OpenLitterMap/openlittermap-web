<?php

namespace Tests\Feature\Auth;

use App\Models\Users\User;
use App\Services\RecaptchaVerifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RegisterAbuseProtectionTest extends TestCase
{
    private const BLOCKED_MESSAGE = 'We could not create your account. Please update your browser and try again.';

    private const CAPTCHA_MESSAGE = 'Create your account at https://openlittermap.com/signup, then sign in to the app.';

    private const UNAVAILABLE_MESSAGE = 'We could not verify you right now. Please try again in a moment.';

    private const ROUTES = ['/api/auth/register', '/api/register'];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Http::preventStrayRequests();

        config([
            'app.url' => 'https://openlittermap.com',
            'captcha.secret' => 'test-secret',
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
     * User agents taken from fake signups logged on production, 30 Nov – 1 Dec 2026.
     *
     * @return array<string, array{string}>
     */
    public static function obsoleteUserAgents(): array
    {
        return [
            'Arora on Linux' => ['Mozilla/5.0 (X11; U; Linux; pt-PT) AppleWebKit/523.15 (KHTML, like Gecko, Safari/419.3)  Arora/0.4'],
            'Arora on Windows' => ['Mozilla/5.0 (Windows; U; Windows NT 6.0; en-MY) AppleWebKit/527+ (KHTML, like Gecko, Safari/419.3)  Arora/0.10.0'],
            'BonEcho' => ['Mozilla/5.0 (Windows; U; Windows NT 5.1; en-US; rv:1.8.1a3) Gecko/20060526 BonEcho/2.0a3'],
            'Camino' => ['Mozilla/5.0 (Macintosh; U; Intel Mac OS X; en; rv:1.8.1.24) Gecko/20100305 Camino/1.6.11 (like Firefox/2.0.0.24)'],
            'Cheshire' => ['Mozilla/5.0 (Macintosh; U; Intel Mac OS X; en) AppleWebKit/419 (KHTML, like Gecko, Safari/419.3) Cheshire/1.0.ALPHA'],
            'IE 5.5 on AOL 4' => ['Mozilla/4.0 (compatible; MSIE 5.5; AOL 4.0; Windows 95)'],
            'IE 6 with Acoo' => ['Mozilla/4.0 (compatible; MSIE 6.0; Windows NT 5.1; SV1; Acoo Browser; .NET CLR 1.1.4322; .NET CLR 2.0.50727)'],
            'IE 8 with Acoo' => ['Mozilla/4.0 (compatible; MSIE 8.0; Windows NT 5.1; Trident/4.0; GTB6; Acoo Browser; .NET CLR 1.1.4322; .NET CLR 2.0.50727)'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function acceptedUserAgents(): array
    {
        return [
            'Chrome' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36'],
            'Firefox' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:140.0) Gecko/20100101 Firefox/140.0'],
            'Safari on Mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Safari/605.1.15'],
            'Safari on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1'],
            'IE 11' => ['Mozilla/5.0 (Windows NT 10.0; WOW64; Trident/7.0; rv:11.0) like Gecko'],
            'UC Browser on Android' => ['Mozilla/5.0 (Linux; U; Android 13; en-US; SM-A536E) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/123.0.0.0 UCBrowser/13.8.0 Mobile Safari/537.36'],
            'Android app client' => ['okhttp/4.12.0'],
            'iOS app client' => ['OpenLitterMap/7.11.3 CFNetwork/1568.200.51 Darwin/24.1.0'],
            'no user agent' => [''],
        ];
    }

    /**
     * @dataProvider obsoleteUserAgents
     */
    public function test_signup_with_an_obsolete_user_agent_is_refused_on_both_routes(string $userAgent): void
    {
        foreach (self::ROUTES as $route) {
            $this->withHeaders(['User-Agent' => $userAgent])
                ->postJson($route, $this->validPayload())
                ->assertStatus(422)
                ->assertJsonPath('message', self::BLOCKED_MESSAGE)
                ->assertJsonPath('errors.general.0', self::BLOCKED_MESSAGE);
        }

        $this->assertNothingCreated();
    }

    /**
     * @dataProvider acceptedUserAgents
     */
    public function test_signup_with_a_current_app_or_missing_user_agent_is_accepted(string $userAgent): void
    {
        $this->withHeaders(['User-Agent' => $userAgent])
            ->postJson('/api/auth/register', $this->validPayload())
            ->assertStatus(200)
            ->assertJsonStructure(['token', 'user']);

        $this->assertDatabaseHas('users', ['email' => 'test@example.com']);
    }

    public function test_a_refused_signup_is_logged_with_its_reason_and_nothing_else(): void
    {
        Log::spy();

        $this->withHeaders(['User-Agent' => 'Mozilla/4.0 (compatible; MSIE 5.5; AOL 4.0; Windows 95)'])
            ->postJson('/api/auth/register', $this->validPayload())
            ->assertStatus(422);

        Log::shouldHaveReceived('warning')
            ->once()
            ->with('signup.blocked', ['reason' => 'user_agent']);
    }

    public function test_an_empty_pattern_switches_the_rule_off(): void
    {
        config(['auth.signup.blocked_user_agents' => '']);

        $this->withHeaders(['User-Agent' => 'Mozilla/4.0 (compatible; MSIE 5.5; AOL 4.0; Windows 95)'])
            ->postJson('/api/auth/register', $this->validPayload())
            ->assertStatus(200);

        $this->assertSame(1, User::count());
    }

    private function captchaMode(string $mode): void
    {
        config(['auth.signup.captcha_mode' => $mode]);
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

    public function test_enforce_refuses_a_missing_token_on_both_routes_without_calling_google(): void
    {
        $this->captchaMode('enforce');
        Http::fake();

        foreach (self::ROUTES as $route) {
            $this->postJson($route, $this->validPayload())
                ->assertStatus(422)
                ->assertJsonPath('message', self::CAPTCHA_MESSAGE)
                ->assertJsonValidationErrors(['g-recaptcha-response']);
        }

        Http::assertNothingSent();
        $this->assertNothingCreated();
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function malformedTokens(): array
    {
        return [
            'empty string' => [''],
            'array' => [['a', 'b']],
            'number' => [123],
        ];
    }

    /**
     * @dataProvider malformedTokens
     */
    public function test_enforce_refuses_a_malformed_token_without_calling_google(mixed $token): void
    {
        $this->captchaMode('enforce');
        Http::fake();

        $this->postJson('/api/auth/register', $this->validPayload(['g-recaptcha-response' => $token]))
            ->assertStatus(422);

        Http::assertNothingSent();
        $this->assertNothingCreated();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidTokenReplies(): array
    {
        return [
            'invalid token' => [['success' => false, 'error-codes' => ['invalid-input-response']]],
            'expired or reused token' => [['success' => false, 'error-codes' => ['timeout-or-duplicate']]],
            'token for another site' => [['success' => true, 'hostname' => 'evil.example']],
            'no hostname in reply' => [['success' => true]],
        ];
    }

    /**
     * @dataProvider invalidTokenReplies
     *
     * @param  array<string, mixed>  $reply
     */
    public function test_enforce_refuses_an_invalid_token_on_both_routes(array $reply): void
    {
        $this->captchaMode('enforce');
        $this->fakeGoogle($reply);

        foreach (self::ROUTES as $route) {
            $this->postJson($route, $this->validPayload(['g-recaptcha-response' => 'token']))
                ->assertStatus(422)
                ->assertJsonPath('message', self::CAPTCHA_MESSAGE)
                ->assertJsonValidationErrors(['g-recaptcha-response']);
        }

        $this->assertNothingCreated();
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function unavailableReplies(): array
    {
        return [
            'bad secret' => [['success' => false, 'error-codes' => ['invalid-input-secret']], 200],
            'missing secret' => [['success' => false, 'error-codes' => ['missing-input-secret']], 200],
            'bad request' => [['success' => false, 'error-codes' => ['bad-request']], 200],
            'unknown error code' => [['success' => false, 'error-codes' => ['something-new']], 200],
            'success with a quota error' => [['success' => true, 'hostname' => 'openlittermap.com', 'error-codes' => ['over-free-quota']], 200],
            'failure with no reason' => [['success' => false], 200],
            'unreadable reply' => [[], 200],
            'server error' => [['success' => true, 'hostname' => 'openlittermap.com'], 500],
        ];
    }

    /**
     * @dataProvider unavailableReplies
     *
     * @param  array<string, mixed>  $reply
     */
    public function test_enforce_returns_503_and_creates_nothing_when_verification_is_unavailable(array $reply, int $status): void
    {
        $this->captchaMode('enforce');
        $this->fakeGoogle($reply, $status);

        $this->postJson('/api/auth/register', $this->validPayload(['g-recaptcha-response' => 'token']))
            ->assertStatus(503)
            ->assertJsonPath('message', self::UNAVAILABLE_MESSAGE);

        $this->assertNothingCreated();
    }

    public function test_enforce_returns_503_when_google_cannot_be_reached(): void
    {
        $this->captchaMode('enforce');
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
     * @dataProvider incompleteConfigurations
     *
     * @param  array<string, mixed>  $config
     */
    public function test_enforce_returns_503_without_calling_google_when_it_is_not_configured(array $config): void
    {
        $this->captchaMode('enforce');
        config($config);
        Http::fake();

        $this->postJson('/api/auth/register', $this->validPayload(['g-recaptcha-response' => 'token']))
            ->assertStatus(503)
            ->assertJsonPath('message', self::UNAVAILABLE_MESSAGE);

        Http::assertNothingSent();
        $this->assertNothingCreated();
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function configuredModes(): array
    {
        return [
            'unset' => [null, 'off'],
            'empty' => ['', 'off'],
            'off' => ['off', 'off'],
            'report' => ['report', 'report'],
            'enforce' => ['enforce', 'enforce'],
            'capitals and spaces' => [' Report ', 'report'],
            'misspelled enforce' => ['enforced', 'enforce'],
            'misspelled report' => ['reprot', 'enforce'],
            'true' => ['true', 'enforce'],
        ];
    }

    /**
     * @dataProvider configuredModes
     */
    public function test_an_unrecognised_mode_fails_closed(mixed $configured, string $expected): void
    {
        $this->assertSame($expected, RecaptchaVerifier::mode($configured));
    }

    public function test_an_unset_mode_enforces_in_production_only(): void
    {
        $this->assertSame('enforce', RecaptchaVerifier::mode(null, 'production'));
        $this->assertSame('enforce', RecaptchaVerifier::mode('', 'production'));
        $this->assertSame('off', RecaptchaVerifier::mode(null, 'local'));
        $this->assertSame('off', RecaptchaVerifier::mode(null, 'testing'));
        $this->assertSame('off', RecaptchaVerifier::mode('off', 'production'));
        $this->assertSame('report', RecaptchaVerifier::mode('report', 'production'));
        $this->assertSame('enforce', RecaptchaVerifier::mode('enforce', 'local'));
    }

    public function test_enforce_accepts_a_valid_token_and_sends_google_no_ip_address(): void
    {
        $this->captchaMode('enforce');
        $this->fakeGoogle(['success' => true, 'hostname' => 'openlittermap.com']);

        $this->postJson('/api/auth/register', $this->validPayload(['g-recaptcha-response' => 'good-token']))
            ->assertStatus(200)
            ->assertJsonStructure(['token', 'user']);

        $this->assertDatabaseHas('users', ['email' => 'test@example.com']);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === RecaptchaVerifier::VERIFY_URL
            && $request->data() === ['secret' => 'test-secret', 'response' => 'good-token']);
    }

    public function test_a_bad_email_is_reported_without_spending_the_token(): void
    {
        $this->captchaMode('enforce');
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

    /**
     * @return array<string, array{array<string, mixed>, callable|array<string, mixed>|null, string}>
     */
    public static function reportOutcomes(): array
    {
        return [
            'missing' => [[], null, 'missing'],
            'valid' => [['g-recaptcha-response' => 'token'], ['success' => true, 'hostname' => 'openlittermap.com'], 'valid'],
            'invalid' => [['g-recaptcha-response' => 'token'], ['success' => false, 'error-codes' => ['timeout-or-duplicate']], 'invalid'],
            'unavailable' => [['g-recaptcha-response' => 'token'], ['success' => false, 'error-codes' => ['invalid-input-secret']], 'unavailable'],
        ];
    }

    /**
     * @dataProvider reportOutcomes
     *
     * @param  array<string, mixed>  $extra
     * @param  array<string, mixed>|null  $reply
     */
    public function test_report_mode_never_refuses_and_logs_the_outcome(array $extra, ?array $reply, string $outcome): void
    {
        $this->captchaMode('report');
        $reply === null ? Http::fake() : $this->fakeGoogle($reply);
        Log::spy();

        $this->postJson('/api/auth/register', $this->validPayload($extra))
            ->assertStatus(200);

        $this->assertSame(1, User::count());

        Log::shouldHaveReceived('info')
            ->once()
            ->with('signup.captcha', ['mode' => 'report', 'result' => $outcome]);
    }

    public function test_off_mode_ignores_the_token_and_never_calls_google(): void
    {
        $this->captchaMode('off');
        Http::fake();

        $this->postJson('/api/auth/register', $this->validPayload(['g-recaptcha-response' => 'anything']))
            ->assertStatus(200);

        Http::assertNothingSent();
    }

    public function test_the_page_receives_the_site_key_only_when_the_captcha_is_on(): void
    {
        config(['captcha.sitekey' => 'public-site-key']);

        $this->captchaMode('off');
        $this->get('/signup')->assertOk()->assertDontSee('public-site-key');

        $this->captchaMode('enforce');
        $this->get('/signup')->assertOk()
            ->assertSee('public-site-key')
            ->assertSee('"mode":"enforce"', false);
    }
}
