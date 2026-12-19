<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RequiredPasswordController extends Controller
{
    public function edit(Request $request)
    {
        if (! $request->user()->requiresPasswordChange()) {
            return redirect()->route('dashboard');
        }

        return response()->view('auth.required-password')->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request)
    {
        if (! $request->user()->requiresPasswordChange()) {
            return redirect()->route('dashboard');
        }

        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'string', 'min:8', 'max:72', 'confirmed'],
        ]);

        DB::transaction(function () use ($request, $data) {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            // Recheck under the lock so a concurrent Admin reset cannot be cleared with an older password.
            if (! Hash::check($data['current_password'], $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
            }
            if (Hash::check($data['password'], $user->password)) {
                throw ValidationException::withMessages(['password' => 'Choose a password different from your temporary password.']);
            }
            $user->forceFill([
                'password' => $data['password'],
                'must_change_password' => false,
                'remember_token' => Str::random(60),
            ])->save();
            AuditLog::create([
                'actor_id' => $user->id, 'action' => 'user.password_changed',
                'subject_type' => 'user', 'subject_id' => $user->id,
                'changes' => ['required_change_completed' => true],
            ]);
        });

        $request->session()->forget('url.intended');
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('success', 'Your password has been changed.');
    }
}
