<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Bedienungsanleitung – Hausverwaltung</title>
    {{-- Relativ, damit es in der statischen Datei public/docs/anleitung.html und unter /help gilt. --}}
    <link rel="icon" href="../{{ \App\Support\Branding::FAVICON_ICO }}" sizes="32x32">
    <link rel="icon" type="image/svg+xml" href="../{{ \App\Support\Branding::path(\App\Support\Branding::APP_ICON) }}">
    <link rel="apple-touch-icon" href="../{{ \App\Support\Branding::TOUCH_ICON }}">
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            max-width: 860px;
            margin: 0 auto;
            padding: 2rem 1.5rem 4rem;
            color: #1f2937;
            line-height: 1.6;
        }
        h1, h2, h3 { color: #111827; line-height: 1.3; }
        h1 { border-bottom: 2px solid #e5e7eb; padding-bottom: .5rem; }
        h2 { margin-top: 2.5rem; border-bottom: 1px solid #e5e7eb; padding-bottom: .3rem; }
        code { background: #f3f4f6; padding: .1rem .3rem; border-radius: .25rem; font-size: .9em; }
        a { color: #4f46e5; }
        ul, ol { padding-left: 1.4rem; }
        li { margin-bottom: .3rem; }
        img { max-width: 100%; height: auto; border: 1px solid #e5e7eb; border-radius: .375rem; margin: .5rem 0 1rem; }
    </style>
</head>
<body>
    {!! $body !!}
</body>
</html>
