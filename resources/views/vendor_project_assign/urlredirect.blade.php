@php
    $targetUrl = $targetUrl ?? route('api.s2c', [
        '3ASPID' => '3AS_API-072026-0008',
        'country' => 'India',
        'link' => 'live',
        'ccode' => 'aaaa',
    ]);
@endphp

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>3AS API - Survey</title>

    <style>
        * {
            box-sizing: border-box;
        }

        html,
        body {
            margin: 0;
            padding: 0;
            width: 100%;
            height: 100%;
        }

        body {
            font-family: Arial, sans-serif;
            background: #f5f5f5;
        }

        .iframe-container {
            width: 100%;
            height: 100vh;
            padding: 20px;
        }

        iframe {
            display: block;
            width: 100%;
            height: 100%;
            border: none;
            background: #fff;
        }
    </style>
</head>

<body>
    <div class="iframe-container">
        <iframe
            src="{{ e($targetUrl) }}"
            title="3AS Survey"
            allowfullscreen>
        </iframe>
    </div>
</body>
</html>


