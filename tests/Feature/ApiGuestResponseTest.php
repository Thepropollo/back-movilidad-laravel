<?php

namespace Tests\Feature;

use Tests\TestCase;

class ApiGuestResponseTest extends TestCase
{
    public function test_guest_without_accept_header_receives_json_401(): void
    {
        $this->get('/api/me')->assertUnauthorized()
            ->assertJsonPath('message', 'Sesión no válida o vencida.');
    }

    public function test_guest_requesting_html_still_receives_json_401(): void
    {
        $this->get('/api/me', ['Accept' => 'text/html'])->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json');
    }

    public function test_guest_requesting_json_receives_json_401(): void
    {
        $this->getJson('/api/me')->assertUnauthorized()
            ->assertJsonPath('message', 'Sesión no válida o vencida.');
    }
}
