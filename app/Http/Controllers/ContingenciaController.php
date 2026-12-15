<?php

namespace App\Http\Controllers;

use App\Models\CajaSesion;
use App\Models\Cliente;
use App\Models\Credito;
use App\Models\Cuota;
use App\Models\Producto;
use App\Models\ProductoMovimiento;
use App\Models\Sucursal;
use App\Models\Venta;
use App\Models\VentaItem;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ContingenciaController extends Controller
{
    private function autorizar(Request $request): void
    {
        $esperado = (string) env('CONTINGENCIA_TOKEN', 'lamarina-contingencia-2026');
        $recibido = (string) ($request->header('X-Contingencia-Token') ?: $request->query('token', ''));
        if ($esperado === '' || !hash_equals($esperado, $recibido)) {
            abort(401, 'Token de contingencia inválido.');
        }
    }

    /**
     * Descarga catálogo de productos (con stock de la sucursal) y clientes para buffer offline.
     */
    public function catalogo(Request $request)
    {
        $this->autorizar($request);

        $sucursalId = (int) $request->query('id_sucursal', 1);
        $sucursal = Sucursal::find($sucursalId) ?? Sucursal::first();
        if (!$sucursal) {
            return response()->json(['ok' => false, 'mensaje' => 'Sucursal no encontrada.'], 404);
        }

        $productos = DB::table('productos as p')
            ->leftJoin('productos_stock as ps', function ($join) use ($sucursal) {
                $join->on('ps.id_producto', '=', 'p.id')
                    ->where('ps.id_sucursal', '=', $sucursal->id);
            })
            ->whereNull('p.deleted_at')
            ->select([
                'p.id',
                'p.codigo',
                'p.codigo_barras',
                'p.nombre',
                'p.precio_venta',
                DB::raw('COALESCE(ps.stock, 0) as stock'),
            ])
            ->orderBy('p.nombre')
            ->get();

        $clientes = Cliente::query()
            ->select(['id', 'nombre', 'dni', 'cuit', 'direccion', 'telefono', 'condicion_iva'])
            ->orderBy('nombre')
            ->get();

        return response()->json([
            'ok' => true,
            'sincronizado_at' => now()->toDateTimeString(),
            'sucursal' => [
                'id' => $sucursal->id,
                'nombre' => $sucursal->nombre,
                'codigo' => $sucursal->codigo,
                'id_provincia' => $sucursal->id_provincia,
            ],
            'productos' => $productos,
            'clientes' => $clientes,
        ]);
    }

    /**
     * Recibe una venta emitida en modo offline (con o sin ticket Hasar) y la registra de forma idempotente.
     */
    public function sincronizarVenta(Request $request)
    {
        $this->autorizar($request);

        $data = $request->validate([
            'uuid_offline'      => 'required|string|max:80',
            'id_sucursal'       => 'required|integer|exists:sucursales,id',
            'id_cliente'        => 'nullable|integer|exists:clientes,id',
            'cliente_nombre'    => 'nullable|string|max:255',
            'cliente_documento' => 'nullable|string|max:50',
            'tipo_comprobante'  => 'nullable|string|max:40',
            'punto_venta'       => 'nullable|integer|min:0',
            'numero_factura'    => 'nullable|integer|min:0',
            'comprobante'       => 'nullable|string|max:60',
            'fecha'             => 'nullable|date',
            'total'             => 'required|numeric|min:0.01',
            'items'             => 'required|array|min:1',
            'items.*.id_producto'     => 'nullable|integer',
            'items.*.codigo'          => 'nullable|string|max:80',
            'items.*.descripcion'     => 'required|string|max:255',
            'items.*.cantidad'        => 'required|numeric|min:0.01',
            'items.*.precio_unitario' => 'required|numeric|min:0',
            'pagos'             => 'required|array|min:1',
            'pagos.*.medio_pago' => 'required|string|max:50',
            'pagos.*.monto'      => 'required|numeric|min:0.01',
            'pagos.*.cuotas'     => 'nullable|integer|min:1|max:36',
        ]);

        // Idempotencia por uuid_offline
        $existente = Venta::where('datos_fiscales->uuid_offline', $data['uuid_offline'])->first();
        if ($existente) {
            return response()->json([
                'ok'          => true,
                'ya_existia'  => true,
                'venta_id'    => $existente->id,
                'comprobante' => $existente->comprobante,
            ]);
        }

        $resultado = DB::transaction(function () use ($data) {
            $sucursalId = (int) $data['id_sucursal'];
            $cajaActiva = CajaSesion::activaParaSucursal($sucursalId);
            $fechaVenta = !empty($data['fecha']) ? Carbon::parse($data['fecha']) : now();

            $pv = (int) ($data['punto_venta'] ?? 0);
            $nro = (int) ($data['numero_factura'] ?? 0);
            $comprobante = $data['comprobante'] ?: ($pv > 0 && $nro > 0 ? sprintf('%05d-%08d', $pv, $nro) : ('OFF-' . substr($data['uuid_offline'], 0, 8)));

            $medioPrincipal = $data['pagos'][0]['medio_pago'] ?? 'efectivo';
            if (count($data['pagos']) > 1) {
                $medioPrincipal = 'mixto';
            }

            $venta = Venta::create([
                'id_sucursal'       => $sucursalId,
                'id_caja_sesion'    => $cajaActiva?->id,
                'id_cliente'        => $data['id_cliente'] ?? null,
                'cliente_nombre'    => $data['cliente_nombre'] ?: 'CONSUMIDOR FINAL',
                'cliente_documento' => $data['cliente_documento'] ?? null,
                'tipo_comprobante'  => $data['tipo_comprobante'] ?: 'FACTURA_B',
                'tipo_emision'      => $nro > 0 ? 'fiscal_hasar' : 'contingencia_offline',
                'punto_venta'       => $pv ?: null,
                'numero_factura'    => $nro ?: null,
                'comprobante'       => $comprobante,
                'fecha'             => $fechaVenta,
                'subtotal'          => (float) $data['total'],
                'descuento'         => 0,
                'total'             => (float) $data['total'],
                'medio_pago'        => $medioPrincipal,
                'pagos'             => $data['pagos'],
                'estado'            => 'completada',
                'datos_fiscales'    => [
                    'uuid_offline'   => $data['uuid_offline'],
                    'origen'         => 'contingencia_local',
                    'sincronizado_at' => now()->toDateTimeString(),
                ],
            ]);

            foreach ($data['items'] as $it) {
                $cant = (float) $it['cantidad'];
                $precio = (float) $it['precio_unitario'];
                $prodId = !empty($it['id_producto']) ? (int) $it['id_producto'] : null;

                VentaItem::create([
                    'id_venta'        => $venta->id,
                    'id_producto'     => $prodId,
                    'codigo'          => $it['codigo'] ?? null,
                    'descripcion'     => $it['descripcion'],
                    'cantidad'        => $cant,
                    'precio_unitario' => $precio,
                    'subtotal'        => round($cant * $precio, 2),
                ]);

                if ($prodId) {
                    $stockRow = DB::table('productos_stock')
                        ->where('id_producto', $prodId)
                        ->where('id_sucursal', $sucursalId)
                        ->first();
                    if ($stockRow) {
                        DB::table('productos_stock')
                            ->where('id', $stockRow->id)
                            ->decrement('stock', $cant);
                    }
                    ProductoMovimiento::create([
                        'id_producto'     => $prodId,
                        'id_sucursal'     => $sucursalId,
                        'tipo'            => 'salida',
                        'cantidad'        => $cant,
                        'motivo'          => 'Venta Contingencia Offline #' . $comprobante,
                        'comprobante'     => $comprobante,
                        'referencia_type' => Venta::class,
                        'referencia_id'   => $venta->id,
                    ]);
                }
            }

            // Si tiene pago en crédito personal, generar el crédito y sus cuotas
            $creditoId = null;
            foreach ($data['pagos'] as $p) {
                if (($p['medio_pago'] ?? '') === 'credito_personal' && !empty($data['id_cliente'])) {
                    $montoCred = (float) $p['monto'];
                    $cantCuotas = max(1, (int) ($p['cuotas'] ?? 1));
                    $valorCuota = round($montoCred / $cantCuotas, 2);

                    $credito = Credito::create([
                        'id_cliente'   => (int) $data['id_cliente'],
                        'id_sucursal'  => $sucursalId,
                        'id_venta'     => $venta->id,
                        'monto_total'  => $montoCred,
                        'cuotas_total' => $cantCuotas,
                        'estado'       => 'activo',
                        'fecha_alta'   => $fechaVenta->toDateString(),
                    ]);
                    $creditoId = $credito->id;
                    $venta->update(['id_credito' => $creditoId]);

                    for ($i = 1; $i <= $cantCuotas; $i++) {
                        Cuota::create([
                            'id_credito'        => $credito->id,
                            'numero_cuota'      => $i,
                            'monto'             => $valorCuota,
                            'fecha_vencimiento' => $fechaVenta->copy()->addMonths($i)->toDateString(),
                            'estado'            => 'pendiente',
                        ]);
                    }
                    break;
                }
            }

            return [
                'venta_id'    => $venta->id,
                'comprobante' => $venta->comprobante,
                'credito_id'  => $creditoId,
            ];
        });

        return response()->json(array_merge(['ok' => true, 'ya_existia' => false], $resultado));
    }
}
