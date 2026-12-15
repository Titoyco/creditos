package main

import (
	"bytes"
	_ "embed"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"sync"
	"time"
)

//go:embed ui/contingencia.html
var contingenciaHTML []byte

const (
	contingenciaNubeURLDefault = "https://app.tiendaslamarina.com.ar"
	contingenciaTokenDefault   = "lamarina-contingencia-2026"
	contingenciaSucursalDef    = 1 // Ushuaia - San Martín
)

type ContingenciaProducto struct {
	ID           int     `json:"id"`
	Codigo       string  `json:"codigo"`
	CodigoBarras string  `json:"codigo_barras"`
	Nombre       string  `json:"nombre"`
	PrecioVenta  float64 `json:"precio_venta"`
	Stock        float64 `json:"stock"`
}

type ContingenciaCliente struct {
	ID           int    `json:"id"`
	Nombre       string `json:"nombre"`
	DNI          string `json:"dni"`
	CUIT         string `json:"cuit"`
	Direccion    string `json:"direccion"`
	Telefono     string `json:"telefono"`
	CondicionIVA string `json:"condicion_iva"`
}

type ContingenciaCatalogo struct {
	SincronizadoAt string                 `json:"sincronizado_at"`
	SucursalID     int                    `json:"sucursal_id"`
	SucursalNombre string                 `json:"sucursal_nombre"`
	Productos      []ContingenciaProducto `json:"productos"`
	Clientes       []ContingenciaCliente  `json:"clientes"`
}

type ContingenciaItem struct {
	IDProducto     int     `json:"id_producto"`
	Codigo         string  `json:"codigo"`
	Descripcion    string  `json:"descripcion"`
	Cantidad       float64 `json:"cantidad"`
	PrecioUnitario float64 `json:"precio_unitario"`
}

type ContingenciaPago struct {
	MedioPago string  `json:"medio_pago"`
	Monto     float64 `json:"monto"`
	Cuotas    int     `json:"cuotas,omitempty"`
}

type ContingenciaVenta struct {
	UUIDOffline      string             `json:"uuid_offline"`
	IDSucursal       int                `json:"id_sucursal"`
	IDCliente        int                `json:"id_cliente,omitempty"`
	ClienteNombre    string             `json:"cliente_nombre"`
	ClienteDocumento string             `json:"cliente_documento"`
	TipoComprobante  string             `json:"tipo_comprobante"`
	PuntoVenta       int                `json:"punto_venta"`
	NumeroFactura    int                `json:"numero_factura"`
	Comprobante      string             `json:"comprobante"`
	Fecha            string             `json:"fecha"`
	Total            float64            `json:"total"`
	Items            []ContingenciaItem `json:"items"`
	Pagos            []ContingenciaPago `json:"pagos"`
	EstadoSync       string             `json:"estado_sync"` // "pendiente" | "sincronizada"
	ErrorSync        string             `json:"error_sync,omitempty"`
	VentaIDNube      int                `json:"venta_id_nube,omitempty"`
}

var (
	contingenciaMu sync.Mutex
	httpSyncClient = &http.Client{Timeout: 12 * time.Second}
)

func rutaArchivoContingencia(nombre string) string {
	exe, err := os.Executable()
	if err != nil {
		return nombre
	}
	return filepath.Join(filepath.Dir(exe), nombre)
}

func cargarCatalogoLocal() ContingenciaCatalogo {
	var cat ContingenciaCatalogo
	raw, err := os.ReadFile(rutaArchivoContingencia("contingencia_catalogo.json"))
	if err == nil {
		_ = json.Unmarshal(raw, &cat)
	}
	if cat.SucursalID == 0 {
		cat.SucursalID = contingenciaSucursalDef
		cat.SucursalNombre = "Ushuaia - San Martín"
	}
	return cat
}

func guardarCatalogoLocal(cat ContingenciaCatalogo) error {
	b, err := json.MarshalIndent(cat, "", "  ")
	if err != nil {
		return err
	}
	return os.WriteFile(rutaArchivoContingencia("contingencia_catalogo.json"), b, 0644)
}

func cargarVentasLocales() []ContingenciaVenta {
	var ventas []ContingenciaVenta
	raw, err := os.ReadFile(rutaArchivoContingencia("contingencia_ventas.json"))
	if err == nil {
		_ = json.Unmarshal(raw, &ventas)
	}
	return ventas
}

func guardarVentasLocales(ventas []ContingenciaVenta) error {
	b, err := json.MarshalIndent(ventas, "", "  ")
	if err != nil {
		return err
	}
	return os.WriteFile(rutaArchivoContingencia("contingencia_ventas.json"), b, 0644)
}

func sincronizarConNube(descargarCatalogo bool) (int, int, string) {
	contingenciaMu.Lock()
	defer contingenciaMu.Unlock()

	enviadas := 0
	fallidas := 0
	ultimoErr := ""

	// 1. Subir ventas pendientes
	ventas := cargarVentasLocales()
	huboCambios := false
	for i := range ventas {
		if ventas[i].EstadoSync == "sincronizada" {
			continue
		}
		payload, _ := json.Marshal(ventas[i])
		req, _ := http.NewRequest(http.MethodPost, contingenciaNubeURLDefault+"/api/contingencia/sincronizar-venta", bytes.NewReader(payload))
		req.Header.Set("Content-Type", "application/json")
		req.Header.Set("Accept", "application/json")
		req.Header.Set("X-Contingencia-Token", contingenciaTokenDefault)

		resp, err := httpSyncClient.Do(req)
		if err != nil {
			fallidas++
			ultimoErr = err.Error()
			ventas[i].ErrorSync = err.Error()
			huboCambios = true
			continue
		}
		body, _ := io.ReadAll(resp.Body)
		resp.Body.Close()

		var res struct {
			OK       bool   `json:"ok"`
			VentaID  int    `json:"venta_id"`
			Mensaje  string `json:"mensaje"`
			Message  string `json:"message"`
		}
		_ = json.Unmarshal(body, &res)
		if resp.StatusCode >= 200 && resp.StatusCode < 300 && res.OK {
			ventas[i].EstadoSync = "sincronizada"
			ventas[i].ErrorSync = ""
			ventas[i].VentaIDNube = res.VentaID
			enviadas++
			huboCambios = true
		} else {
			fallidas++
			msg := res.Mensaje
			if msg == "" {
				msg = res.Message
			}
			if msg == "" {
				msg = fmt.Sprintf("HTTP %d", resp.StatusCode)
			}
			ultimoErr = msg
			ventas[i].ErrorSync = msg
			huboCambios = true
		}
	}
	if huboCambios {
		_ = guardarVentasLocales(ventas)
	}

	// 2. Descargar catálogo actualizado
	if descargarCatalogo {
		urlCat := fmt.Sprintf("%s/api/contingencia/catalogo?id_sucursal=%d", contingenciaNubeURLDefault, contingenciaSucursalDef)
		req, _ := http.NewRequest(http.MethodGet, urlCat, nil)
		req.Header.Set("Accept", "application/json")
		req.Header.Set("X-Contingencia-Token", contingenciaTokenDefault)
		resp, err := httpSyncClient.Do(req)
		if err != nil {
			if ultimoErr == "" {
				ultimoErr = err.Error()
			}
		} else {
			body, _ := io.ReadAll(resp.Body)
			resp.Body.Close()
			var res struct {
				OK             bool                   `json:"ok"`
				SincronizadoAt string                 `json:"sincronizado_at"`
				Sucursal       struct {
					ID     int    `json:"id"`
					Nombre string `json:"nombre"`
				} `json:"sucursal"`
				Productos []ContingenciaProducto `json:"productos"`
				Clientes  []ContingenciaCliente  `json:"clientes"`
			}
			if resp.StatusCode == 200 && json.Unmarshal(body, &res) == nil && res.OK {
				_ = guardarCatalogoLocal(ContingenciaCatalogo{
					SincronizadoAt: res.SincronizadoAt,
					SucursalID:     res.Sucursal.ID,
					SucursalNombre: res.Sucursal.Nombre,
					Productos:      res.Productos,
					Clientes:       res.Clientes,
				})
			}
		}
	}

	return enviadas, fallidas, ultimoErr
}

func iniciarSyncContingencia() {
	go func() {
		time.Sleep(5 * time.Second)
		sincronizarConNube(true)
		ticker := time.NewTicker(5 * time.Minute)
		for range ticker.C {
			sincronizarConNube(true)
		}
	}()
}

func handleContingenciaUI(w http.ResponseWriter, r *http.Request) {
	w.Header().Set("Content-Type", "text/html; charset=utf-8")
	_, _ = w.Write(contingenciaHTML)
}

func handleContingenciaCatalogo(w http.ResponseWriter, r *http.Request) {
	contingenciaMu.Lock()
	cat := cargarCatalogoLocal()
	contingenciaMu.Unlock()
	responderJSON(w, http.StatusOK, map[string]interface{}{
		"ok":              true,
		"sincronizado_at": cat.SincronizadoAt,
		"sucursal_id":     cat.SucursalID,
		"sucursal_nombre": cat.SucursalNombre,
		"productos":       cat.Productos,
		"clientes":        cat.Clientes,
	})
}

func handleContingenciaVentas(w http.ResponseWriter, r *http.Request) {
	contingenciaMu.Lock()
	ventas := cargarVentasLocales()
	contingenciaMu.Unlock()
	responderJSON(w, http.StatusOK, map[string]interface{}{
		"ok":     true,
		"ventas": ventas,
	})
}

func handleContingenciaGuardarVenta(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		responderJSON(w, http.StatusMethodNotAllowed, map[string]interface{}{"ok": false, "mensaje": "Use POST"})
		return
	}
	var v ContingenciaVenta
	if err := json.NewDecoder(r.Body).Decode(&v); err != nil {
		responderJSON(w, http.StatusBadRequest, map[string]interface{}{"ok": false, "mensaje": "JSON inválido: " + err.Error()})
		return
	}
	if v.UUIDOffline == "" {
		v.UUIDOffline = fmt.Sprintf("off-%d", time.Now().UnixNano())
	}
	if v.Fecha == "" {
		v.Fecha = time.Now().Format("2006-01-02 15:04:05")
	}
	if v.IDSucursal == 0 {
		v.IDSucursal = contingenciaSucursalDef
	}
	v.EstadoSync = "pendiente"

	contingenciaMu.Lock()
	ventas := cargarVentasLocales()
	ventas = append([]ContingenciaVenta{v}, ventas...)
	err := guardarVentasLocales(ventas)
	contingenciaMu.Unlock()

	if err != nil {
		responderJSON(w, http.StatusInternalServerError, map[string]interface{}{"ok": false, "mensaje": err.Error()})
		return
	}

	registrarLog("sistema", "ok", "Contingencia Offline", v.Comprobante, fmt.Sprintf("Venta guardada localmente ($%.2f)", v.Total), "", 0)

	// Intentar sincronizar en segundo plano por si volvió internet
	go sincronizarConNube(false)

	responderJSON(w, http.StatusOK, map[string]interface{}{
		"ok":           true,
		"uuid_offline": v.UUIDOffline,
		"comprobante":  v.Comprobante,
	})
}

func handleContingenciaSincronizar(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		responderJSON(w, http.StatusMethodNotAllowed, map[string]interface{}{"ok": false, "mensaje": "Use POST"})
		return
	}
	enviadas, fallidas, ultimoErr := sincronizarConNube(true)
	responderJSON(w, http.StatusOK, map[string]interface{}{
		"ok":         fallidas == 0,
		"enviadas":   enviadas,
		"fallidas":   fallidas,
		"ultimo_err": ultimoErr,
	})
}
