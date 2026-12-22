<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $settings['title'] }}</title>
    <link rel="stylesheet" href="/assets/admin-v2/app.css?v={{ $styleVersion }}">
</head>
<body>
    <div id="root"></div>
    <script>window.settings = {{ Illuminate\Support\Js::from($settings) }};</script>
    <script type="module" src="/assets/admin-v2/app.js?v={{ $scriptVersion }}"></script>
</body>
</html>
