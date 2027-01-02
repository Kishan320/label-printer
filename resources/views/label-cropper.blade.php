<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>Amazon Shipping Label Cropper</title>

        @fonts
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="min-h-screen bg-[#f6f7f9] font-sans text-[#17202a] antialiased">
        <div id="app"></div>

        <script id="label-cropper-config" type="application/json">@json($cropperConfig)</script>
    </body>
</html>
