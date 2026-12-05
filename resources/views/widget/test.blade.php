<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Website chat test · {{ $businessName }}</title>
    <style>
        body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: #f1f5f9; color: #1e293b; margin: 0; padding: 48px 24px; }
        main { max-width: 640px; margin: 0 auto; background: #fff; border-radius: 16px; padding: 32px; box-shadow: 0 4px 24px rgba(0,0,0,.06); }
        h1 { font-size: 22px; margin: 0 0 8px; }
        p { line-height: 1.6; color: #475569; }
    </style>
</head>
<body>
<main>
    <h1>Website chat test page</h1>
    <p>This page loads your website chat exactly as your customers will see it. Open the chat button in the corner and send a message: it appears in your Nexus inbox, and replies you send from the inbox show up here within a few seconds.</p>
    <p>Messages sent from this page are real conversations in your inbox.</p>
</main>
<script src="{{ asset('widget/nexus-chat.js') }}" data-nexus-key="{{ $key }}" defer></script>
</body>
</html>
