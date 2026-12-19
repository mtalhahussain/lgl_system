<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change your temporary password — LGL</title>
    <link rel="icon" href="{{ asset('favicon.png') }}" type="image/png">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="login-page">
    <main class="login-form-side tw:w-full tw:min-h-screen">
        <section class="login-form" role="dialog" aria-modal="true" aria-labelledby="password-heading" aria-describedby="password-help">
            <div class="eyebrow">SECURE YOUR ACCOUNT</div>
            <h2 id="password-heading">Choose your own password</h2>
            <p class="page-subtitle" id="password-help">Your administrator provided a temporary password. Change it to continue to your portal.</p>
            @if($errors->any())
                <div role="alert" id="password-error" class="login-error">{{ $errors->first() }}</div>
            @endif
            <form method="post" action="{{ route('password.required.update') }}">
                @csrf
                @method('PUT')
                <div class="login-field">
                    <label for="current_password">Temporary password</label>
                    <input id="current_password" name="current_password" type="password" autocomplete="current-password" required autofocus @error('current_password') aria-invalid="true" aria-describedby="password-error" @enderror>
                </div>
                <div class="login-field">
                    <label for="password">New password</label>
                    <input id="password" name="password" type="password" autocomplete="new-password" minlength="8" maxlength="72" required aria-describedby="password-hint{{ $errors->has('password') ? ' password-error' : '' }}" @error('password') aria-invalid="true" @enderror>
                    <p class="form-text" id="password-hint">Use 8–72 characters and a different password from the temporary one.</p>
                </div>
                <div class="login-field">
                    <label for="password_confirmation">Confirm new password</label>
                    <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="8" maxlength="72" required>
                </div>
                <button class="btn btn-primary login-submit" type="submit">Change password &amp; continue</button>
            </form>
            <form method="post" action="{{ route('logout') }}" class="tw:mt-4">
                @csrf
                <button class="btn btn-outline-secondary tw:w-full" type="submit">Sign out</button>
            </form>
        </section>
    </main>
</body>
</html>
