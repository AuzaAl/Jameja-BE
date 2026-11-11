<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $config->get('ui.title') ?? config('app.name') }} - Swagger UI</title>
    <link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5.17.14/swagger-ui.css">
    <style>
        html { box-sizing: border-box; overflow-y: scroll; }
        *, *::before, *::after { box-sizing: inherit; }
        body { margin: 0; background: #fafafa; }
        .swagger-ui .topbar { display: none; }
        .swagger-ui .info { margin: 32px 0; }
        .swagger-ui .info .title small.version-stamp { background-color: #0f766e; }
        .swagger-ui .btn.authorize { border-color: #0f766e; color: #0f766e; }
        .swagger-ui .btn.authorize svg { fill: #0f766e; }
    </style>
</head>
<body>
<div id="swagger-ui"></div>

<script src="https://unpkg.com/swagger-ui-dist@5.17.14/swagger-ui-bundle.js"></script>
<script src="https://unpkg.com/swagger-ui-dist@5.17.14/swagger-ui-standalone-preset.js"></script>
<script>
    const spec = @json($spec);
    const cookieValue = (name) => {
        const cookie = document.cookie
            .split(';')
            .map((item) => item.trim())
            .find((item) => item.startsWith(name + '='));

        return cookie ? decodeURIComponent(cookie.slice(name.length + 1)) : null;
    };

    window.ui = SwaggerUIBundle({
        spec,
        dom_id: '#swagger-ui',
        deepLinking: true,
        displayRequestDuration: true,
        filter: true,
        persistAuthorization: true,
        tryItOutEnabled: true,
        withCredentials: true,
        docExpansion: 'none',
        defaultModelsExpandDepth: 2,
        defaultModelExpandDepth: 2,
        tagsSorter: 'alpha',
        operationsSorter: 'alpha',
        presets: [
            SwaggerUIBundle.presets.apis,
            SwaggerUIStandalonePreset,
        ],
        layout: 'StandaloneLayout',
        requestInterceptor: (request) => {
            const token = cookieValue('XSRF-TOKEN');

            if (token) {
                request.headers['X-XSRF-TOKEN'] = token;
            }

            return request;
        },
    });
</script>
</body>
</html>
