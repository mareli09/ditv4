<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title', __('pilot.form.title')) · 4CESO</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f4f6f8; }
        .brand { background: #0a3d62; color: #fff; }
        .rating-group .btn { min-width: 3.2rem; }
        .hp { position: absolute; left: -10000px; width: 1px; height: 1px; overflow: hidden; }
    </style>
</head>
<body>
    <header class="brand py-2 px-3 mb-3"><strong>4CESO</strong> <span class="small opacity-75">· {{ __('pilot.form.title') }}</span></header>
    <main class="container pb-5" style="max-width: 640px;">
        @yield('content')
    </main>
</body>
</html>
