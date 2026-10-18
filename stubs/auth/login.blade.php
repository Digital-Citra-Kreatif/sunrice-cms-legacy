{{--
    Your own Sunrice login screen. Sunrice shows this file instead of its
    built-in login screen while it exists; delete it to go back.

    Available:
    - $branding   name, tagline, logo (URL or null), color (#rrggbb or null),
                  and login: layout (split|centered), eyebrow, headline,
                  text, footer, image (URL or null), title, intro — the
                  values from Settings → Branding → Login page.
    - $action     where the form posts (email, password, remember).
    - $forgotPasswordUrl
    - $status / $error   one-off messages (e.g. after resetting a password).
    - $errors     validation errors (wrong password, too many attempts…).

    Keep @csrf and the field names; everything else is yours to change.
--}}
@php($login = $branding['login'])
@php($accent = $branding['color'] ?? '#1f1f1f')
@php($onAccent = \Sunrice\Support\Branding::readableOn($accent))
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $login['title'] }}</title>
    @if ($branding['logo'])
        <link rel="icon" href="{{ $branding['logo'] }}">
    @endif
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; color: #1f1f1f; background: #f6f5f3; }
        .login { display: grid; min-height: 100vh; }
        .login--split { grid-template-columns: 1fr; }
        @media (min-width: 960px) { .login--split { grid-template-columns: 1fr 1fr; } }
        .panel { display: none; flex-direction: column; justify-content: space-between; gap: 2rem; padding: 3.5rem; color: {{ $onAccent }}; background: {{ $accent }}; }
        @media (min-width: 960px) { .login--split .panel { display: flex; } }
        .panel img.art { width: 100%; max-height: 22rem; object-fit: cover; border-radius: 0.75rem; }
        .eyebrow { margin: 0 0 1rem; font-size: 0.75rem; letter-spacing: 0.18em; text-transform: uppercase; }
        .headline { margin: 0; font-size: 3rem; line-height: 1.08; font-weight: 500; letter-spacing: -0.04em; }
        .panel p { max-width: 22rem; opacity: 0.8; line-height: 1.6; }
        .brand { display: flex; align-items: center; gap: 0.75rem; font-weight: 600; font-size: 1.125rem; }
        .brand img { width: 2rem; height: 2rem; object-fit: contain; }
        .form-side { display: flex; align-items: center; justify-content: center; padding: 3rem 1.5rem; }
        form { width: 100%; max-width: 24rem; display: grid; gap: 1.25rem; }
        h1 { margin: 0; font-size: 1.875rem; font-weight: 500; letter-spacing: -0.03em; }
        .intro { margin: 0; color: #666; font-size: 0.875rem; }
        label { display: grid; gap: 0.4rem; font-size: 0.875rem; font-weight: 500; }
        input[type=email], input[type=password] { padding: 0.65rem 0.75rem; border: 1px solid #d6d3cf; border-radius: 0.5rem; font: inherit; background: #fff; }
        input:focus { outline: 2px solid {{ $accent }}; outline-offset: 1px; }
        .remember { display: flex; align-items: center; gap: 0.5rem; font-weight: 400; }
        button { padding: 0.7rem; border: 0; border-radius: 0.5rem; font: inherit; font-weight: 500; color: {{ $onAccent }}; background: {{ $accent }}; cursor: pointer; }
        .row { display: flex; justify-content: space-between; align-items: baseline; }
        .row a { color: #666; font-size: 0.875rem; }
        .message { margin: 0; padding: 0.65rem 0.75rem; border-radius: 0.5rem; font-size: 0.875rem; }
        .message--ok { background: #e7f6ec; color: #17603a; }
        .message--error { background: #fdecec; color: #a12b2b; }
    </style>
</head>
<body>
<main class="login login--{{ $login['layout'] }}">
    @if ($login['layout'] === 'split')
        <aside class="panel">
            <div class="brand">
                @if ($branding['logo'])<img src="{{ $branding['logo'] }}" alt="">@endif
                {{ $branding['name'] }}
            </div>
            <div>
                <p class="eyebrow">{{ $login['eyebrow'] }}</p>
                <h2 class="headline">{!! nl2br(e($login['headline'])) !!}</h2>
                <p>{{ $login['text'] }}</p>
            </div>
            @if ($login['image'])
                <img class="art" src="{{ $login['image'] }}" alt="">
            @endif
            <small>{{ $login['footer'] }}</small>
        </aside>
    @endif

    <div class="form-side">
        <form method="POST" action="{{ $action }}">
            @csrf
            <div class="brand">
                @if ($branding['logo'])<img src="{{ $branding['logo'] }}" alt="">@endif
                {{ $branding['name'] }}
            </div>
            <h1>{{ $login['title'] }}</h1>
            <p class="intro">{{ $login['intro'] }}</p>

            @if ($status)<p class="message message--ok">{{ $status }}</p>@endif
            @if ($error)<p class="message message--error">{{ $error }}</p>@endif
            @if ($errors->any())<p class="message message--error" role="alert">{{ $errors->first() }}</p>@endif

            <label>
                Email address
                <input type="email" name="email" value="{{ old('email') }}" autocomplete="email" required autofocus>
            </label>
            <label>
                <span class="row">Password <a href="{{ $forgotPasswordUrl }}">Forgot password?</a></span>
                <input type="password" name="password" autocomplete="current-password" required>
            </label>
            <label class="remember">
                <input type="checkbox" name="remember" value="1"> Remember me
            </label>
            <button type="submit">Log in</button>
        </form>
    </div>
</main>
</body>
</html>
