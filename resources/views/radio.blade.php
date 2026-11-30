<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- YouTube refuses to play embeds that don't send a Referer (error 153). --}}
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <link rel='stylesheet' href='https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.2/css/all.min.css'>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link rel='stylesheet' href='https://fonts.googleapis.com/css2?family=Roboto:wght@100&amp;display=swap'>
    @vite([
        'resources/sass/app.scss',
        'resources/sass/settings_christian.scss',
        'resources/sass/settings_christmaspiano.scss',
        'resources/sass/settings_piano.scss',
        'resources/sass/settings_metal.scss',
        'resources/js/app.js',
    ])
    <link rel="icon" href="https://image.flaticon.com/icons/svg/2983/2983687.svg">
    <title>{{ env('APP_NAME' )}}</title>
    {!! $opengraph !!}
    @include('partials.analytics')
</head>
<body class="site-{{ strtolower(env('APP_SETTINGS_MODEL')) }}">
<div id="app"></div>
<script>
    const adminComponent = 'Admin{{ env('APP_SETTINGS_MODEL') }}';
    const settingsComponent = 'Settings{{ env('APP_SETTINGS_MODEL') }}';
    const allowAdmin = {{ env('ALLOW_ADMIN') }};
    @if (isset($type) && isset($id))
    const selectedType = '{{ $type }}';
    const selectedId = '{{ $id }}';
    @else
    const selectedType = '';
    const selectedId = '';
    @endif
</script>
<script src="https://w.soundcloud.com/player/api.js"></script>
</body>
</html>