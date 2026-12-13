<?php

namespace App\Console\Commands;

use App\Models\CajaSesion;
use App\Models\Credito;
use App\Models\PuntoVenta;
use App\Models\Sucursal;
use App\Models\Venta;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CorregirContingenciaSanMartinCommand extends Command
{
    protected $signature = 'app:corregir-contingencia-san-martin
                            {--pv=7 : Número de punto de venta destino}
                            {--desde-numero=103064 : Primer número de factura a asignar}
                            {--fecha= : Fecha destino YYYY-MM-DD (por defecto hoy)}
                            {--pv-origen=10 : Filtrar ventas de contingencia cargadas con este punto de venta}
                            {--caja-id= : ID específico de sesión de caja a asignar (por defecto busca la caja abierta de hoy)}
                            {--sin-caja : No asociar las ventas a la sesión de caja abierta de hoy}
                            {--dry-run : Simular sin guardar cambios en la base de datos}';

    protected $description = 'Mueve las ventas de contingencia pendientes de Hasar a la fecha de hoy, actualiza punto de venta, numeración y caja abierta';

    public function handle(): int
    {
        $pvDestino = max(1, (int) $this->option('pv'));
        $desdeNumero = max(1, (int) $this->option('desde-numero'));
        $fechaDestino = $this->option('fecha') ?: now()->format('Y-m-d');
        $pvOrigen = (int) $this->option('pv-origen');
        $dryRun = (bool) $this->option('dry-run');

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaDestino)) {
            $this->error("La fecha '{$fechaDestino}' no tiene formato YYYY-MM-DD.");
            return 1;
        }

        $sucursal = Sucursal::where('codigo_sucursal', 'US')->first()
            ?? Sucursal::where('nombre', 'LIKE', '%San Mart%')->first();

        if (!$sucursal) {
            $this->error('No se encontró la sucursal Ushuaia - San Martín (US).');
            return 1;
        }

        $pvModel = PuntoVenta::where('id_sucursal', $sucursal->id)
            ->where('numero', $pvDestino)
            ->first()
            ?? PuntoVenta::where('id_sucursal', $sucursal->id)
                ->where('tipo_emision', 'fiscal_hasar')
                ->orderBy('id')
                ->first();

        $cajaId = null;
        if (!$this->option('sin-caja')) {
            if ($this->option('caja-id')) {
                $cajaId = (int) $this->option('caja-id');
            } else {
                $cajaAbierta = CajaSesion::where('id_sucursal', $sucursal->id)
                    ->where('estado', 'abierta')
                    ->orderByDesc('id')
                    ->first();

                if ($cajaAbierta && $cajaAbierta->fecha_apertura && $cajaAbierta->fecha_apertura->format('Y-m-d') === $fechaDestino) {
                    $cajaId = $cajaAbierta->id;
                }
            }
        }

        $ventas = Venta::where('id_sucursal', $sucursal->id)
            ->where('tipo_emision', 'fiscal_hasar')
            ->where('punto_venta', $pvOrigen)
            ->where('datos_fiscales->pendiente_hasar', true)
            ->where('datos_fiscales->origen_contingencia_mdb', true)
            ->orderBy('id')
            ->get();

        if ($ventas->isEmpty()) {
            $this->warn("No se encontraron ventas de contingencia pendientes de Hasar con PV {$pvOrigen} en {$sucursal->nombre}.");
            return 0;
        }

        $this->info('=====================================================================');
        $this->info('  CORRECCIÓN DE CONTINGENCIA — USHUAIA SAN MARTÍN (US)');
        $this->info("  Sucursal      : #{$sucursal->id} {$sucursal->nombre}");
        $this->info("  PV Destino    : {$pvDestino}" . ($pvModel ? " (#{$pvModel->id} {$pvModel->nombre})" : ''));
        $this->info("  Desde Nro     : {$desdeNumero}");
        $this->info("  Fecha Destino : {$fechaDestino}");
        $this->info('  Caja Hoy      : ' . ($cajaId ? "#{$cajaId}" : 'Sin caja abierta coincidente'));
        $this->info('  Modo          : ' . ($dryRun ? 'SIMULACIÓN (--dry-run)' : 'EJECUCIÓN REAL'));
        $this->info('=====================================================================');

        $filas = [];

        $aplicar = function () use ($ventas, $pvDestino, $pvModel, $desdeNumero, $fechaDestino, $cajaId, &$filas) {
            $nroActual = $desdeNumero;

            foreach ($ventas as $venta) {
                $comprobanteAnterior = $venta->comprobante;
                $fechaAnterior = (string) $venta->fecha;
                $hora = strlen($fechaAnterior) >= 19 ? substr($fechaAnterior, 11, 8) : now()->format('H:i:s');
                $nuevaFecha = "{$fechaDestino} {$hora}";
                $nuevoComprobante = sprintf('%05d-%08d', $pvDestino, $nroActual);

                $datosFiscales = is_array($venta->datos_fiscales) ? $venta->datos_fiscales : [];
                $datosFiscales['comprobante_provisorio'] = $nuevoComprobante;
                $datosFiscales['pendiente_hasar'] = true;
                if ($pvModel && !empty($pvModel->configuracion['hasar_ip'])) {
                    $datosFiscales['hasar_ip'] = $pvModel->configuracion['hasar_ip'];
                }

                $venta->update([
                    'id_punto_venta' => $pvModel?->id ?? $venta->id_punto_venta,
                    'id_caja_sesion' => $cajaId ?? $venta->id_caja_sesion,
                    'punto_venta'    => $pvDestino,
                    'numero_factura' => $nroActual,
                    'comprobante'    => $nuevoComprobante,
                    'fecha'          => $nuevaFecha,
                    'datos_fiscales' => $datosFiscales,
                ]);

                if ($venta->id_credito) {
                    Credito::where('id', $venta->id_credito)->update([
                        'fecha_credito' => $fechaDestino,
                    ]);
                }

                $filas[] = [
                    $venta->id,
                    $venta->id_operacion,
                    $comprobanteAnterior,
                    $nuevoComprobante,
                    $nuevaFecha,
                    $cajaId ?? 'sin cambio',
                ];

                $nroActual++;
            }
        };

        if ($dryRun) {
            DB::beginTransaction();
            try {
                $aplicar();
                DB::rollBack();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }
        } else {
            DB::transaction($aplicar);
        }

        $this->table(
            ['ID', 'Op. MDB', 'Comprobante Anterior', 'Comprobante Nuevo', 'Nueva Fecha', 'Caja ID'],
            $filas
        );

        if ($dryRun) {
            $this->warn('Simulación completada. Ejecutá sin --dry-run para aplicar los cambios.');
        } else {
            $this->info('Corrección aplicada correctamente. Ya podés emitirlas en la Hasar.');
        }

        return 0;
    }
}
