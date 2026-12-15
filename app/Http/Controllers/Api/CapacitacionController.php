<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CapacitacionVideo;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CapacitacionController extends Controller
{
    private const PROCESSES = [
        ['key' => 'capacitacion.consultar', 'label' => 'Consultar el centro de capacitación', 'modulo' => 'Centro de Capacitación'],
        ['key' => 'clientes.consultar', 'label' => 'Consultar clientes', 'modulo' => 'Clientes'],
        ['key' => 'clientes.crear', 'label' => 'Crear cliente', 'modulo' => 'Clientes'],
        ['key' => 'clientes.editar', 'label' => 'Editar cliente', 'modulo' => 'Clientes'],
        ['key' => 'cotizaciones.consultar', 'label' => 'Consultar cotizaciones', 'modulo' => 'Cotizaciones'],
        ['key' => 'cotizaciones.crear', 'label' => 'Crear cotización', 'modulo' => 'Cotizaciones'],
        ['key' => 'cotizaciones.aprobar', 'label' => 'Aprobar cotización', 'modulo' => 'Cotizaciones'],
        ['key' => 'cotizaciones.exportar', 'label' => 'Exportar cotización', 'modulo' => 'Cotizaciones'],
        ['key' => 'productos.consultar', 'label' => 'Consultar productos', 'modulo' => 'Productos'],
        ['key' => 'productos.crear', 'label' => 'Crear producto', 'modulo' => 'Productos'],
        ['key' => 'inventario.entrada', 'label' => 'Registrar entrada de inventario', 'modulo' => 'Inventario'],
        ['key' => 'inventario.salida', 'label' => 'Registrar salida de inventario', 'modulo' => 'Inventario'],
        ['key' => 'ordenes_compra.consultar', 'label' => 'Consultar órdenes de compra', 'modulo' => 'Ordenes de compra'],
        ['key' => 'ordenes_compra.crear', 'label' => 'Registrar orden de compra', 'modulo' => 'Ordenes de compra'],
        ['key' => 'licitaciones.consultar', 'label' => 'Consultar oportunidades', 'modulo' => 'Oportunidades'],
        ['key' => 'licitaciones.crear', 'label' => 'Registrar oportunidad', 'modulo' => 'Oportunidades'],
    ];

    public function index(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:150',
            'modulo' => 'nullable|string|max:80',
            'proceso' => ['nullable', Rule::in(array_column(self::PROCESSES, 'key'))],
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = CapacitacionVideo::query()
            ->with('creador:id,nombres,apellidos')
            ->activos()
            ->latest('updated_at');

        if (! $request->user()->hasRole('superadmin')) {
            $query->whereIn('proceso_key', array_values(array_filter(
                array_column(self::PROCESSES, 'key'),
                fn (string $key): bool => $this->processAccessible($request, $key),
            )));
        }

        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(fn ($builder) => $builder
                ->where('titulo', 'like', "%{$search}%")
                ->orWhere('descripcion', 'like', "%{$search}%"));
        }
        if (! empty($validated['modulo'])) $query->where('modulo', $validated['modulo']);
        if (! empty($validated['proceso'])) $query->where('proceso_key', $validated['proceso']);

        return response()->json($query->paginate($request->integer('per_page', 24)));
    }

    public function processes(Request $request): array
    {
        return array_values(array_filter(self::PROCESSES, fn (array $process): bool => $this->processAccessible($request, $process['key'])));
    }

    public function processVideos(Request $request, string $key)
    {
        abort_unless(collect(self::PROCESSES)->contains('key', $key) && $this->processAccessible($request, $key), 404);

        return response()->json(
            CapacitacionVideo::query()->activos()->where('proceso_key', $key)->latest('updated_at')->get()
        );
    }

    public function store(Request $request)
    {
        $payload = $this->validatePayload($request, false);
        abort_unless($this->processAccessible($request, $payload['proceso_key']), 403);
        $video = $request->file('video');
        $uploadedPath = $payload['uploaded_path'] ?? null;
        unset($payload['uploaded_path']);
        if (! $uploadedPath) {
            $this->ensureLocalDirectory('capacitacion/videos');
        }
        $path = $uploadedPath ?: $video->store('capacitacion/videos', 'local');
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 422, 'El archivo de video no está disponible.');

        $record = CapacitacionVideo::create([
            ...$payload,
            'video_path' => $path,
            'video_name' => $payload['video_name'] ?? ($video?->getClientOriginalName() ?: basename($path)),
            'video_mime' => $video?->getMimeType() ?: $this->mimeFromName($payload['video_name'] ?? $path),
            'video_size' => $video?->getSize() ?: $disk->size($path),
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        return response()->json(['message' => 'Tutorial creado correctamente.', 'data' => $record->load('creador:id,nombres,apellidos')], 201);
    }

    public function update(Request $request, CapacitacionVideo $video)
    {
        $this->authorizeManage($request, $video);
        $payload = $this->validatePayload($request, true);
        abort_unless($this->processAccessible($request, $payload['proceso_key']), 403);
        $newFile = $request->file('video');
        $previousPath = $video->video_path;
        $replacementPath = null;

        if ($newFile instanceof UploadedFile) {
            $this->ensureLocalDirectory('capacitacion/videos');
            $newPath = $newFile->store('capacitacion/videos', 'local');
            $replacementPath = $newPath;
            $payload['video_path'] = $newPath;
            $payload['video_mime'] = $newFile->getMimeType() ?: $this->mimeFromName($newFile->getClientOriginalName());
            $payload['video_size'] = $newFile->getSize();
            $payload['video_name'] = $payload['video_name'] ?? $newFile->getClientOriginalName();
        }

        if (! empty($payload['uploaded_path'])) {
            $newPath = $payload['uploaded_path'];
            unset($payload['uploaded_path']);
            abort_unless(Storage::disk('local')->exists($newPath), 422, 'El archivo de video no está disponible.');
            $replacementPath = $newPath;
            $payload['video_path'] = $newPath;
            $payload['video_mime'] = $this->mimeFromName($payload['video_name'] ?? $newPath);
            $payload['video_size'] = Storage::disk('local')->size($newPath);
            $payload['video_name'] = $payload['video_name'] ?? basename($newPath);
        } else {
            unset($payload['uploaded_path']);
        }

        $video->update([...$payload, 'updated_by' => $request->user()->id]);

        if ($replacementPath && $previousPath && $previousPath !== $replacementPath) {
            Storage::disk('local')->delete($previousPath);
        }

        return response()->json(['message' => 'Tutorial actualizado correctamente.', 'data' => $video->refresh()->load('creador:id,nombres,apellidos')]);
    }

    public function destroy(Request $request, CapacitacionVideo $video)
    {
        $this->authorizeManage($request, $video, 'capacitacion.eliminar');
        $video->delete();

        return response()->json(['message' => 'Tutorial eliminado correctamente.']);
    }

    public function uploadChunk(Request $request)
    {
        $payload = $request->validate([
            'upload_id' => 'required|string|alpha_dash|max:80',
            'chunk_index' => 'required|integer|min:0|max:9999',
            'total_chunks' => 'required|integer|min:1|max:10000',
            'file_name' => 'required|string|max:180',
            'video_id' => 'nullable|integer|exists:capacitacion_videos,id',
            'chunk' => 'required|file|max:2048',
        ]);

        if (! empty($payload['video_id'])) {
            $this->authorizeManage($request, CapacitacionVideo::findOrFail($payload['video_id']));
        } else {
            abort_unless($request->user()->can('capacitacion.crear'), 403);
        }

        abort_unless($payload['chunk_index'] < $payload['total_chunks'], 422, 'Fragmento inválido.');

        $disk = Storage::disk('local');
        // cPanel, Windows y algunos discos locales no crean toda la ruta padre
        // cuando se recibe el primer fragmento. Garantizamos la ruta.
        $temporaryRoot = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'willatec-capacitacion';
        $temporaryDirectory = $temporaryRoot.DIRECTORY_SEPARATOR.$payload['upload_id'];
        if (! is_dir($temporaryDirectory) && ! mkdir($temporaryDirectory, 0775, true) && ! is_dir($temporaryDirectory)) {
            abort(500, 'No se pudo preparar la carga temporal del video.');
        }
        $chunkName = $payload['upload_id'].'-'.str_pad((string) $payload['chunk_index'], 6, '0', STR_PAD_LEFT).'.part';
        $chunkPath = $temporaryDirectory.DIRECTORY_SEPARATOR.$chunkName;
        $chunkFile = $request->file('chunk');
        abort_unless($chunkFile && $chunkFile->isValid(), 422, 'El fragmento recibido no es válido. Intenta subir el video nuevamente.');

        // Guardamos cada fragmento mediante el disco local de Laravel, igual
        // que el flujo anterior de carga de videos.
        try {
            $chunkFile->move($temporaryDirectory, $chunkName);
        } catch (\Throwable $exception) {
            abort(500, 'No se pudo guardar el fragmento temporal del video.');
        }
        abort_unless(is_file($chunkPath), 500, 'No se pudo guardar el fragmento temporal del video.');

        $missing = [];
        for ($index = 0; $index < $payload['total_chunks']; $index++) {
            $expected = $temporaryDirectory.DIRECTORY_SEPARATOR.$payload['upload_id'].'-'.str_pad((string) $index, 6, '0', STR_PAD_LEFT).'.part';
            if (! is_file($expected)) $missing[] = $index;
        }

        if ($missing !== []) {
            return response()->json(['complete' => false, 'received' => $payload['chunk_index'], 'missing' => $missing]);
        }

        $extension = strtolower(pathinfo($payload['file_name'], PATHINFO_EXTENSION)) === 'webm' ? 'webm' : 'mp4';
        $finalPath = 'capacitacion/videos/'.$payload['upload_id'].'.'.$extension;
        $this->ensureLocalDirectory('capacitacion/videos');
        $finalAbsolutePath = $disk->path($finalPath);
        $stagingAbsolutePath = $finalAbsolutePath.'.assembling';

        // La ultima peticion puede llegar repetida o en paralelo. Ensamblamos
        // en un archivo temporal y reintentamos la apertura para no dejar una
        // carga fallida por un bloqueo breve del sistema de archivos.
        $finalHandle = false;
        for ($attempt = 0; $attempt < 5 && ! is_resource($finalHandle); $attempt++) {
            $finalHandle = @fopen($stagingAbsolutePath, 'wb');
            if (! is_resource($finalHandle)) {
                usleep(100000);
            }
        }
        abort_unless(is_resource($finalHandle), 500, 'No se pudo preparar el video final. Verifica los permisos de almacenamiento.');
        for ($index = 0; $index < $payload['total_chunks']; $index++) {
            $partPath = $temporaryDirectory.DIRECTORY_SEPARATOR.$payload['upload_id'].'-'.str_pad((string) $index, 6, '0', STR_PAD_LEFT).'.part';
            $partHandle = @fopen($partPath, 'rb');
            if (! is_resource($partHandle)) {
                fclose($finalHandle);
                @unlink($stagingAbsolutePath);
                abort(500, 'No se pudo leer un fragmento de la carga. Intenta subir el video nuevamente.');
            }
            stream_copy_to_stream($partHandle, $finalHandle);
            fclose($partHandle);
        }
        fclose($finalHandle);

        $moved = false;
        for ($attempt = 0; $attempt < 5 && ! $moved; $attempt++) {
            $moved = @rename($stagingAbsolutePath, $finalAbsolutePath);
            if (! $moved) {
                // Windows puede impedir reemplazar un archivo abierto; el
                // borrado solo se intenta sobre el destino de esta carga.
                if (is_file($finalAbsolutePath)) {
                    @unlink($finalAbsolutePath);
                }
                usleep(100000);
            }
        }
        if (! $moved) {
            @unlink($stagingAbsolutePath);
        }
        abort_unless($moved, 500, 'No se pudo guardar el video final. Verifica los permisos de almacenamiento.');
        abort_unless($disk->exists($finalPath), 500, 'No se pudo guardar el video final.');
        for ($index = 0; $index < $payload['total_chunks']; $index++) {
            @unlink($temporaryDirectory.DIRECTORY_SEPARATOR.$payload['upload_id'].'-'.str_pad((string) $index, 6, '0', STR_PAD_LEFT).'.part');
        }
        @rmdir($temporaryDirectory);

        $size = $disk->size($finalPath);
        $maxBytes = max(1, (int) config('filesystems.capacitacion_max_video_mb', env('CAPACITACION_MAX_VIDEO_MB', 500))) * 1024 * 1024;
        abort_if($size > $maxBytes, 422, 'El video supera el límite configurado.');

        return response()->json([
            'complete' => true,
            'uploaded_path' => $finalPath,
            'video_size' => $size,
        ]);
    }

    private function ensureLocalDirectory(string $relativePath): void
    {
        $path = Storage::disk('local')->path($relativePath);

        if (is_dir($path)) {
            return;
        }

        if (! mkdir($path, 0775, true) && ! is_dir($path)) {
            abort(500, 'No se pudo preparar el almacenamiento de videos. Verifica los permisos de storage/app/private.');
        }
    }

    public function stream(Request $request, CapacitacionVideo $video): Response
    {
        abort_unless($this->processAccessible($request, $video->proceso_key), 404);
        abort_unless($video->activo || $this->isOwnerOrSuperadmin($request, $video), 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($video->video_path), 404);

        $path = $disk->path($video->video_path);
        $contentType = $this->mimeFromName($video->video_path);
        if ($request->boolean('full')) {
            return response()->file($path, [
                'Content-Type' => $contentType,
                'Content-Length' => (string) filesize($path),
                'Content-Disposition' => 'inline; filename="tutorial.'.($contentType === 'video/webm' ? 'webm' : 'mp4').'"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
                'Accept-Ranges' => 'bytes',
            ]);
        }

        $size = filesize($path);
        $start = 0;
        $end = $size - 1;
        $status = 200;
        $headers = [
            'Content-Type' => $contentType,
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store',
        ];

        if ($range = $request->header('Range')) {
            if (preg_match('/bytes=(\d*)-(\d*)/', $range, $matches)) {
                $start = $matches[1] === '' ? max(0, $size - (int) $matches[2]) : (int) $matches[1];
                $end = $matches[2] === '' ? $end : min($end, (int) $matches[2]);
                abort_if($start > $end || $start >= $size, 416);
                $status = 206;
                $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
            }
        }

        $length = $end - $start + 1;
        $headers['Content-Length'] = (string) $length;

        return response()->stream(function () use ($path, $start, $length): void {
            $handle = fopen($path, 'rb');
            fseek($handle, $start);
            $remaining = $length;
            while ($remaining > 0 && ! feof($handle)) {
                $chunk = fread($handle, min(1024 * 1024, $remaining));
                if ($chunk === false) break;
                echo $chunk;
                $remaining -= strlen($chunk);
                flush();
            }
            fclose($handle);
        }, $status, $headers);
    }

    private function validatePayload(Request $request, bool $update): array
    {
        $maxKb = max(1, (int) config('filesystems.capacitacion_max_video_mb', env('CAPACITACION_MAX_VIDEO_MB', 500))) * 1024;
        $payload = $request->validate([
            'titulo' => 'required|string|max:180',
            'descripcion' => 'required|string|max:2000',
            'modulo' => ['required', 'string', 'max:80', Rule::in(array_column(self::PROCESSES, 'modulo'))],
            'proceso_key' => ['required', Rule::in(array_column(self::PROCESSES, 'key'))],
            'activo' => 'required|boolean',
            'uploaded_path' => ['nullable', 'string', 'starts_with:capacitacion/videos/'],
            'video_name' => 'nullable|string|max:255',
            'video' => [Rule::requiredIf(fn (): bool => ! $update && ! $request->filled('uploaded_path')), 'nullable', 'file', 'mimetypes:video/webm,video/mp4,video/quicktime', "max:{$maxKb}"],
        ]);

        $process = collect(self::PROCESSES)->firstWhere('key', $payload['proceso_key']);
        abort_unless($process && $process['modulo'] === $payload['modulo'], 422, 'El módulo no corresponde al proceso seleccionado.');

        return $payload;
    }

    private function mimeFromName(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'webm' ? 'video/webm' : 'video/mp4';
    }

    private function processAccessible(Request $request, string $key): bool
    {
        if ($request->user()->hasRole('superadmin')) return true;

        $permission = match (true) {
            $key === 'clientes.consultar' => 'clientes',
            $key === 'cotizaciones.consultar' => 'cotizaciones',
            $key === 'productos.consultar' => 'productos',
            $key === 'licitaciones.consultar' => 'licitaciones',
            str_starts_with($key, 'inventario.entrada') => 'inventario.kardex_entrada',
            str_starts_with($key, 'inventario.salida') => 'inventario.kardex_salida',
            'capacitacion.consultar' => null,
            default => $key,
        };

        return $permission === null || $request->user()->can($permission);
    }

    private function authorizeManage(Request $request, CapacitacionVideo $video, string $permission = 'capacitacion.editar'): void
    {
        abort_unless($request->user()->can($permission) && $this->isOwnerOrSuperadmin($request, $video), 403);
    }

    private function isOwnerOrSuperadmin(Request $request, CapacitacionVideo $video): bool
    {
        return $request->user()->hasRole('superadmin') || (int) $video->created_by === (int) $request->user()->id;
    }
}
