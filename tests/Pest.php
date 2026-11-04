<?php

use App\Models\Outlet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Login through the real API and return the issued bearer token.
 */
function loginTokenFor(TestCase $test, User $user, string $password = 'password'): string
{
    $response = $test->postJson('/api/auth/login', [
        'email' => $user->email,
        'password' => $password,
        'device_name' => 'pest',
    ]);

    $response->assertOk();

    return (string) $response->json('data.token');
}

/**
 * Create a Sanctum token that is already scoped to the given outlet.
 */
function outletTokenFor(User $user, Outlet $outlet): string
{
    $token = $user->createToken('pest');
    $token->accessToken->forceFill(['outlet_id' => $outlet->getKey()])->save();

    return $token->plainTextToken;
}

/**
 * Send requests as the bearer token without leaking a cached auth guard.
 */
function withBearerToken(TestCase $test, string $token): TestCase
{
    app('auth')->forgetGuards();

    return $test->withHeader('Authorization', 'Bearer '.$token);
}
