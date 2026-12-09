<?php

namespace Tests\Feature;

use App\Services\PermisoArchivoStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SharePointArchivoStorageTest extends TestCase
{
    use RefreshDatabase;

    private string $apiSecret = 'test_secret_sharepoint_2026';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'insamu.api_secret_key' => $this->apiSecret,
            'insamu.submissions_open_from' => '',
            'insamu.min_permit_date' => '',
            'services.sharepoint.driver' => 'sharepoint',
            'services.sharepoint.tenant_id' => 'tenant-test-id',
            'services.sharepoint.client_id' => 'client-test-id',
            'services.sharepoint.client_secret' => 'client-test-secret',
            'services.sharepoint.site_hostname' => 'mdonihue.sharepoint.com',
            'services.sharepoint.site_path' => '/sites/ArchivosSalud',
            'services.sharepoint.drive_id' => '',
            'services.sharepoint.root_folder' => 'Permisos',
            'services.sharepoint.chunk_size_bytes' => 327680, // 320 KiB para probar múltiples chunks en test
        ]);
    }

    private function apiHeaders(): array
    {
        return [
            'X-API-SECRET-KEY' => $this->apiSecret,
            'Accept' => 'application/json',
        ];
    }

    public function test_builds_expected_folder_tree_and_sanitized_filename(): void
    {
        $service = app(PermisoArchivoStorageService::class);
        $file = UploadedFile::fake()->create('citacion.pdf', 100, 'application/pdf');

        $segments = $service->buildSharePointSegments([
            'fecha' => '2027-05-10',
            'establecimiento' => 'CESFAM Doñihue',
            'nombre' => 'Karen Andrade Lizana',
            'rut' => '13.459.088-2',
            'tipo_permiso' => 'capacitacion_reunion_servicio',
        ]);

        $this->assertSame([
            'Permisos',
            '2027',
            'CESFAM Doñihue',
            'KAREN ANDRADE LIZANA - 13.459.088-2',
            'Capacitación - Reunión Comisión de Servicio',
        ], $segments);

        $fileName = $service->buildSharePointFileName($file, [
            'fecha' => '2027-05-10',
            'rut' => '13.459.088-2',
            'categoria' => 'cometido',
            'folio' => 42,
        ]);

        $this->assertMatchesRegularExpression('/^2027-05-10_13\.459\.088-2_cometido_Folio-42_[a-f0-9]{8}\.pdf$/', $fileName);
    }

    public function test_chunked_upload_creates_folders_and_downloads_by_item_id(): void
    {
        $createdFolders = [];
        $chunkRanges = [];
        $chunkHadAuthHeader = false;
        $folderCounter = 0;

        Http::fake(function (HttpClientRequest $request) use (&$createdFolders, &$chunkRanges, &$chunkHadAuthHeader, &$folderCounter) {
            $url = $request->url();

            if (str_contains($url, 'login.microsoftonline.com')) {
                return Http::response(['access_token' => 'fake-graph-token'], 200);
            }

            if ($request->method() === 'GET' && str_contains($url, '/v1.0/sites/mdonihue.sharepoint.com:/sites/ArchivosSalud')) {
                return Http::response(['id' => 'site-archivos-salud'], 200);
            }

            if ($request->method() === 'GET' && str_ends_with($url, '/sites/site-archivos-salud/drive')) {
                return Http::response(['id' => 'drive-documentos-compartidos'], 200);
            }

            if ($request->method() === 'GET' && str_contains($url, '/drives/drive-documentos-compartidos/root:/')) {
                return Http::response(['error' => ['code' => 'itemNotFound']], 404);
            }

            if ($request->method() === 'POST' && str_ends_with($url, '/children')) {
                $folderCounter++;
                $createdFolders[] = $request->data()['name'] ?? '';

                return Http::response(['id' => "folder-{$folderCounter}", 'name' => $request->data()['name'] ?? ''], 201);
            }

            if ($request->method() === 'POST' && str_contains($url, 'createUploadSession')) {
                return Http::response(['uploadUrl' => 'https://mdonihue.sharepoint.com/upload-session-123'], 200);
            }

            if ($request->method() === 'PUT' && str_contains($url, 'upload-session-123')) {
                if ($request->hasHeader('Authorization')) {
                    $chunkHadAuthHeader = true;
                }
                $range = $request->header('Content-Range')[0] ?? '';
                $chunkRanges[] = $range;

                // Primer bloque: 202 Accepted; último bloque: 201 Created con DriveItem ID
                if (count($chunkRanges) === 1) {
                    return Http::response(['nextExpectedRanges' => ['327680-']], 202);
                }

                return Http::response(['id' => 'SPITEM998877', 'name' => 'respaldo.pdf'], 201);
            }

            if ($request->method() === 'GET' && str_contains($url, '/drives/drive-documentos-compartidos/items/SPITEM998877')) {
                return Http::response([
                    'id' => 'SPITEM998877',
                    'name' => '2027-05-10_13.459.088-2_respaldo_abcd1234.pdf',
                    'file' => ['mimeType' => 'application/pdf'],
                    '@microsoft.graph.downloadUrl' => 'https://mdonihue.sharepoint.com/direct-download-pdf',
                ], 200);
            }

            if ($request->method() === 'GET' && str_contains($url, 'direct-download-pdf')) {
                return Http::response('%PDF-1.4 fake sharepoint content', 200, ['Content-Type' => 'application/pdf']);
            }

            return Http::response(['error' => "Unexpected URL: {$request->method()} {$url}"], 500);
        });

        // Archivo de ~450 KB (> 320 KiB) para forzar 2 chunks reales en createUploadSession
        $largeFile = UploadedFile::fake()->createWithContent('citacion_grande.pdf', str_repeat('A', 450000));

        $res = $this->withHeaders($this->apiHeaders())->post('/api/permisos', [
            'insamu_user_id' => 'karen.andrade@mdonihue.cl',
            'nombre_solicitante' => 'Karen Andrade Lizana',
            'rut_solicitante' => '13.459.088-2',
            'cargo_solicitante' => 'Asistente Social',
            'unidad_solicitante' => 'CESFAM Doñihue',
            'tipo_permiso' => 'capacitacion_reunion_servicio',
            'fecha_inicio' => '2027-05-10',
            'fecha_fin' => '2027-05-10',
            'dias_solicitados' => 1,
            'jornada' => 'Completa',
            'motivo' => 'Jornada regional pueblo tribal en Rancagua',
            'archivo' => $largeFile,
            'insamu_visador_id' => 'dir.desam@mdonihue.cl',
            'nombre_visador' => 'Directora DESAM',
            'visadores' => [
                [
                    'insamu_visador_id' => 'dir.desam@mdonihue.cl',
                    'nombre_visador' => 'Directora DESAM',
                    'rol_firma' => 'direccion_desam',
                    'orden' => 1,
                ],
            ],
        ]);

        $res->assertStatus(201);
        $solicitudId = $res->json('data.id');
        $this->assertSame('sp:SPITEM998877', $res->json('data.archivo_adjunto_url'));

        // Verificar creación automática de carpetas en orden exacto
        $this->assertSame([
            'Permisos',
            '2027',
            'CESFAM Doñihue',
            'KAREN ANDRADE LIZANA - 13.459.088-2',
            'Capacitación - Reunión Comisión de Servicio',
        ], $createdFolders);

        // Verificar subida gradual en 2 bloques exactos sin header Authorization en uploadUrl
        $this->assertFalse($chunkHadAuthHeader);
        $this->assertSame([
            'bytes 0-327679/450000',
            'bytes 327680-449999/450000',
        ], $chunkRanges);

        // Descargar por item_id desde el endpoint del API
        $dl = $this->withHeaders($this->apiHeaders())->get("/api/permisos/{$solicitudId}/adjunto");
        $dl->assertStatus(200);
        $this->assertSame('%PDF-1.4 fake sharepoint content', $dl->getContent());
    }

    public function test_deletes_sharepoint_file_on_validation_rollback(): void
    {
        $deletedUrl = null;

        Http::fake(function (HttpClientRequest $request) use (&$deletedUrl) {
            $url = $request->url();

            if (str_contains($url, 'login.microsoftonline.com')) {
                return Http::response(['access_token' => 'fake-token'], 200);
            }
            if ($request->method() === 'GET' && str_contains($url, '/sites/mdonihue.sharepoint.com:')) {
                return Http::response(['id' => 'site-1'], 200);
            }
            if ($request->method() === 'GET' && str_ends_with($url, '/sites/site-1/drive')) {
                return Http::response(['id' => 'drive-1'], 200);
            }
            if ($request->method() === 'GET' && str_contains($url, '/root:/')) {
                return Http::response(['id' => 'folder-existing'], 200);
            }
            if ($request->method() === 'POST' && str_contains($url, 'createUploadSession')) {
                return Http::response(['uploadUrl' => 'https://mdonihue.sharepoint.com/upload-rb'], 200);
            }
            if ($request->method() === 'PUT' && str_contains($url, 'upload-rb')) {
                return Http::response(['id' => 'SP_ROLLBACK_ITEM'], 201);
            }
            if ($request->method() === 'DELETE' && str_contains($url, '/items/SP_ROLLBACK_ITEM')) {
                $deletedUrl = $url;

                return Http::response('', 204);
            }

            return Http::response([], 500);
        });

        // Solicitar permiso administrativo SIN saldo configurado -> debe fallar 422 y eliminar SP_ROLLBACK_ITEM
        $res = $this->withHeaders($this->apiHeaders())->post('/api/permisos', [
            'insamu_user_id' => 'sin.saldo@mdonihue.cl',
            'nombre_solicitante' => 'Sin Saldo',
            'rut_solicitante' => '20.111.222-3',
            'unidad_solicitante' => 'DESAM',
            'tipo_permiso' => 'feriado_legal',
            'fecha_inicio' => '2027-08-02',
            'fecha_fin' => '2027-08-02',
            'dias_solicitados' => 1,
            'jornada' => 'Completa',
            'motivo' => 'Prueba rollback SharePoint',
            'archivo' => UploadedFile::fake()->createWithContent('doc.pdf', '%PDF-1.4 test'),
            'insamu_visador_id' => 'dir.desam@mdonihue.cl',
            'nombre_visador' => 'Directora DESAM',
            'visadores' => [
                [
                    'insamu_visador_id' => 'dir.desam@mdonihue.cl',
                    'nombre_visador' => 'Directora DESAM',
                    'rol_firma' => 'direccion_desam',
                    'orden' => 1,
                ],
            ],
        ]);

        $res->assertStatus(422);
        $this->assertNotNull($deletedUrl);
        $this->assertStringContainsString('/items/SP_ROLLBACK_ITEM', $deletedUrl);
    }
}
