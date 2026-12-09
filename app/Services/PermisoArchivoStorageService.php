<?php

namespace App\Services;

use Carbon\Carbon;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class PermisoArchivoStorageService
{
    public const SHAREPOINT_PREFIX = 'sp:';

    private const GRAPH_CHUNK_GRANULARITY = 327680; // 320 KiB requerido por Microsoft Graph

    public function usesSharePoint(): bool
    {
        return strtolower(trim((string) config('services.sharepoint.driver', 'local'))) === 'sharepoint';
    }

    public function isSharePointReference(?string $ref): bool
    {
        if (! is_string($ref) || ! str_starts_with($ref, self::SHAREPOINT_PREFIX)) {
            return false;
        }

        $itemId = substr($ref, strlen(self::SHAREPOINT_PREFIX));

        return $itemId !== '' && (bool) preg_match('/^[A-Za-z0-9\-_!]+$/', $itemId);
    }

    public function esReferenciaValida(?string $ref, string $prefijoLocal): bool
    {
        if (empty($ref)) {
            return false;
        }

        if ($this->isSharePointReference($ref)) {
            return true;
        }

        return str_starts_with($ref, $prefijoLocal)
            && ! str_contains($ref, '..')
            && ! str_contains($ref, "\0");
    }

    /**
     * Almacena el archivo en SharePoint (subida gradual por bloques) o en disco local según configuración.
     *
     * @param  array{
     *     carpeta_local: string,
     *     prefijo_local?: string,
     *     categoria: string,
     *     fecha: string,
     *     establecimiento?: ?string,
     *     nombre?: ?string,
     *     rut?: ?string,
     *     tipo_permiso?: ?string,
     *     folio?: ?int
     * }  $contexto
     *
     * @throws Exception
     */
    public function almacenar(UploadedFile $archivo, array $contexto): string
    {
        if ($this->usesSharePoint()) {
            return $this->subirASharePoint($archivo, $contexto);
        }

        $extension = strtolower($archivo->getClientOriginalExtension() ?: $archivo->guessExtension() ?: 'bin');
        $prefijo = $contexto['prefijo_local'] ?? 'doc';
        $carpeta = $contexto['carpeta_local'];
        $fecha = ! empty($contexto['fecha']) ? Carbon::parse($contexto['fecha']) : now();
        $nombreSeguro = "{$prefijo}_".Str::uuid()->toString().'.'.$extension;
        $directorio = "{$carpeta}/".$fecha->format('Y/m');
        $disco = config('filesystems.default', 'local');

        return (string) $archivo->storeAs($directorio, $nombreSeguro, $disco);
    }

    /**
     * Descarga o visualiza un archivo desde SharePoint (`sp:<itemId>`) o desde disco local.
     */
    public function descargar(string $ref, ?string $nombreDescarga = null, bool $forzarDescarga = false): Response
    {
        if ($this->isSharePointReference($ref)) {
            return $this->descargarDesdeSharePoint($ref, $nombreDescarga, $forzarDescarga);
        }

        $disco = config('filesystems.default', 'local');
        if (! Storage::disk($disco)->exists($ref)) {
            return response()->json([
                'status' => 'error',
                'message' => 'El archivo no fue encontrado en el almacenamiento.',
            ], 404);
        }

        if ($forzarDescarga) {
            return Storage::disk($disco)->download($ref, $nombreDescarga);
        }

        return Storage::disk($disco)->response($ref);
    }

    /**
     * Elimina un archivo (usado para rollback si falla la BD o al reemplazar adjuntos).
     */
    public function eliminar(?string $ref): void
    {
        if (empty($ref)) {
            return;
        }

        if ($this->isSharePointReference($ref)) {
            try {
                $token = $this->getAccessToken();
                $driveId = $this->resolveDriveId($token);
                $itemId = substr($ref, strlen(self::SHAREPOINT_PREFIX));

                Http::timeout(20)
                    ->withToken($token)
                    ->delete("https://graph.microsoft.com/v1.0/drives/{$driveId}/items/{$itemId}");
            } catch (\Throwable $e) {
                Log::warning("[PermisoArchivoStorageService] No se pudo eliminar item SharePoint ({$ref}): ".$e->getMessage());
            }

            return;
        }

        $disco = config('filesystems.default', 'local');
        Storage::disk($disco)->delete($ref);
    }

    /**
     * Construye los segmentos de carpeta en SharePoint:
     * Permisos / {AÑO} / {ESTABLECIMIENTO} / {NOMBRE - RUT} / {TIPO}
     *
     * @param  array<string, mixed>  $contexto
     * @return list<string>
     */
    public function buildSharePointSegments(array $contexto): array
    {
        $root = $this->sanitizeSegment((string) config('services.sharepoint.root_folder', 'Permisos'), 'Permisos');
        $fecha = ! empty($contexto['fecha']) ? Carbon::parse((string) $contexto['fecha']) : now();
        $anio = $fecha->format('Y');

        $establecimiento = $this->sanitizeSegment((string) ($contexto['establecimiento'] ?? ''), 'Sin Establecimiento');
        $nombre = mb_strtoupper(trim((string) ($contexto['nombre'] ?? '')), 'UTF-8');
        $rut = mb_strtoupper(trim((string) ($contexto['rut'] ?? '')), 'UTF-8');

        $carpetaFuncionario = match (true) {
            $nombre !== '' && $rut !== '' => "{$nombre} - {$rut}",
            $nombre !== '' => $nombre,
            $rut !== '' => $rut,
            default => 'Sin Funcionario',
        };
        $carpetaFuncionario = $this->sanitizeSegment($carpetaFuncionario, 'Sin Funcionario');

        $tipoLabel = $this->formatTipoPermisoLabel((string) ($contexto['tipo_permiso'] ?? ''));
        $tipoSegment = $this->sanitizeSegment($tipoLabel, 'Otros Permisos');

        return [$root, $anio, $establecimiento, $carpetaFuncionario, $tipoSegment];
    }

    /**
     * Construye el nombre de archivo con fecha (YYYY-MM-DD), RUT, categoría, folio opcional y sufijo único.
     *
     * @param  array<string, mixed>  $contexto
     */
    public function buildSharePointFileName(UploadedFile $archivo, array $contexto): string
    {
        $fecha = ! empty($contexto['fecha']) ? Carbon::parse((string) $contexto['fecha'])->format('Y-m-d') : now()->format('Y-m-d');
        $rutRaw = mb_strtoupper(trim((string) ($contexto['rut'] ?? 'SIN-RUT')), 'UTF-8');
        $rutSeguro = $this->sanitizeSegment(preg_replace('/\s+/', '', $rutRaw) ?: 'SIN-RUT', 'SIN-RUT');
        $categoria = $this->sanitizeSegment(strtolower((string) ($contexto['categoria'] ?? 'doc')), 'doc');
        $folioPart = ! empty($contexto['folio']) ? '_Folio-'.(int) $contexto['folio'] : '';
        $shortUuid = substr(str_replace('-', '', Str::uuid()->toString()), 0, 8);
        $extension = strtolower($archivo->getClientOriginalExtension() ?: $archivo->guessExtension() ?: 'bin');

        return "{$fecha}_{$rutSeguro}_{$categoria}{$folioPart}_{$shortUuid}.{$extension}";
    }

    /**
     * Sube un archivo a SharePoint usando Microsoft Graph Upload Session en bloques (múltiplos de 320 KiB).
     *
     * @param  array<string, mixed>  $contexto
     *
     * @throws Exception
     */
    protected function subirASharePoint(UploadedFile $archivo, array $contexto): string
    {
        $token = $this->getAccessToken();
        $driveId = $this->resolveDriveId($token);
        $segments = $this->buildSharePointSegments($contexto);
        $folderId = $this->ensureFolderPath($token, $driveId, $segments);
        $fileName = $this->buildSharePointFileName($archivo, $contexto);
        $encodedName = rawurlencode($fileName);

        $realPath = $archivo->getRealPath();
        if (! $realPath || ! is_file($realPath)) {
            throw new Exception('No fue posible leer el archivo temporal para subirlo a SharePoint.');
        }

        $totalSize = (int) filesize($realPath);
        if ($totalSize === 0) {
            $putResponse = Http::timeout(30)
                ->withToken($token)
                ->withBody('', 'application/octet-stream')
                ->put("https://graph.microsoft.com/v1.0/drives/{$driveId}/items/{$folderId}:/{$encodedName}:/content");

            if (! $putResponse->successful() || empty($putResponse->json('id'))) {
                throw new Exception('Error al subir archivo vacío a SharePoint (HTTP '.$putResponse->status().').');
            }

            return self::SHAREPOINT_PREFIX.$putResponse->json('id');
        }

        // 1. Crear sesión de subida gradual (Upload Session)
        $sessionResponse = Http::timeout(30)
            ->withToken($token)
            ->post("https://graph.microsoft.com/v1.0/drives/{$driveId}/items/{$folderId}:/{$encodedName}:/createUploadSession", [
                'item' => [
                    '@microsoft.graph.conflictBehavior' => 'rename',
                    'name' => $fileName,
                ],
            ]);

        if (! $sessionResponse->successful() || empty($sessionResponse->json('uploadUrl'))) {
            $errMsg = (string) ($sessionResponse->json('error.message') ?? $sessionResponse->body());
            throw new Exception("No se pudo iniciar la sesión de subida en SharePoint (HTTP {$sessionResponse->status()}): {$errMsg}");
        }

        $uploadUrl = (string) $sessionResponse->json('uploadUrl');
        $chunkSize = $this->resolveAlignedChunkSize();
        $handle = fopen($realPath, 'rb');
        if ($handle === false) {
            throw new Exception('No fue posible abrir el flujo del archivo para subida por bloques.');
        }

        $uploadedItemId = null;

        try {
            $offset = 0;
            while ($offset < $totalSize) {
                $chunk = fread($handle, $chunkSize);
                if ($chunk === false || $chunk === '') {
                    break;
                }

                $chunkLen = strlen($chunk);
                $endByte = $offset + $chunkLen - 1;

                // Microsoft Graph requiere NO enviar Authorization en la uploadUrl preautenticada.
                $chunkResponse = Http::timeout(60)
                    ->withHeaders([
                        'Content-Length' => (string) $chunkLen,
                        'Content-Range' => "bytes {$offset}-{$endByte}/{$totalSize}",
                    ])
                    ->withBody($chunk, 'application/octet-stream')
                    ->put($uploadUrl);

                if (! in_array($chunkResponse->status(), [200, 201, 202], true)) {
                    $errMsg = (string) ($chunkResponse->json('error.message') ?? $chunkResponse->body());
                    throw new Exception("Error subiendo bloque {$offset}-{$endByte}/{$totalSize} a SharePoint (HTTP {$chunkResponse->status()}): {$errMsg}");
                }

                if (in_array($chunkResponse->status(), [200, 201], true)) {
                    $uploadedItemId = (string) ($chunkResponse->json('id') ?? '');
                }

                $offset += $chunkLen;
            }
        } catch (\Throwable $e) {
            // Cancelar la sesión huérfana si falló a mitad de la subida
            try {
                Http::timeout(10)->delete($uploadUrl);
            } catch (\Throwable) {
            }
            throw $e;
        } finally {
            fclose($handle);
        }

        if (empty($uploadedItemId)) {
            throw new Exception('SharePoint finalizó la subida pero no devolvió el identificador del archivo.');
        }

        return self::SHAREPOINT_PREFIX.$uploadedItemId;
    }

    /**
     * Descarga un archivo desde SharePoint usando el `driveItemId` almacenado en BD.
     */
    protected function descargarDesdeSharePoint(string $ref, ?string $nombreDescarga, bool $forzarDescarga): Response
    {
        try {
            $token = $this->getAccessToken();
            $driveId = $this->resolveDriveId($token);
            $itemId = substr($ref, strlen(self::SHAREPOINT_PREFIX));

            $metaResponse = Http::timeout(20)
                ->withToken($token)
                ->get("https://graph.microsoft.com/v1.0/drives/{$driveId}/items/{$itemId}", [
                    '$select' => 'id,name,file,@microsoft.graph.downloadUrl',
                ]);

            if ($metaResponse->status() === 404) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'El archivo no fue encontrado en SharePoint.',
                ], 404);
            }

            if (! $metaResponse->successful()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Error al consultar el archivo en SharePoint.',
                ], 502);
            }

            $meta = (array) $metaResponse->json();
            $downloadUrl = $meta['@microsoft.graph.downloadUrl'] ?? null;
            $mime = (string) ($meta['file']['mimeType'] ?? 'application/octet-stream');
            $filename = $nombreDescarga ?: (string) ($meta['name'] ?? "archivo_{$itemId}.pdf");

            $contentResponse = $downloadUrl
                ? Http::timeout(60)->get((string) $downloadUrl)
                : Http::timeout(60)->withToken($token)->get("https://graph.microsoft.com/v1.0/drives/{$driveId}/items/{$itemId}/content");

            if (! $contentResponse->successful()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No fue posible descargar el contenido desde SharePoint.',
                ], 502);
            }

            $disposition = $forzarDescarga ? 'attachment' : 'inline';
            $safeFilename = str_replace(['"', "\r", "\n"], '', $filename);

            return response($contentResponse->body(), 200, [
                'Content-Type' => $mime,
                'Content-Disposition' => "{$disposition}; filename=\"{$safeFilename}\"",
            ]);
        } catch (\Throwable $e) {
            Log::error("[PermisoArchivoStorageService] Error descargando desde SharePoint ({$ref}): ".$e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Error de conexión con SharePoint al obtener el archivo.',
            ], 502);
        }
    }

    /**
     * Obtiene token OAuth2 Client Credentials de Microsoft Entra ID (cacheado ~50 min).
     *
     * @throws Exception
     */
    protected function getAccessToken(): string
    {
        $tenantId = trim((string) config('services.sharepoint.tenant_id', ''));
        $clientId = trim((string) config('services.sharepoint.client_id', ''));
        $clientSecret = trim((string) config('services.sharepoint.client_secret', ''));

        if ($tenantId === '' || $clientId === '' || $clientSecret === '') {
            throw new Exception('Faltan credenciales de SharePoint (SHAREPOINT_TENANT_ID, SHAREPOINT_CLIENT_ID, SHAREPOINT_CLIENT_SECRET).');
        }

        $cacheKey = 'sharepoint_graph_token_'.md5($tenantId.'|'.$clientId);

        return (string) Cache::remember($cacheKey, 3000, function () use ($tenantId, $clientId, $clientSecret): string {
            $response = Http::timeout(20)->asForm()->post("https://login.microsoftonline.com/{$tenantId}/oauth2/v2.0/token", [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'scope' => 'https://graph.microsoft.com/.default',
                'grant_type' => 'client_credentials',
            ]);

            if (! $response->successful() || empty($response->json('access_token'))) {
                throw new Exception('No se pudo obtener token de Microsoft Graph (HTTP '.$response->status().').');
            }

            return (string) $response->json('access_token');
        });
    }

    /**
     * Resuelve el Drive ID de la biblioteca Documentos compartidos del sitio configurado.
     *
     * @throws Exception
     */
    protected function resolveDriveId(string $token): string
    {
        $configuredDriveId = trim((string) config('services.sharepoint.drive_id', ''));
        if ($configuredDriveId !== '') {
            return $configuredDriveId;
        }

        $hostname = trim((string) config('services.sharepoint.site_hostname', 'mdonihue.sharepoint.com'));
        $sitePath = '/'.ltrim(trim((string) config('services.sharepoint.site_path', '/sites/ArchivosSalud')), '/');
        $cacheKey = 'sharepoint_drive_id_'.md5($hostname.$sitePath);

        return (string) Cache::remember($cacheKey, 86400, function () use ($token, $hostname, $sitePath): string {
            $siteRes = Http::timeout(20)
                ->withToken($token)
                ->get("https://graph.microsoft.com/v1.0/sites/{$hostname}:{$sitePath}");

            if (! $siteRes->successful() || empty($siteRes->json('id'))) {
                throw new Exception("No se pudo resolver el sitio SharePoint {$hostname}{$sitePath} (HTTP {$siteRes->status()}).");
            }

            $siteId = (string) $siteRes->json('id');
            $driveRes = Http::timeout(20)
                ->withToken($token)
                ->get("https://graph.microsoft.com/v1.0/sites/{$siteId}/drive");

            if (! $driveRes->successful() || empty($driveRes->json('id'))) {
                throw new Exception("No se pudo resolver la biblioteca de documentos de {$hostname}{$sitePath} (HTTP {$driveRes->status()}).");
            }

            return (string) $driveRes->json('id');
        });
    }

    /**
     * Recorre y crea automáticamente cada carpeta del árbol en SharePoint (cacheando los IDs).
     *
     * @param  list<string>  $segments
     *
     * @throws Exception
     */
    protected function ensureFolderPath(string $token, string $driveId, array $segments): string
    {
        $parentId = 'root';
        $accumulatedPath = '';

        foreach ($segments as $segment) {
            $accumulatedPath = $accumulatedPath === '' ? $segment : "{$accumulatedPath}/{$segment}";
            $cacheKey = 'sharepoint_folder_id_'.md5($driveId.'|'.$accumulatedPath);
            $cachedId = Cache::get($cacheKey);

            if (is_string($cachedId) && $cachedId !== '') {
                $parentId = $cachedId;

                continue;
            }

            // 1. Verificar si la carpeta ya existe por ruta exacta
            $encodedPath = implode('/', array_map('rawurlencode', explode('/', $accumulatedPath)));
            $lookup = Http::timeout(20)
                ->withToken($token)
                ->get("https://graph.microsoft.com/v1.0/drives/{$driveId}/root:/{$encodedPath}", [
                    '$select' => 'id,name,folder',
                ]);

            if ($lookup->successful() && ! empty($lookup->json('id'))) {
                $folderId = (string) $lookup->json('id');
                Cache::put($cacheKey, $folderId, 21600);
                $parentId = $folderId;

                continue;
            }

            // 2. Crear la carpeta dentro del padre actual
            $childrenEndpoint = $parentId === 'root'
                ? "https://graph.microsoft.com/v1.0/drives/{$driveId}/root/children"
                : "https://graph.microsoft.com/v1.0/drives/{$driveId}/items/{$parentId}/children";

            $create = Http::timeout(20)
                ->withToken($token)
                ->post($childrenEndpoint, [
                    'name' => $segment,
                    'folder' => new \stdClass,
                    '@microsoft.graph.conflictBehavior' => 'fail',
                ]);

            if ($create->successful() && ! empty($create->json('id'))) {
                $folderId = (string) $create->json('id');
                Cache::put($cacheKey, $folderId, 21600);
                $parentId = $folderId;

                continue;
            }

            // Si otro request concurrente la creó justo al mismo tiempo (409), volver a consultarla
            if ($create->status() === 409) {
                $retryLookup = Http::timeout(20)
                    ->withToken($token)
                    ->get("https://graph.microsoft.com/v1.0/drives/{$driveId}/root:/{$encodedPath}", [
                        '$select' => 'id',
                    ]);
                if ($retryLookup->successful() && ! empty($retryLookup->json('id'))) {
                    $folderId = (string) $retryLookup->json('id');
                    Cache::put($cacheKey, $folderId, 21600);
                    $parentId = $folderId;

                    continue;
                }
            }

            $errMsg = (string) ($create->json('error.message') ?? $create->body());
            throw new Exception("No se pudo crear la carpeta '{$accumulatedPath}' en SharePoint (HTTP {$create->status()}): {$errMsg}");
        }

        return $parentId;
    }

    protected function resolveAlignedChunkSize(): int
    {
        $configured = (int) config('services.sharepoint.chunk_size_bytes', self::GRAPH_CHUNK_GRANULARITY * 4);
        if ($configured < self::GRAPH_CHUNK_GRANULARITY) {
            return self::GRAPH_CHUNK_GRANULARITY;
        }

        // Microsoft Graph exige múltiplos exactos de 320 KiB (327,680 bytes)
        return (int) (floor($configured / self::GRAPH_CHUNK_GRANULARITY) * self::GRAPH_CHUNK_GRANULARITY);
    }

    protected function sanitizeSegment(string $value, string $fallback = 'Sin Especificar'): string
    {
        $clean = str_replace(['/', '\\'], ' - ', $value);
        $clean = preg_replace('/["*:<>?|]/', '', $clean) ?? '';
        $clean = preg_replace('/\s+/', ' ', $clean) ?? '';
        $clean = trim($clean, " .-\t\n\r\0\x0B");

        if ($clean === '') {
            return $fallback;
        }

        return mb_substr($clean, 0, 80, 'UTF-8');
    }

    protected function formatTipoPermisoLabel(string $rawTipo): string
    {
        $slug = Str::slug($rawTipo, '_');

        return match ($slug) {
            'administrativo', 'permiso_administrativo' => 'Permiso Administrativo',
            'feriado_legal' => 'Feriado Legal',
            'compensacion_tiempo', 'compensacion_de_horas', 'compensacion_horas', 'dias_de_descanso_compensatorio' => 'Compensación de Horas',
            'fallecimiento_familiar', 'permiso_por_fallecimiento' => 'Fallecimiento Familiar',
            'nacimiento_hijo', 'nacimiento_de_hijo_a' => 'Nacimiento de Hijo-a',
            'capacitacion_autogestionada', 'capacitacion_auto_gestionada' => 'Capacitación Auto-Gestionada',
            'capacitacion_reunion_servicio', 'capacitacion_reunion_de_servicio', 'capacitacion_reunion_comision_de_servicio', 'capacitacion_comision_de_servicio' => 'Capacitación - Reunión Comisión de Servicio',
            'sin_goce', 'permiso_sin_goce_de_remuneraciones', 'permiso_sin_goce_de_sueldo' => 'Permiso Sin Goce de Sueldo',
            default => trim($rawTipo) !== '' ? trim($rawTipo) : 'Otros Permisos',
        };
    }
}
