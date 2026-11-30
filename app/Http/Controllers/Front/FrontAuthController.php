<?php

namespace App\Http\Controllers\Front;

use App\Helpers\UserHelper;
use App\Http\Controllers\Controller;
use App\Http\Requests\Front\FrontRegisterRequest;
use App\Http\Requests\Front\FrontProfileRequest;
use App\Models\User;
use App\Repositories\UserRepository;
use DB;
use Exception;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class FrontAuthController extends Controller
{
    protected UserRepository $userRepository;

    public function __construct(UserRepository $userRepository)
    {
        $this->userRepository = $userRepository;
    }

    /** Route a Book Now click through sign-in before opening the tour details. */
    public function bookNow(string $slug): RedirectResponse
    {
        $detailsUrl = route('front.tour-details', ['slug' => $slug]);

        if ($this->userRepository->isFrontAuthenticated()) {
            return redirect()->to($detailsUrl);
        }

        return redirect()->route('front.login', ['redirect' => $detailsUrl]);
    }

    /**
     * Show login form
     */
    public function showLogin(Request $request)
    {
        // Store intended URL for redirect after login
        if ($request->has('redirect')) {
            session(['url.intended' => $request->get('redirect')]);
        }

        if ($this->userRepository->isFrontAuthenticated()) {
            return redirect()->intended(route('home'));
        }

        return view('front.auth.login');
    }

    /** Send a one-time login code to an existing account. */
    public function sendLoginCode(Request $request): RedirectResponse
    {
        $validated = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $email = Str::lower(trim($validated['email']));
        $key = hash('sha256', $email);

        if (RateLimiter::tooManyAttempts('login-otp-send:' . $request->ip(), 5)) {
            return back()->withErrors(['email' => 'Too many code requests. Please try again later.'])->withInput();
        }

        RateLimiter::hit('login-otp-send:' . $request->ip(), 60);
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if (!$user) {
            return back()->withErrors(['email' => 'This email is not registered. Please create an account first.'])->withInput();
        }
        if ((string) $user->status === (string) config('constants.in_active_status_value')) {
            return back()->withErrors(['email' => 'Your account is inactive. Please contact support.'])->withInput();
        }

        $cooldownKey = 'login_otp_cooldown:' . $key;
        if (!Cache::add($cooldownKey, true, now()->addSeconds((int) config('auth_otp.resend_cooldown', 60)))) {
            return back()->with('error', 'Please wait before requesting another code.')->withInput();
        }

        $code = (string) random_int(100000, 999999);
        $ttl = (int) config('auth_otp.expiry_minutes', 5);
        Cache::put('login_otp:' . $key, Hash::make($code), now()->addMinutes($ttl));
        Cache::forget('login_otp_attempts:' . $key);

        try {
            Mail::raw("Your sign-in code is {$code}. It expires in {$ttl} minutes. If you did not request it, you can ignore this email.", function ($message) use ($email) {
                $message->to($email)->subject(config('app.name') . ' sign-in code');
            });
        } catch (Exception $e) {
            Cache::forget('login_otp:' . $key);
            Cache::forget($cooldownKey);
            report($e);
            return back()->with('error', 'We could not send your code. Please try again.')->withInput();
        }

        $request->session()->put('login_otp_email', $email);
        return back()->with('otp_sent', true)->with('message', 'A sign-in code has been sent to your email.');
    }

    /** Verify a login code and establish the customer session. */
    public function verifyLoginCode(Request $request): RedirectResponse
    {
        $validated = $request->validate(['email' => ['required', 'email', 'max:255'], 'code' => ['required', 'digits:6']]);
        $email = Str::lower(trim($validated['email']));
        $key = hash('sha256', $email);

        if (RateLimiter::tooManyAttempts('login-otp-verify:' . $request->ip(), 10)) {
            return back()->with('otp_sent', true)->withErrors(['code' => 'Too many attempts. Please wait before trying again.'])->withInput();
        }
        RateLimiter::hit('login-otp-verify:' . $request->ip(), 60);

        $storedHash = Cache::get('login_otp:' . $key);
        $attemptKey = 'login_otp_attempts:' . $key;
        $attempts = (int) Cache::get($attemptKey, 0);
        if (!$storedHash || $attempts >= 5 || !Hash::check($validated['code'], $storedHash)) {
            Cache::put($attemptKey, $attempts + 1, now()->addMinutes((int) config('auth_otp.expiry_minutes', 5)));
            if ($attempts + 1 >= 5) Cache::forget('login_otp:' . $key);
            return back()->with('otp_sent', true)->withErrors(['code' => 'The code is invalid or expired.'])->withInput();
        }

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if (!$user || (string) $user->status === (string) config('constants.in_active_status_value')) {
            Cache::forget('login_otp:' . $key);
            return redirect()->route('front.login')->with('error', $user
                ? 'Your account is inactive. Please contact support.'
                : 'This email is not registered. Please create an account first.');
        }

        Cache::forget('login_otp:' . $key);
        Cache::forget($attemptKey);
        Cache::forget('login_otp_cooldown:' . $key);
        $request->session()->forget('login_otp_email');
        $this->userRepository->loginFrontUser($user, true);
        $request->session()->regenerate();

        return redirect()->intended(route('home'))->with('message', 'Welcome back!');
    }

    /** Start the Google OAuth authorization flow. */
    public function redirectToGoogle(Request $request): RedirectResponse
    {
        if (!config('services.google.client_id') || !config('services.google.client_secret') || !config('services.google.redirect')) {
            return redirect()->route('front.login')->with('error', 'Google sign-in is not configured yet.');
        }

        return Socialite::driver('google')->scopes(['openid', 'email', 'profile'])
            ->with(['prompt' => 'select_account'])
            ->redirect();
    }

    /** Complete Google OAuth and sign in or create a customer account. */
    public function handleGoogleCallback(Request $request): RedirectResponse
    {
        try {
            $googleUser = Socialite::driver('google')->user();
            $googleProfile = $googleUser->getRaw();
            $email = Str::lower((string) $googleUser->getEmail());

            if (!$googleUser->getId() || !$email || !filter_var($email, FILTER_VALIDATE_EMAIL)
                || !($googleProfile['verified_email'] ?? $googleProfile['email_verified'] ?? false)) {
                return redirect()->route('front.login')->with('error', 'Google did not provide a verified email address.');
            }

            $user = DB::transaction(function () use ($googleUser, $email) {
                $user = User::where('google_id', $googleUser->getId())->first()
                    ?? User::whereRaw('LOWER(email) = ?', [$email])->first();

                if ($user && $user->google_id && $user->google_id !== $googleUser->getId()) {
                    throw new Exception('This email is linked to a different Google account.');
                }

                if (!$user) {
                    $user = User::create([
                        'name' => $googleUser->getName() ?: $email,
                        'email' => $email,
                        'google_id' => $googleUser->getId(),
                        'password' => null,
                        'is_email_verified' => true,
                        'email_verified_at' => now(),
                        'status' => config('constants.active_status_value', 1),
                    ]);
                    $user->assignRole(config('constants.customer_role_name', 'Customer'));
                } else {
                    $user->google_id = $googleUser->getId();
                    $user->is_email_verified = true;
                    $user->email_verified_at ??= now();
                    $user->save();
                }

                // The app's profile views expect a locally stored filename, not a remote URL.
                if (empty($user->profile_pic) && $googleUser->getAvatar()) {
                    $avatar = Http::timeout(10)->get($googleUser->getAvatar());
                    if ($avatar->successful() && str_starts_with((string) $avatar->header('Content-Type'), 'image/')) {
                        $filename = 'google_' . $user->id . '.jpg';
                        Storage::disk('public')->put('profile_images/' . $filename, $avatar->body());
                        $user->profile_pic = $filename;
                        $user->save();
                    }
                }

                return $user;
            });

            if ((string) $user->status === (string) config('constants.in_active_status_value')) {
                return redirect()->route('front.login')->with('error', trans('app.auth.login.inactive_access'));
            }

            // Keep Google sign-ins persistent across browser restarts.
            $this->userRepository->loginFrontUser($user, true);
            $request->session()->regenerate();

            return redirect()->intended(route('home'))->with('message', 'Signed in with Google successfully!');
        } catch (Exception $e) {
            report($e);
            return redirect()->route('front.login')->with('error', 'Google sign-in failed. Please try again.');
        }
    }

    /**
     * Show registration form
     */
    public function showRegister()
    {
        if ($this->userRepository->isFrontAuthenticated()) {
            return redirect()->route('home');
        }

        return view('front.auth.register');
    }

    /** Begin registration by sending an email verification code. */
    public function register(FrontRegisterRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $data['email'] = Str::lower(trim($data['email']));
        $emailKey = hash('sha256', $data['email']);

        if (User::whereRaw('LOWER(email) = ?', [$data['email']])->exists()) {
            return back()->withErrors(['email' => 'This email is already registered.'])->withInput();
        }
        if (User::where('phone_no', $data['phone'])->exists()) {
            return back()->withErrors(['phone' => 'This phone number is already registered.'])->withInput();
        }
        if (RateLimiter::tooManyAttempts('register-otp-send:' . $request->ip(), 5)) {
            return back()->withErrors(['email' => 'Too many code requests. Please try again later.'])->withInput();
        }
        RateLimiter::hit('register-otp-send:' . $request->ip(), 60);

        $cooldownKey = 'register_otp_cooldown:' . $emailKey;
        if (!Cache::add($cooldownKey, true, now()->addSeconds((int) config('auth_otp.resend_cooldown', 60)))) {
            return back()->with('registration_otp_sent', true)->withErrors(['email' => 'Please wait before requesting another code.'])->withInput();
        }

        $ttl = (int) config('auth_otp.expiry_minutes', 5);
        $code = (string) random_int(100000, 999999);
        Cache::put('register_otp:' . $emailKey, Hash::make($code), now()->addMinutes($ttl));
        Cache::put('register_otp_pending:' . $emailKey, Crypt::encryptString(json_encode([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            'password' => Hash::make($data['password']),
        ], JSON_THROW_ON_ERROR)), now()->addMinutes($ttl));
        Cache::forget('register_otp_attempts:' . $emailKey);

        try {
            $this->sendOtpEmail($data['email'], $code, $ttl, 'verify your email');
        } catch (Exception $e) {
            Cache::forget('register_otp:' . $emailKey);
            Cache::forget('register_otp_pending:' . $emailKey);
            Cache::forget($cooldownKey);
            report($e);
            return back()->with('error', 'We could not send your verification code. Please try again.')->withInput();
        }

        $request->session()->put('registration_otp_email', $data['email']);
        return back()->with('registration_otp_sent', true)->with('message', 'A verification code has been sent to your email.');
    }

    /** Complete account creation only after the email code is verified. */
    public function verifyRegistrationCode(Request $request): RedirectResponse
    {
        $validated = $request->validate(['email' => ['required', 'email', 'max:255'], 'code' => ['required', 'digits:6']]);
        $email = Str::lower(trim($validated['email']));
        if (!hash_equals((string) $request->session()->get('registration_otp_email'), $email)) {
            return redirect()->route('front.register')->with('error', 'Please restart the registration process.');
        }
        $key = hash('sha256', $email);
        if (RateLimiter::tooManyAttempts('register-otp-verify:' . $request->ip(), 10)) {
            return back()->with('registration_otp_sent', true)->withErrors(['code' => 'Too many attempts. Please wait before trying again.']);
        }
        RateLimiter::hit('register-otp-verify:' . $request->ip(), 60);

        $otpHash = Cache::get('register_otp:' . $key);
        $pending = Cache::get('register_otp_pending:' . $key);
        $attemptKey = 'register_otp_attempts:' . $key;
        $attempts = (int) Cache::get($attemptKey, 0);
        if (!$otpHash || !$pending || $attempts >= 5 || !Hash::check($validated['code'], $otpHash)) {
            Cache::put($attemptKey, $attempts + 1, now()->addMinutes((int) config('auth_otp.expiry_minutes', 5)));
            if ($attempts + 1 >= 5) Cache::forget('register_otp:' . $key);
            return back()->with('registration_otp_sent', true)->withErrors(['code' => 'The code is invalid or expired.']);
        }

        try {
            $data = json_decode(Crypt::decryptString($pending), true, 512, JSON_THROW_ON_ERROR);
            if (User::whereRaw('LOWER(email) = ?', [$email])->exists() || User::where('phone_no', $data['phone'])->exists()) {
                throw new Exception('The email or phone number is already registered.');
            }

            $user = DB::transaction(function () use ($data) {
                $user = User::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'phone_no' => $data['phone'],
                    'password' => $data['password'],
                    'is_email_verified' => true,
                    'email_verified_at' => now(),
                    'status' => config('constants.active_status_value', 1),
                ]);
                $user->assignRole(config('constants.customer_role_name', 'customer'));
                return $user;
            });
        } catch (Exception $e) {
            report($e);
            Cache::forget('register_otp:' . $key);
            Cache::forget('register_otp_pending:' . $key);
            $request->session()->forget('registration_otp_email');
            return redirect()->route('front.register')->with('error', 'Registration could not be completed. Please check your details and try again.');
        }

        Cache::forget('register_otp:' . $key);
        Cache::forget('register_otp_pending:' . $key);
        Cache::forget($attemptKey);
        Cache::forget('register_otp_cooldown:' . $key);
        $request->session()->forget('registration_otp_email');
        $this->userRepository->loginFrontUser($user);
        $request->session()->regenerate();

        return redirect()->intended(route('home'))->with('message', 'Email verified. Your account has been created.');
    }

    /** Resend the pending registration code without asking for the password again. */
    public function resendRegistrationCode(Request $request): RedirectResponse
    {
        $email = Str::lower(trim((string) $request->session()->get('registration_otp_email')));
        if (!$email) return redirect()->route('front.register');

        $key = hash('sha256', $email);
        $pending = Cache::get('register_otp_pending:' . $key);
        if (!$pending) {
            $request->session()->forget('registration_otp_email');
            return redirect()->route('front.register')->with('error', 'Your registration expired. Please submit the form again.');
        }
        if (RateLimiter::tooManyAttempts('register-otp-send:' . $request->ip(), 5)) {
            return back()->with('registration_otp_sent', true)->with('error', 'Too many code requests. Please try again later.');
        }

        $cooldownKey = 'register_otp_cooldown:' . $key;
        if (!Cache::add($cooldownKey, true, now()->addSeconds((int) config('auth_otp.resend_cooldown', 60)))) {
            return back()->with('registration_otp_sent', true)->with('error', 'Please wait before requesting another code.');
        }
        RateLimiter::hit('register-otp-send:' . $request->ip(), 60);

        $ttl = (int) config('auth_otp.expiry_minutes', 5);
        $code = (string) random_int(100000, 999999);
        Cache::put('register_otp:' . $key, Hash::make($code), now()->addMinutes($ttl));
        Cache::put('register_otp_pending:' . $key, $pending, now()->addMinutes($ttl));
        Cache::forget('register_otp_attempts:' . $key);
        try {
            $this->sendOtpEmail($email, $code, $ttl, 'verify your email');
        } catch (Exception $e) {
            Cache::forget('register_otp:' . $key);
            Cache::forget($cooldownKey);
            report($e);
            return back()->with('registration_otp_sent', true)->with('error', 'We could not send your verification code. Please try again.');
        }

        return back()->with('registration_otp_sent', true)->with('message', 'A new verification code has been sent.');
    }

    private function sendOtpEmail(string $email, string $code, int $ttl, string $purpose): void
    {
        Mail::raw("Your {$purpose} code is {$code}. It expires in {$ttl} minutes. If you did not request it, you can ignore this email.", function ($message) use ($email, $purpose) {
            $message->to($email)->subject(config('app.name') . ' ' . $purpose . ' code');
        });
    }

    /**
     * Show profile edit form
     */
    public function showProfile()
    {
        if (!$this->userRepository->isFrontAuthenticated()) {
            return redirect()->route('front.login');
        }

        $user = $this->userRepository->currentFrontUser();
        return view('front.auth.profile', compact('user'));
    }

    /**
     * Update profile
     */
    public function updateProfile(FrontProfileRequest $request): RedirectResponse
    {
        try {
            $user = $this->userRepository->currentFrontUser();

            $data = [
                'name' => $request->name,
                'email' => $request->email,
                'phone_no' => $request->phone,
                'address' => $request->address,
            ];

            $destinationPath = 'profile_images';

            // Handle cropped image (base64) - priority over file upload
            if ($request->filled('cropped_image')) {
                // Decode base64 image
                $croppedImage = $request->cropped_image;

                // Extract image data from base64 string
                if (preg_match('/^data:image\/(\w+);base64,/', $croppedImage, $matches)) {
                    $imageType = $matches[1];
                    $imageData = substr($croppedImage, strpos($croppedImage, ',') + 1);
                    $imageData = base64_decode($imageData);

                    // Validate image size (max 2MB)
                    if (strlen($imageData) > 2 * 1024 * 1024) {
                        return redirect()->back()->with('error', 'Image size cannot exceed 2MB.')->withInput();
                    }

                    // Validate mime type
                    $allowedTypes = ['jpeg', 'jpg', 'png'];
                    if (!in_array($imageType, $allowedTypes)) {
                        return redirect()->back()->with('error', 'Invalid image format. Allowed: jpeg, png, webp.')->withInput();
                    }

                    // Delete old image if exists
                    if (!empty($user->profile_pic)) {
                        UserHelper::deleteImage($destinationPath, $user->profile_pic);
                    }

                    // Generate unique filename
                    $fileName = 'profile_' . $user->id . '_' . time() . '.' . ($imageType === 'jpeg' ? 'jpg' : $imageType);

                    // Save image
                    Storage::disk('public')->put($destinationPath . '/' . $fileName, $imageData);

                    $data['profile_pic'] = $fileName;
                }
            }
            // Handle regular file upload (fallback)
            elseif ($request->hasFile('profile_pic')) {
                // Delete old image if exists
                if (!empty($user->profile_pic)) {
                    UserHelper::deleteImage($destinationPath, $user->profile_pic);
                }

                $data['profile_pic'] = basename(UserHelper::uploadImage($request->file('profile_pic'), $destinationPath));
            }

            DB::beginTransaction();
            $user->update($data);
            DB::commit();

            return redirect()->route('front.profile')->with('message', 'Profile updated successfully!');

        } catch (Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', 'Failed to update profile. Please try again.')->withInput();
        }
    }

    /**
     * Handle logout
     */
    public function logout(Request $request): RedirectResponse
    {
        $this->userRepository->logoutFrontUser();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('message', 'You have been logged out.');
    }
}
