<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\EmailLogin;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserController extends Controller
{
    private function scoped()
    {
        return User::where('organization_id', auth()->user()->organization_id);
    }

    public function index(Request $request)
    {
        return $this->scoped()->orderBy('name')->get();
    }

    public function store(Request $request)
    {
        $request->merge([
            'phone' => User::normalizePhone($request->input('phone')),
            'email' => EmailLogin::normalize($request->input('email')) ?: null,
        ]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'regex:/^\+?[0-9]{10,15}$/', 'unique:users,phone'],
            // Each email signs in one person, so it can't be shared between users.
            'email' => ['nullable', 'email', 'max:150', 'unique:users,email'],
            'role' => ['required', Rule::in(User::ROLES)],
            'password' => ['required', Password::min(8)->letters()->numbers()],
        ]);
        $this->checkUserLimit();

        return response()->json(User::create($data + ['organization_id' => auth()->user()->organization_id]), 201);
    }

    /** The organization's plan may cap the number of active users. */
    private function checkUserLimit(): void
    {
        $max = auth()->user()->organization?->plan?->max_users;
        if ($max && $this->scoped()->where('is_active', true)->count() >= $max) {
            abort(422, "Your plan allows $max active users. Deactivate a user or upgrade your plan to add more.");
        }
    }

    public function update(Request $request, int $id)
    {
        $user = $this->scoped()->findOrFail($id);
        $request->merge([
            'phone' => User::normalizePhone($request->input('phone', $user->phone)),
            'email' => EmailLogin::normalize($request->input('email', $user->email)) ?: null,
        ]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'regex:/^\+?[0-9]{10,15}$/', Rule::unique('users', 'phone')->ignore($user->id)],
            'email' => ['nullable', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->id)],
            'role' => ['required', Rule::in(User::ROLES)],
            'is_active' => ['boolean'],
            'password' => ['nullable', Password::min(8)->letters()->numbers()],
        ]);
        if (empty($data['password'])) {
            unset($data['password']);
        }
        if ($user->id === auth()->id()) {
            unset($data['role'], $data['is_active']); // can't demote/deactivate yourself
        }
        if (! $user->is_active && ! empty($data['is_active'])) {
            $this->checkUserLimit();
        }
        $user->update($data);

        return $user;
    }

    public function destroy(int $id)
    {
        $user = $this->scoped()->findOrFail($id);
        abort_if($user->id === auth()->id(), 422, 'You cannot delete your own account.');
        $user->tokens()->delete();
        $user->delete();

        return response()->noContent();
    }
}
