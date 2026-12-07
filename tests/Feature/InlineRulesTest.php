<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rules\Password;
use Riven\Scanner\RouteScanner;
use Riven\Tests\Fixtures\App\InlineValidationController as C;

/** The manifest request block and warnings for one route. */
function inlineScan(string $method): array
{
    Route::post('x', [C::class, $method]);
    $scan = app(RouteScanner::class)->scan();

    return [$scan['routes'][0]['request'], $scan['warnings']];
}

it('reads $request->validate([...]) with rule objects and constants', function () {
    [$request, $warnings] = inlineScan('login');

    expect($request)->toBe([
        'form_request' => null,
        'rules' => [
            'email' => ['required', 'email'],
            'password' => ['required'],
            'device_type' => ['required', 'in:"ios","android"'],
            'status' => ['nullable', 'in:"pending","paid"'],
            'name' => ['nullable', 'string', 'max:100'],
        ],
        'rules_source' => 'inline',
    ])->and($warnings)->toBe([]);
});

it('reads each way of validating inline', function (string $method, array $rules) {
    expect(inlineScan($method)[0]['rules'])->toBe($rules);
})->with([
    'request() helper' => ['viaHelper', ['title' => ['required', 'string']]],
    'validateWithBag' => ['withBag', ['code' => ['required', 'digits:6']]],
    'ValidatesRequests trait' => ['trait', ['amount' => ['required', 'numeric', 'min:1']]],
    'Validator::make' => ['facade', ['password' => ['required', Password::class]]],
    'validator() helper' => ['helper', ['note' => ['string', 'max:500']]],
]);

it('leaves out rules it cannot build, and says so', function () {
    [$request, $warnings] = inlineScan('partial');

    expect($request['rules'])->toBe(['email' => ['required', 'email'], 'age' => ['integer']])
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0]['code'])->toBe('inline_rules_partial')
        ->and($warnings[0]['message'])->toContain('email');
});

it('does not guess rules built at runtime', function () {
    [$request, $warnings] = inlineScan('dynamic');

    expect($request)->toBe(['form_request' => null, 'rules' => null, 'rules_source' => null])
        ->and($warnings[0]['code'])->toBe('inline_rules_dynamic');
});

it('ignores validation inside nested closures and actions without any', function (string $method) {
    expect(inlineScan($method))->toBe([['form_request' => null, 'rules' => null, 'rules_source' => null], []]);
})->with(['nested', 'none']);

it('generates bodies from inline rules', function () {
    Route::post('login', [C::class, 'login']);

    expect(Artisan::call('riven:fake-body', ['route' => 'POST /login', '--count' => 3]))->toBe(0);
    $out = json_decode(trim(Artisan::output()), true);

    expect($out['form_request'])->toBeNull()
        ->and($out['bodies'])->toHaveCount(3)
        ->and($out['invalid'])->toBe(0)
        ->and($out['bodies'][0]['device_type'])->toBeIn(['ios', 'android'])
        ->and($out['bodies'][0]['email'])->toContain('@');
});
