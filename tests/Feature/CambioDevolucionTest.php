<?php

namespace Tests\Feature;

use App\Models\CajaMovimiento;
use App\Models\CajaSesion;
use App\Models\Producto;
use App\Models\ProductoMovimiento;
use App\Models\ProductoStock;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use Database\Seeders\UsuariosSucursalesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CambioDevolucionTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Sucursal $sucursal;
    protected CajaSesion $caja;
    protected Producto $productoDevuelto;
    protected Producto $productoSinStock;
    protected Producto $productoConStock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(UsuariosSucursalesSeeder::class);

        $this->user = User::where('is_admin', true)->first() ?? User::factory()->create(['is_admin' => true]);

        $this->sucursal = Sucursal::first() ?: Sucursal::create([
            'nombre' => 'Trelew - Centro',
            'direccion' => 'Rivadavia 249',
            'id_provincia' => 1,
        ]);

        $this->caja = CajaSesion::create([
            'id_sucursal' => $this->sucursal->id,
            'id_usuario_apertura' => $this->user->id,
            'fecha_apertura' => now(),
            'monto_inicial_efectivo' => 10000,
            'estado' => 'abierta',
        ]);

        $this->productoDevuelto = Producto::create([
            'codigo' => 'CAM-DEV-' . uniqid(),
            'codigo_barra' => '7791000000001',
            'descripcion' => 'Remera Blanca Talle M',
            'precio_costo' => 8000,
            'precio_venta' => 15000,
            'controla_stock' => true,
            'activo' => true,
        ]);

        $this->productoConStock = Producto::create([
            'codigo' => 'CAM-STK-' . uniqid(),
            'codigo_barra' => '7791000000002',
            'descripcion' => 'Campera Negra Talle L',
            'precio_costo' => 14000,
            'precio_venta' => 25000,
            'controla_stock' => true,
            'activo' => true,
        ]);

        $this->productoSinStock = Producto::create([
            'codigo' => 'CAM-ZERO-' . uniqid(),
            'codigo_barra' => '7791000000003',
            'descripcion' => 'Jean Azul Talle 40 (Sin Stock)',
            'precio_costo' => 12000,
            'precio_venta' => 22000,
            'controla_stock' => true,
            'activo' => true,
        ]);

        ProductoStock::updateOrCreate(
            ['producto_id' => $this->productoDevuelto->id, 'sucursal_id' => $this->sucursal->id],
            ['stock' => 2, 'precio_venta' => 15000]
        );
        ProductoStock::updateOrCreate(
            ['producto_id' => $this->productoConStock->id, 'sucursal_id' => $this->sucursal->id],
            ['stock' => 3, 'precio_venta' => 25000]
        );
        ProductoStock::updateOrCreate(
            ['producto_id' => $this->productoSinStock->id, 'sucursal_id' => $this->sucursal->id],
            ['stock' => 0, 'precio_venta' => 22000]
        );
    }

    public function test_cambio_directo_sin_cliente_factura_diferencia_como_consumidor_final(): void
    {
        $payload = [
            'id_sucursal' => $this->sucursal->id,
            'id_cliente' => null,
            'cliente_nombre' => 'CONSUMIDOR FINAL',
            'cliente_documento' => null,
            'tipo_factura' => 'FACTURA_B',
            'medio_pago' => 'efectivo',
            'observaciones' => 'Cambio de prenda sin cliente',
            'items_devuelve' => [
                [
                    'id_producto' => $this->productoDevuelto->id,
                    'codigo_producto' => $this->productoDevuelto->codigo,
                    'descripcion' => $this->productoDevuelto->descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => 15000,
                ],
            ],
            'items_lleva' => [
                [
                    'id_producto' => $this->productoConStock->id,
                    'codigo_producto' => $this->productoConStock->codigo,
                    'descripcion' => $this->productoConStock->descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => 25000,
                ],
            ],
        ];

        $response = $this->actingAs($this->user)
            ->postJson(route('ventas.cambio-directo'), $payload);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'es_cambio_directo' => true,
            'tipo_comprobante' => 'FACTURA_B',
            'diferencia' => 10000,
            'total' => 10000,
        ]);

        $venta = Venta::findOrFail($response->json('venta_id'));
        $this->assertNull($venta->id_cliente);
        $this->assertTrue($venta->es_consumidor_final);
        $this->assertEquals('CONSUMIDOR FINAL', $venta->cliente_nombre);
        $this->assertEquals('FACTURA_B', $venta->tipo_comprobante);
        $this->assertEquals('efectivo', $venta->medio_pago);
        $this->assertEquals(25000.0, (float) $venta->subtotal);
        $this->assertEquals(15000.0, (float) $venta->descuento);
        $this->assertEquals(10000.0, (float) $venta->total);

        // Stock: devuelto pasa de 2 -> 3, llevado pasa de 3 -> 2
        $this->assertEquals(3.0, (float) ProductoStock::where('producto_id', $this->productoDevuelto->id)->where('sucursal_id', $this->sucursal->id)->value('stock'));
        $this->assertEquals(2.0, (float) ProductoStock::where('producto_id', $this->productoConStock->id)->where('sucursal_id', $this->sucursal->id)->value('stock'));

        // La diferencia en efectivo impacta en los totales de Caja
        $totalesCaja = $this->caja->fresh()->calcularTotales();
        $this->assertEquals(10000.0, (float) $totalesCaja['efectivo']['total']);
    }

    public function test_cambio_directo_con_producto_sin_stock_via_recuento_rapido_deja_stock_en_cero(): void
    {
        // 1. Sin recuento previo, el cambio debe rechazar devolviendo metadata producto_sin_stock para abrir modalRecuento
        $payload = [
            'id_sucursal' => $this->sucursal->id,
            'id_cliente' => null,
            'cliente_nombre' => 'CONSUMIDOR FINAL',
            'tipo_factura' => 'FACTURA_B',
            'medio_pago' => 'tarjeta_debito',
            'numero_cupon' => 'CUP-9988',
            'items_devuelve' => [
                [
                    'id_producto' => $this->productoDevuelto->id,
                    'codigo_producto' => $this->productoDevuelto->codigo,
                    'descripcion' => $this->productoDevuelto->descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => 15000,
                ],
            ],
            'items_lleva' => [
                [
                    'id_producto' => $this->productoSinStock->id,
                    'codigo_producto' => $this->productoSinStock->codigo,
                    'descripcion' => $this->productoSinStock->descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => 22000,
                ],
            ],
        ];

        $respFalla = $this->actingAs($this->user)
            ->postJson(route('ventas.cambio-directo'), $payload);
        $respFalla->assertStatus(422);
        $respFalla->assertJsonPath('producto_sin_stock.id', $this->productoSinStock->id);
        $respFalla->assertJsonPath('producto_sin_stock.faltante', 1);

        // 2. El operador registra el recuento físico (+1) igual que al vender
        $respRecuento = $this->actingAs($this->user)
            ->postJson(route('ventas.ajuste-recuento-rapido'), [
                'id_producto' => $this->productoSinStock->id,
                'id_sucursal' => $this->sucursal->id,
                'cantidad' => 1,
                'motivo' => 'Recuento físico previo a cambio de mercadería en mostrador',
            ]);
        $respRecuento->assertStatus(200);
        $respRecuento->assertJson(['success' => true, 'nuevo_stock' => 1]);

        // 3. Ahora confirma el cambio como Consumidor Final pagando diferencia ($7.000) con tarjeta débito
        $respOk = $this->actingAs($this->user)
            ->postJson(route('ventas.cambio-directo'), $payload);
        $respOk->assertStatus(200);
        $respOk->assertJson([
            'success' => true,
            'diferencia' => 7000,
            'total' => 7000,
        ]);

        // Stock final del producto llevado: 0 + 1 (recuento) - 1 (cambio) = 0 (nunca negativo)
        $stockFinal = ProductoStock::where('producto_id', $this->productoSinStock->id)
            ->where('sucursal_id', $this->sucursal->id)
            ->value('stock');
        $this->assertEquals(0.0, (float) $stockFinal);

        // Deben existir ambos movimientos: correccion (+1) y venta (-1)
        $this->assertDatabaseHas('productos_movimientos', [
            'producto_id' => $this->productoSinStock->id,
            'sucursal_id' => $this->sucursal->id,
            'tipo' => 'correccion',
            'cantidad' => 1,
        ]);
        $this->assertDatabaseHas('productos_movimientos', [
            'producto_id' => $this->productoSinStock->id,
            'sucursal_id' => $this->sucursal->id,
            'tipo' => 'venta',
            'cantidad' => -1,
        ]);
    }

    public function test_cambio_directo_con_reajuste_stock_faltante_en_el_momento(): void
    {
        $payload = [
            'id_sucursal' => $this->sucursal->id,
            'id_cliente' => null,
            'tipo_factura' => 'FACTURA_B',
            'medio_pago' => 'efectivo',
            'reajustar_stock_faltante' => true,
            'items_devuelve' => [
                [
                    'id_producto' => $this->productoDevuelto->id,
                    'codigo_producto' => $this->productoDevuelto->codigo,
                    'descripcion' => $this->productoDevuelto->descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => 15000,
                ],
            ],
            'items_lleva' => [
                [
                    'id_producto' => $this->productoSinStock->id,
                    'codigo_producto' => $this->productoSinStock->codigo,
                    'descripcion' => $this->productoSinStock->descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => 22000,
                ],
            ],
        ];

        $response = $this->actingAs($this->user)
            ->postJson(route('ventas.cambio-directo'), $payload);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'diferencia' => 7000,
            'total' => 7000,
        ]);

        // Stock final queda en 0, con auditoría completa (correccion +1 y venta -1)
        $stockFinal = ProductoStock::where('producto_id', $this->productoSinStock->id)
            ->where('sucursal_id', $this->sucursal->id)
            ->value('stock');
        $this->assertEquals(0.0, (float) $stockFinal);

        $movs = ProductoMovimiento::where('producto_id', $this->productoSinStock->id)
            ->where('sucursal_id', $this->sucursal->id)
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $movs);
        $this->assertEquals('correccion', $movs[0]->tipo);
        $this->assertEquals(1.0, (float) $movs[0]->cantidad);
        $this->assertEquals('venta', $movs[1]->tipo);
        $this->assertEquals(-1.0, (float) $movs[1]->cantidad);
    }

    public function test_cambio_directo_sin_cliente_con_diferencia_a_favor_emite_nc_y_egreso_efectivo(): void
    {
        $payload = [
            'id_sucursal' => $this->sucursal->id,
            'id_cliente' => null,
            'items_devuelve' => [
                [
                    'id_producto' => $this->productoConStock->id,
                    'codigo_producto' => $this->productoConStock->codigo,
                    'descripcion' => $this->productoConStock->descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => 25000,
                ],
            ],
            'items_lleva' => [
                [
                    'id_producto' => $this->productoDevuelto->id,
                    'codigo_producto' => $this->productoDevuelto->codigo,
                    'descripcion' => $this->productoDevuelto->descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => 15000,
                ],
            ],
        ];

        $response = $this->actingAs($this->user)
            ->postJson(route('ventas.cambio-directo'), $payload);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'tipo_comprobante' => 'NOTA_CREDITO_B',
            'es_nota_credito' => true,
            'diferencia' => -10000,
            'total' => 10000,
        ]);

        $this->assertDatabaseHas((new CajaMovimiento())->getTable(), [
            'id_caja_sesion' => $this->caja->id,
            'tipo' => 'retiro',
            'monto' => 10000,
        ]);
    }

    public function test_cambio_directo_sin_cliente_sin_diferencia_genera_comprobante_interno(): void
    {
        $payload = [
            'id_sucursal' => $this->sucursal->id,
            'id_cliente' => null,
            'items_devuelve' => [
                [
                    'id_producto' => $this->productoDevuelto->id,
                    'codigo_producto' => $this->productoDevuelto->codigo,
                    'descripcion' => $this->productoDevuelto->descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => 15000,
                ],
            ],
            'items_lleva' => [
                [
                    'id_producto' => $this->productoConStock->id,
                    'codigo_producto' => $this->productoConStock->codigo,
                    'descripcion' => $this->productoConStock->descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => 15000,
                ],
            ],
        ];

        $response = $this->actingAs($this->user)
            ->postJson(route('ventas.cambio-directo'), $payload);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'diferencia' => 0,
            'total' => 0,
            'tipo_comprobante_nombre' => 'Comprobante de Cambio',
        ]);
        $this->assertStringStartsWith('CAM-', $response->json('comprobante'));
    }

    public function test_imprimir_cambio_directo_consumidor_final_y_show_devolucion_sin_cliente(): void
    {
        $resp = $this->actingAs($this->user)->postJson(route('ventas.cambio-directo'), [
            'id_sucursal' => $this->sucursal->id,
            'id_cliente' => null,
            'medio_pago' => 'efectivo',
            'items_devuelve' => [[
                'id_producto' => $this->productoDevuelto->id,
                'codigo_producto' => $this->productoDevuelto->codigo,
                'descripcion' => $this->productoDevuelto->descripcion,
                'cantidad' => 1,
                'precio_unitario' => 15000,
            ]],
            'items_lleva' => [[
                'id_producto' => $this->productoConStock->id,
                'codigo_producto' => $this->productoConStock->codigo,
                'descripcion' => $this->productoConStock->descripcion,
                'cantidad' => 1,
                'precio_unitario' => 25000,
            ]],
        ]);
        $resp->assertStatus(200);
        $ventaId = $resp->json('venta_id');

        $printResp = $this->actingAs($this->user)->get(route('ventas.imprimir', ['venta' => $ventaId, 'formato' => 'a5']));
        $printResp->assertStatus(200);
        $printResp->assertSee('CONSUMIDOR FINAL');
        $printResp->assertSee('Mercadería devuelta (Cambio):');

        $showResp = $this->actingAs($this->user)->get(route('ventas.show', $ventaId));
        $showResp->assertStatus(200);
        $showResp->assertSee("devDestino: 'efectivo'", false);
    }

    public function test_cambio_directo_sin_cliente_rechaza_credito_personal(): void
    {
        $payload = [
            'id_sucursal' => $this->sucursal->id,
            'id_cliente' => null,
            'medio_pago' => 'credito_personal',
            'items_devuelve' => [
                [
                    'id_producto' => $this->productoDevuelto->id,
                    'descripcion' => $this->productoDevuelto->descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => 15000,
                ],
            ],
            'items_lleva' => [
                [
                    'id_producto' => $this->productoConStock->id,
                    'descripcion' => $this->productoConStock->descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => 25000,
                ],
            ],
        ];

        $response = $this->actingAs($this->user)
            ->postJson(route('ventas.cambio-directo'), $payload);

        $response->assertStatus(422);
        $this->assertStringContainsString('cliente registrado', $response->json('error'));
    }

    public function test_pos_muestra_consumidor_final_y_recuento_en_cambio_directo(): void
    {
        $response = $this->actingAs($this->user)->get(route('ventas.create'));
        $response->assertStatus(200);
        $response->assertSee('Factura B — CONSUMIDOR FINAL', false);
        $response->assertSee('mediosPagoCambioDisponibles', false);
        $response->assertSee("abrirModalRecuento(prod, cantFinal, faltante, 'cambio_lleva')", false);
        $response->assertSee('validarItemCambioLleva', false);
    }
}
