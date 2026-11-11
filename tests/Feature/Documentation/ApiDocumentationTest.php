<?php

it('renders the swagger ui', function () {
    config(['scramble.docs_enabled' => true]);

    $this->get('/docs/api')
        ->assertOk()
        ->assertSee('SwaggerUIBundle')
        ->assertSee('SwaggerUIStandalonePreset');
});

it('exports an enriched openapi document', function () {
    config(['scramble.docs_enabled' => true]);

    $this->getJson('/docs/api.json')
        ->assertOk()
        ->assertJsonPath('openapi', '3.1.0')
        ->assertJsonPath('info.title', 'JaMeJa API')
        ->assertJsonPath('info.version', '1.0.0')
        ->assertJsonPath('paths./orders.post.summary', 'Buat pesanan')
        ->assertJsonPath('paths./orders.post.tags.0', 'Pesanan')
        ->assertJsonFragment([
            'name' => 'Idempotency-Key',
            'in' => 'header',
        ]);
});

it('keeps api docs private outside local by default', function () {
    config(['scramble.docs_enabled' => false]);

    $this->get('/docs/api')->assertForbidden();
});
