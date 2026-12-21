<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
    @include('header')
    <body>
        <div id="app">
            @yield('content')
        </div>
    </body>

    <script src="/js/session-sync.js?v=2" @if (session('logged_out') && !$auth) data-logged-out @endif></script>
    <script>
        @if (\App\Services\Clustering\MapYear::visible())
            window.mapYears = @js([\App\Services\Clustering\MapYear::FIRST, \App\Services\Clustering\MapYear::current()]);
        @endif
        window.mapSummaryEnabled = @json(config('clustering.map_summary'));
        window.initialProps = {!! json_encode([
            'auth'           => $auth ?? false,
            'user'           => $user ?? null,
            'impersonating'  => $impersonating ?? false,
        ]) !!};

        window.signupCaptcha = {!! json_encode([
            'enabled' => config('auth.signup.captcha'),
            'siteKey' => config('auth.signup.captcha') ? config('captcha.sitekey') : null,
        ]) !!};
    </script>

    <script src="https://js.stripe.com/v3"></script>
</html>
