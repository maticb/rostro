<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TradeLedger · Client portal</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body data-key="{{ config('broadcasting.connections.reverb.key') }}" data-port="{{ $port }}">
    <header>
        <div class="wrap">
            <div class="brand">
                <svg viewBox="0 0 36 36" aria-hidden="true">
                    <path fill="#00977b" d="M1 7 19 0v9L1 16zM1 20l18-7v9L1 29z"/>
                    <path fill="currentColor" d="m23 9 12-5v21L12 35v-7l11-5z"/>
                </svg>TradeLedger
            </div>
            <div id="session" hidden>
                <label>MT5 account <select aria-label="MT5 account"></select></label>
                <button id="logout" type="button">Sign out
                    <svg viewBox="0 0 24 24"><path d="M10 4H4v16h6M10 12h11m-5-5 5 5-5 5"/></svg>
                </button>
            </div>
        </div>
    </header>
    <main>
        <div id="login">
            <form method="post">
                <h1>Welcome back</h1>
                <p>Sign in to view your trading accounts.</p>
                <label for="email">Email address</label>
                <input id="email" type="email" required autocomplete="username" @if($demo) value="alice@example.test" @endif>
                <label for="password">Password</label>
                <div class="password">
                    <input id="password" type="password" required autocomplete="current-password" @if($demo) value="password" @endif>
                    <button id="reveal" type="button" aria-label="Show password" aria-pressed="false">
                        <svg viewBox="0 0 24 24"><path d="M2 12Q12 -3 22 12Q12 27 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
                <p role="alert"></p>
                <button class="primary" type="submit" disabled>Sign in
                    <svg viewBox="0 0 24 24"><path d="M3 12h18m-7-7 7 7-7 7"/></svg>
                </button>
                @if($demo)
                    <fieldset>
                        <legend>Demo profiles</legend>
                        <button type="button" data-user="alice" aria-pressed="true"><span>A</span>Alice<small>2 accounts</small></button>
                        <button type="button" data-user="bob" aria-pressed="false"><span>B</span>Bob<small>1 account</small></button>
                    </fieldset>
                @endif
                <noscript>Enable JavaScript to sign in and view positions.</noscript>
            </form>
            <aside aria-hidden="true">
                <div class="caption"><i></i> Client portal</div>
                <div class="art"></div>
                <div class="slogan">Your positions,<br>in real time.</div>
            </aside>
        </div>
        <div class="wrap" id="workspace" hidden>
            <trade-positions></trade-positions>
            <p class="footnote" hidden>No trading accounts are linked to this profile.</p>
        </div>
    </main>
</body>
</html>
