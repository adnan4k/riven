<?php

namespace Riven\Tests\Fixtures\App;

use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class InlineValidationController
{
    use ValidatesRequests;

    public const MAX_NAME = 100;

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
            'device_type' => ['required', Rule::in(['ios', 'android'])],
            'status' => ['nullable', Rule::enum(OrderStatus::class)],
            'name' => 'nullable|string|max:'.self::MAX_NAME,
        ]);
    }

    public function viaHelper()
    {
        request()->validate(['title' => 'required|string']);
    }

    public function withBag(Request $request)
    {
        $request->validateWithBag('signup', ['code' => 'required|digits:6']);
    }

    public function trait(Request $request)
    {
        $this->validate($request, ['amount' => 'required|numeric|min:1']);
    }

    public function facade(Request $request)
    {
        Validator::make($request->all(), [
            'password' => ['required', Password::min(8)->letters()],
        ])->validate();
    }

    public function helper(Request $req)
    {
        validator($req->all(), ['note' => 'string|max:500'])->validate();
    }

    public function partial(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email', Rule::unique('users')->where(fn ($q) => $q->whereNull('deleted_at'))],
            'age' => 'integer',
        ]);
    }

    public function dynamic(Request $request)
    {
        $rules = ['email' => 'required'];
        $request->validate($rules);
    }

    public function nested(Request $request)
    {
        // Validation inside a closure isn't the action's own: it may never run.
        collect([1])->each(fn () => $request->validate(['ignored' => 'required']));
    }

    public function none(Request $request) {}
}
