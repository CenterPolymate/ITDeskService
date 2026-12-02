<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'login' => ['required_without:email', 'nullable', 'string'],
            'email' => ['required_without:login', 'nullable', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $login = $this->input('login') ?: $this->input('email');
        $isEmail = filter_var($login, FILTER_VALIDATE_EMAIL);

        $field = 'email';
        if (! $isEmail) {
            $user = User::where('name', $login)->first();
            if ($user && $user->role === 'administrator') {
                $field = 'name';
            }
        }

        $credentials = [$field => $login, 'password' => $this->input('password')];

        // บัญชีที่ถูกระงับ (is_active = false) ต้องไม่สามารถเข้าสู่ระบบได้
        if (! Auth::attemptWhen($credentials, fn (User $user): bool => ! $user->isSuspended(), $this->boolean('remember'))) {
            RateLimiter::hit($this->throttleKey());

            // แจ้งว่าถูกระงับเฉพาะเมื่อรหัสผ่านถูกต้อง เพื่อไม่ให้เปิดเผยสถานะบัญชีแก่ผู้ที่ไม่รู้รหัสผ่าน
            $candidate = Auth::getProvider()->retrieveByCredentials($credentials);
            $isSuspended = $candidate instanceof User
                && $candidate->isSuspended()
                && Auth::getProvider()->validateCredentials($candidate, $credentials);

            throw ValidationException::withMessages([
                'login' => $isSuspended
                    ? 'บัญชีนี้ถูกระงับการใช้งาน กรุณาติดต่อผู้ดูแลระบบ'
                    : trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('login')).'|'.$this->ip());
    }
}
