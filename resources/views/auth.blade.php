<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>Sign In &middot; Amazon Shipping Label Cropper</title>

        @fonts
        @vite(['resources/css/app.css', 'resources/js/auth.js'])
    </head>
    <body class="min-h-screen bg-[#f6f7f9] font-sans text-[#17202a] antialiased">
        <div id="auth-app"></div>

        <script id="auth-config" type="application/json">@json($authConfig)</script>
    </body>
</html>
