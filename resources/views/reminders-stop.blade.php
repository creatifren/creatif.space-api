<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <title>Reminder emails · Creatif Space</title>
    <style>
        :root { --bg: #FAFAF8; --surface: #FFFFFF; --ink: #0F172A; --muted: #5A6478; --line: #ECE9E2; }
        @media (prefers-color-scheme: dark) { :root { --bg: #0B1120; --surface: #111827; --ink: #F1F5F9; --muted: #A3ADBF; --line: #263043; } }
        html { background: var(--bg); }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px 16px; box-sizing: border-box; background: var(--bg); color: var(--ink);
               font: 400 15px/1.5 Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { width: 100%; max-width: 440px; background: var(--surface); border: 1px solid var(--line); border-radius: 16px; padding: 28px; box-sizing: border-box; }
        h1 { font-size: 20px; margin: 0 0 12px; }
        p { margin: 0; color: var(--muted); }
        button { margin-top: 20px; min-height: 44px; padding: 0 20px; border: 0; border-radius: 999px; background: var(--ink); color: var(--surface); font: inherit; font-weight: 600; cursor: pointer; }
    </style>
</head>
<body>
<main>
    @if ($done)
        <h1>Reminder emails are off</h1>
        <p>You won’t get reminders from Creatif Space anymore. Emails about your posts, your clients and your plan still arrive.</p>
    @else
        <h1>Stop reminder emails?</h1>
        <p>Emails about your posts, your clients and your plan still arrive.</p>
        <form method="post" action="{{ $action }}"><button type="submit">Stop reminder emails</button></form>
    @endif
</main>
</body>
</html>
