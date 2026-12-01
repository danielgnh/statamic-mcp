<?php

use Danielgnh\StatamicMcp\Tests\RegistersOAuthProbeRoute;
use Danielgnh\StatamicMcp\Tests\Support\OAuthFixtures;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passport\Exceptions\AuthenticationException as PassportAuthenticationException;
use Statamic\Facades\User;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

uses(RegistersOAuthProbeRoute::class);

beforeEach(function () {
    OAuthFixtures::migratePassport();

    $private = OAuthFixtures::rsaPrivateKey();

    config([
        'passport.private_key' => $private,
        'passport.public_key' => openssl_pkey_get_details(openssl_pkey_get_private($private))['key'],
    ]);

    $this->siteGuestRedirect = (new ReflectionProperty(AuthenticationException::class, 'redirectToCallback'))->getValue();

    AuthenticationException::redirectUsing(fn () => route('login'));

    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Claude',
        'redirect_uris' => ['https://client.example.com/callback'],
    ])->assertCreated()->json('client_id');

    $this->authorizeUrl = url('/oauth/authorize').'?'.http_build_query([
        'client_id' => $client,
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', Str::random(64), true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'guest-state',
    ]);
});

afterEach(function () {
    (new ReflectionProperty(AuthenticationException::class, 'redirectToCallback'))->setValue(null, $this->siteGuestRedirect);
});

it('sends a guest on the authorize page to the Control Panel login and back to consent', function () {
    config(['auth.providers.users.driver' => 'statamic']);
    Auth::forgetGuards();

    $this->get($this->authorizeUrl)->assertRedirect(cp_route('login'));

    expect(session('url.intended'))->toBe($this->authorizeUrl);

    tap(User::make()->email('editor@site.test')->password('secret-password')->makeSuper())->save();

    $this->withoutMiddleware(ValidateCsrfToken::class)
        ->post(cp_route('login'), ['email' => 'editor@site.test', 'password' => 'secret-password'])
        ->assertRedirect($this->authorizeUrl);

    $this->get($this->authorizeUrl)->assertOk()->assertSee('Claude');
});

it('keeps the 401 for a guest that asks the authorize route for JSON', function () {
    $this->getJson($this->authorizeUrl)->assertUnauthorized();
});

it('sends a guest to the Control Panel login when the site has no guest redirect at all', function () {
    AuthenticationException::redirectUsing(fn () => null);

    $this->get($this->authorizeUrl)->assertRedirect(cp_route('login'));
});

it("leaves a site's own login route in charge of the authorize page", function () {
    Route::get('/site-login', fn () => 'site login')->name('login');
    app('router')->getRoutes()->refreshNameLookups();

    $this->get($this->authorizeUrl)->assertRedirect('/site-login');
});

it("leaves a site's own guest redirect in charge of the authorize page", function () {
    AuthenticationException::redirectUsing(fn () => '/members/sign-in');

    $this->get($this->authorizeUrl)->assertRedirect('/members/sign-in');
});

it('leaves guest redirects outside the authorize page to the site', function () {
    app(ExceptionHandler::class)->render(Request::create('/api/orders'), new PassportAuthenticationException);
})->throws(RouteNotFoundException::class, 'Route [login] not defined.');

it('leaves the authorize page alone when the Control Panel is turned off', function () {
    config(['statamic.cp.enabled' => false]);

    expect($this->get($this->authorizeUrl)->exception?->getMessage())->toBe('Route [login] not defined.');
});

it('leaves an exception handler that is not a Laravel handler working', function () {
    app()->bind(ExceptionHandler::class, fn () => new class implements ExceptionHandler
    {
        public function report(Throwable $e) {}

        public function shouldReport(Throwable $e)
        {
            return true;
        }

        public function render($request, Throwable $e)
        {
            return response('decorated', 500);
        }

        public function renderForConsole($output, Throwable $e) {}
    });

    expect(app(ExceptionHandler::class)->render(request(), new RuntimeException)->getContent())->toBe('decorated');
});

it("leaves a site's exception handler that redirects guests itself in charge of the authorize page", function () {
    app()->bind(ExceptionHandler::class, fn ($app) => new class($app) extends Handler
    {
        protected function unauthenticated($request, AuthenticationException $exception)
        {
            return redirect()->guest('/members/login');
        }
    });

    $this->get($this->authorizeUrl)->assertRedirect('/members/login');
});
