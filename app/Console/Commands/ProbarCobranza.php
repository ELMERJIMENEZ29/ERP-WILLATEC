<?php

namespace App\Console\Commands;

use App\Models\CuentaPorCobrar;
use App\Services\ComunicacionesCobranzaService;
use Illuminate\Support\Facades\File;
use Illuminate\Console\Command;


class ProbarCobranza extends Command
{
    protected $signature = 'cobranza:probar
        {--html : Guardar una vista previa privada sin enviar}
        {--tipo=todos : vencimiento, mora, agradecimiento o todos}
        {--today= : Fecha simulada YYYY-MM-DD en Lima}
        {--cuenta= : ID obligatorio de la cuenta por cobrar del ERP}
        {--dry-run : Simular sin enviar (predeterminado)}
        {--enviar : Enviar solo al buzón de prueba}';

    protected $description = 'Prueba local de cobranza sin registrar comunicaciones ni cambiar saldos';

    public function handle(ComunicacionesCobranzaService $servicio): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('Comando exclusivo para desarrollo y pruebas.');
            return self::FAILURE;
        }
        $enviar = $this->option('enviar');
        if ($enviar && ($this->option('dry-run') || $this->option('html'))) {
            $this->error('Elige solo --dry-run o --enviar.');
            return self::FAILURE;
        }
        $id = (string) $this->option('cuenta');
        if (! ctype_digit($id) || (int) $id < 1) {
            $this->error('Indica una cuenta real con --cuenta=ID. Consulta el número de Detalle CxC en Ventas.');
            return self::FAILURE;
        }
        $para = trim((string) config('contabilidad.cobranza_prueba'));
        if ($enviar && ! filter_var($para, FILTER_VALIDATE_EMAIL)) {
            $this->error('Configura un único buzón interno en COBRANZA_CORREO_PRUEBA.');
            return self::FAILURE;
        }
        $fecha = $this->option('today') ?? now('America/Lima')->toDateString();
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $fecha, $partes) || ! checkdate($partes[2], $partes[3], $partes[1])) {
            $this->error('Fecha inválida. Usa YYYY-MM-DD.');
            return self::FAILURE;
        }
        $hoy = \Illuminate\Support\Carbon::parse($fecha, 'America/Lima')->startOfDay();
        $tipo = $this->option('tipo');
        if ($tipo !== 'todos' && ! in_array($tipo, ['vencimiento', 'mora', 'agradecimiento'], true)) {
            $this->error('Usa vencimiento, mora, agradecimiento o todos.');
            return self::FAILURE;
        }
        $this->line(($enviar ? 'PRUEBA' : 'DRY RUN') . ' | ' . $fecha . ' | Para: ' . ($para ?: 'sin definir') . ' | Transporte: ' . config('mail.mailers.cobranza.transport'));
        $cuenta = CuentaPorCobrar::find($id);
        if (! $cuenta) {
            $this->error('Cuenta por cobrar no encontrada.');
            return self::FAILURE;
        }
        $resultado = $servicio->evaluar($cuenta, $cuenta->estado === CuentaPorCobrar::ESTADO_COBRADA, $hoy);
        if (! $resultado || ($tipo !== 'todos' && $tipo !== $resultado['tipo'])) {
            $this->warn('Cuenta omitida. Revisa comprobante, activación, correo, entidad estatal, saldo, tipo y vencimiento.');
            return self::FAILURE;
        }
        $datos = $servicio->datosCorreo($cuenta, $resultado['tipo'], $resultado['dias']);
        $this->line('Remitente: ' . config('mail.mailers.cobranza.from.address'));
        if (! $servicio->configuracionLista()) {
            $this->warn('Configura COBRANZA_MAIL_USERNAME, COBRANZA_MAIL_PASSWORD y COBRANZA_MAIL_FROM_ADDRESS. Revisa el servidor SMTP.');
            if ($enviar) {
                return self::FAILURE;
            }
        }
        $asunto = '[PRUEBA] ' . $servicio->asunto($datos['tipo'], $datos['numero']);
        $this->line($datos['tipo'] . ' | ' . $asunto . ' | Vencimiento: ' . $datos['vencimiento'] . ' | Saldo: ' . $datos['moneda'] . ' ' . $datos['saldo']);
        if (! $enviar) {
            $html = view('emails.cobranza.mensaje', $datos)->render();
            if ($this->option('html')) {
                $directorio = storage_path('app/private/previas-cobranza');
                File::ensureDirectoryExists($directorio, 0700);
                $archivo = $directorio . '/' . $cuenta->id . '-' . $datos['tipo'] . '.html';
                if (File::put($archivo, $html) === false) {
                    $this->error('No se pudo guardar la vista previa.');
                    return self::FAILURE;
                }
                $this->line($archivo);
            }
            $this->info('Simulación completada sin envíos.');
            return self::SUCCESS;
        }
        try {
            $servicio->enviarCorreo($datos, $para, $asunto);
            $this->info('Aceptado por SMTP: ' . $datos['tipo']);
        } catch (\Throwable $error) {
            $this->error('Error de envío en ' . $datos['tipo'] . ' (' . class_basename($error) . '). Revisa la configuración SMTP.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
