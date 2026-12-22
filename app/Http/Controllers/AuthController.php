<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function showLogin(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }

        try {
            $demoUsers = User::with('driver')->orderBy('role')->get();
            $dbConnected = true;
            $dbError = null;
        } catch (\Throwable $e) {
            $demoUsers = collect();
            $dbConnected = false;
            $dbError = $e->getMessage();
        }

        return view('auth.login', compact('demoUsers', 'dbConnected', 'dbError'));
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $throttleKey = Str::transliterate(Str::lower($credentials['email']).'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            AuditLog::record(
                'Sekatan Cubaan Log Masuk',
                'Keselamatan',
                "Terlalu banyak cubaan log masuk gagal untuk {$credentials['email']} dari IP {$request->ip()}."
            );

            return back()->withErrors([
                'email' => "Terlalu banyak cubaan log masuk gagal. Sila cuba lagi selepas {$seconds} saat.",
            ])->onlyInput('email');
        }

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            $user = Auth::user();

            if (! $user->is_active) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return back()->withErrors([
                    'email' => 'Akaun anda telah dinyahaktifkan. Sila hubungi pentadbir sistem.',
                ])->onlyInput('email');
            }

            RateLimiter::clear($throttleKey);
            $request->session()->regenerate();
            AuditLog::record('Log Masuk', 'Keselamatan', 'Pengguna berjaya log masuk ke dalam sistem.');

            return redirect()->intended(route('dashboard'));
        }

        RateLimiter::hit($throttleKey, 60);

        return back()->withErrors([
            'email' => 'Maklumat log masuk yang dimasukkan tidak sah.',
        ])->onlyInput('email');
    }

    /**
     * Fast 1-click switcher for demonstration and role evaluation (local/testing only)
     */
    public function switchUser(int $id): RedirectResponse
    {
        if (! app()->environment('local', 'testing')) {
            abort(403, 'Ciri demonstrasi hanya dibenarkan dalam persekitaran pembangunan.');
        }

        $user = User::findOrFail($id);
        Auth::login($user);
        request()->session()->regenerate();

        AuditLog::record('Tukar Peranan Demonstrasi', 'Keselamatan', 'Pengguna beralih kepada akaun '.$user->name.' ('.strtoupper($user->role).').');

        return redirect()->route('dashboard')->with('success', 'Berjaya beralih ke akaun: '.$user->name.' ['.strtoupper($user->role).']');
    }

    public function logout(Request $request): RedirectResponse
    {
        AuditLog::record('Log Keluar', 'Keselamatan', 'Pengguna telah log keluar.');
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('info', 'Anda telah berjaya log keluar.');
    }
}
