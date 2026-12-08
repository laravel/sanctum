<?php

namespace Laravel\Sanctum\Tests\Controller;

use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase;
use Workbench\App\Models\User;
use Workbench\Database\Factories\UserFactory;

class AuthenticateSessionTest extends TestCase
{
    use RefreshDatabase;
    use WithWorkbench;

    protected function defineEnvironment($app)
    {
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('c', 32)),
            'app.previous_keys' => ['base64:'.base64_encode(str_repeat('p', 32))],
            'auth.guards.web.driver' => 'session-with-previous-keys',
            'auth.guards.sanctum.provider' => 'users',
            'auth.providers.users.model' => User::class,
            'database.default' => 'testing',
        ]);
    }

    protected function defineRoutes($router)
    {
        $router->get('/sanctum/api/user', function (Request $request) {
            abort_if(is_null($request->user()), 401);

            return $request->user()->email;
        })->middleware([EnsureFrontendRequestsAreStateful::class, 'api', 'auth:sanctum']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Auth::extend('session-with-previous-keys', function ($app, $name, array $config) {
            $guard = new SessionGuardWithPreviousKeys(
                $name,
                Auth::createUserProvider($config['provider'] ?? null),
                $app['session.store'],
                $app['request'],
                hashKey: $app['config']->get('app.key'),
            );

            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app['events']);

            return $guard;
        });
    }

    public function test_session_hashed_with_a_previous_key_stays_authenticated_and_is_rehashed_with_the_current_key()
    {
        $user = UserFactory::new()->create();

        $this->actingAs($user)
            ->withSession(['password_hash_web' => hash_hmac('sha256', $user->password, config('app.previous_keys')[0])])
            ->getJson('/sanctum/api/user', ['origin' => config('app.url')])
            ->assertOk()
            ->assertSee($user->email)
            ->assertSessionHas('password_hash_web', hash_hmac('sha256', $user->password, config('app.key')));
    }

    public function test_session_hashed_with_an_unknown_key_is_logged_out()
    {
        $user = UserFactory::new()->create();

        $this->actingAs($user)
            ->withSession(['password_hash_web' => hash_hmac('sha256', $user->password, 'base64:'.base64_encode(str_repeat('u', 32)))])
            ->getJson('/sanctum/api/user', ['origin' => config('app.url')])
            ->assertStatus(401);
    }
}

/**
 * A session guard providing the "passwordHashMatches" method added to the framework's guard
 * for frameworks that do not provide it yet.
 */
class SessionGuardWithPreviousKeys extends SessionGuard
{
    public function passwordHashMatches($passwordHash, $storedValue)
    {
        foreach ([$this->hashKey, ...config('app.previous_keys')] as $key) {
            if (hash_equals(hash_hmac('sha256', $passwordHash ?? '', $key), $storedValue)) {
                return true;
            }
        }

        return hash_equals($passwordHash ?? '', $storedValue);
    }
}
