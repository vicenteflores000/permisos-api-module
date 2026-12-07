<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * Valida que entrar desde un navegador a la raíz redirija a INSAMU.
     */
    public function test_the_root_route_redirects_browsers_to_insamu(): void
    {
        $response = $this->get('/');

        $response->assertRedirect('https://insamu.mdonihue.cl');
    }

    /**
     * Valida que la raíz retorne el estado operativo y la versión de la API cuando se pide JSON.
     */
    public function test_the_application_returns_operational_status_and_version(): void
    {
        $response = $this->getJson('/');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'operativa',
                'version' => config('app.version', '1.0.0'),
            ]);
    }

    /**
     * Valida que la raíz reporte estado no operativo cuando la base de datos falla.
     */
    public function test_the_application_reports_unoperational_status_when_database_fails(): void
    {
        DB::shouldReceive('connection->getPdo')
            ->andThrow(new \Exception('Database connection failed'));

        $response = $this->getJson('/');

        $response->assertStatus(503)
            ->assertJson([
                'status' => 'no operativa',
                'version' => config('app.version', '1.0.0'),
            ]);
    }

    /**
     * Valida que los formularios web heredados hayan sido eliminados (solo API).
     */
    public function test_legacy_web_forms_are_not_exposed(): void
    {
        $this->get('/rrhh/gestor-saldos')->assertStatus(404);
        $this->get('/solicitar-permiso')->assertStatus(404);
        $this->get('/rrhh/plantilla-saldos.csv')->assertStatus(404);
    }
}
