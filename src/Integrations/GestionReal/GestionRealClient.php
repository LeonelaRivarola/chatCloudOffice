<?php
declare(strict_types=1);

namespace Chat\Integrations\GestionReal;

use Chat\Core\Config;

/**
 * Cliente HTTP de la API de Gestion Real. Es el UNICO lugar que conoce su URL, autenticacion y formato de cuerpo.
 *
 *   POST {GR_URL}  (por defecto https://api.gestionreal.com.ar/index.php), Content-Type: application/json
 *   Authorization: Basic base64(cuit + ":" + md5(cuit + secret + fecha)), fecha = YYYY-MM-DD en America/Argentina/Buenos_Aires
 *   Cuerpo: { cuit, fecha, action, ...parametros }, salvo las actions de NO_CUIT_BODY que llevan solo { action, ...parametros }.
 *
 * Errores: HTTP no 2xx -> excepcion con el status. JSON con "error" distinto de 0/"0" -> excepcion con "descripcion" o "status".
 * CUIT y SECRET viven solo en .env del servidor: nunca llegan al navegador.
 */
final class GestionRealClient
{
    public const DEFAULT_URL = 'https://api.gestionreal.com.ar/index.php';
    public const TZ = 'America/Argentina/Buenos_Aires';

    /** Actions que NO admiten cuit ni fecha en el cuerpo. */
    private const NO_CUIT_BODY = ['contrato', 'conexiones', 'recibos', 'cmpoficiales', 'ordenesdeservicio', 'new_os'];

    public function __construct(
        private string $cuit,
        private string $secret,
        private string $url = self::DEFAULT_URL,
        private int $timeout = 20
    ) {
    }

    public static function isConfigured(): bool
    {
        return (bool) Config::get('GR_CUIT') && (bool) Config::get('GR_SECRET');
    }

    public static function fromConfig(): self
    {
        $cuit = preg_replace('/\D+/', '', (string) Config::get('GR_CUIT', ''));
        $secret = (string) Config::get('GR_SECRET', '');
        if ($cuit === '' || $secret === '') {
            throw new GestionRealException('Gestion Real no configurado (GR_CUIT y GR_SECRET en .env).');
        }
        return new self($cuit, $secret, (string) Config::get('GR_URL', self::DEFAULT_URL), (int) Config::get('GR_TIMEOUT', '20'));
    }

    // ------------------------------------------------------------------ utilidades publicas

    /** Fecha de hoy en Buenos Aires, YYYY-MM-DD (equivale a toLocaleDateString("sv-SE") en esa zona). */
    public static function today(string $format = 'Y-m-d'): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone(self::TZ)))->format($format);
    }

    /** Header Authorization para una fecha dada. */
    public static function authHeader(string $cuit, string $secret, string $fecha): string
    {
        return 'Basic ' . base64_encode($cuit . ':' . md5($cuit . $secret . $fecha));
    }

    /** DNI/CUIT normalizado: sin puntos, espacios ni guiones. */
    public static function normalizeDoc(string $doc): string
    {
        return str_replace(['.', ' ', '-'], '', trim($doc));
    }

    /** Tipo de documento AFIP: 11 digitos -> 80 (CUIT), resto -> 96 (DNI). */
    public static function docType(string $doc): int
    {
        return strlen(self::normalizeDoc($doc)) === 11 ? 80 : 96;
    }

    /** true si parece un DNI (6 a 9 digitos) o un CUIT/CUIL (11 digitos). */
    public static function isValidDoc(string $doc): bool
    {
        $d = self::normalizeDoc($doc);
        return (bool) preg_match('/^(\d{6,9}|\d{11})$/', $d);
    }

    /** Numero de comprobante normalizado: tipo-sucursal-numero, sucursal y numero sin ceros a la izquierda. */
    public static function invoiceNumber(mixed $tipo, mixed $sucursal, mixed $numero): string
    {
        $strip = static fn ($v) => ltrim((string) $v, '0') === '' ? '0' : ltrim((string) $v, '0');
        return trim((string) $tipo) . '-' . $strip($sucursal) . '-' . $strip($numero);
    }

    // ------------------------------------------------------------------ actions

    /** Busca un cliente por DNI/CUIT. Devuelve el primero o null si no existe. */
    public function cliente(string $doc): ?array
    {
        $d = self::normalizeDoc($doc);
        $j = $this->call('cliente', ['tipo_documento' => self::docType($d), 'nro_documento' => $d]);
        $list = $j['clientes'] ?? [];
        if (!is_array($list) || $list === []) {
            return null;
        }
        $first = reset($list);
        return is_array($first) ? $first : null;
    }

    /** Detalle de un contrato (estado, cargos...). */
    public function contrato(string|int $contratoId): ?array
    {
        $j = $this->call('contrato', ['contrato_id' => $contratoId]);
        $list = $j['contratos'] ?? [];
        if (!is_array($list) || $list === []) {
            return null;
        }
        $first = reset($list);
        return is_array($first) ? $first : null;
    }

    /** Conexiones del cliente. OJO: recibe customer_number, NO idcustomer. */
    public function conexiones(string|int $customerNumber): array
    {
        $j = $this->call('conexiones', ['cliente_id' => $customerNumber]);
        return self::listOf($j['conexiones'] ?? []);
    }

    /** Conexiones de un contrato (action "conexiones" con contrato_id). */
    public function conexionesPorContrato(string|int $contratoId): array
    {
        $j = $this->call('conexiones', ['contrato_id' => $contratoId]);
        return self::listOf($j['conexiones'] ?? []);
    }

    /** Recibos (pagos) indexados por numero. */
    public function recibos(string|int $clienteId): array
    {
        $j = $this->call('recibos', ['cliente_id' => $clienteId]);
        return is_array($j['recibos'] ?? null) ? $j['recibos'] : [];
    }

    /** Comprobantes oficiales indexados por id. */
    public function cmpoficiales(string|int $clienteId): array
    {
        $j = $this->call('cmpoficiales', ['cliente_id' => $clienteId]);
        return is_array($j['cmpoficiales'] ?? null) ? $j['cmpoficiales'] : [];
    }

    /** Ordenes de servicio: objeto indexado por order_id. */
    public function ordenesDeServicio(string|int $clienteId): array
    {
        $j = $this->call('ordenesdeservicio', ['cliente_id' => $clienteId]);
        $out = [];
        foreach ($j as $k => $v) {
            if (is_array($v) && isset($v['estado'])) {
                $out[(string) $k] = $v;
            }
        }
        return $out;
    }

    /** Llamada cruda a new_os. Preferir createServiceOrder(), que verifica la creacion. */
    public function newOs(string|int $clienteId, string|int $contratoId, string|int $grupoId, string $observaciones, string $tipo = 'CO', string $sucursal = '4'): array
    {
        return $this->call('new_os', [
            'tipo' => $tipo,
            'grupo_id' => $grupoId,
            'estado' => 'PEND',
            'fecha' => self::today('d-m-y'),
            'sucursal' => $sucursal,
            'cliente_id' => $clienteId,
            'contrato_id' => $contratoId,
            'observaciones' => $observaciones,
        ]);
    }

    /**
     * Crea una orden de servicio y NO confia en una respuesta sin error: confirma solo si
     *  (1) la API devuelve un id de orden (orden_id / order_id / os_id), o
     *  (2) al reconsultar ordenesdeservicio aparece una orden NUEVA en PEND o CONF.
     * Sin constancia lanza excepcion y la orden no se informa como creada.
     *
     * @return array{order_id:string, confirmed_by:string}
     */
    public function createServiceOrder(string|int $clienteId, string|int $contratoId, string|int $grupoId, string $observaciones, string $tipo = 'CO', string $sucursal = '4'): array
    {
        $before = [];
        try {
            $before = array_keys($this->ordenesDeServicio($clienteId));
        } catch (GestionRealException $e) {
            $before = null; // sin listado previo no se puede comparar: solo vale el id devuelto
        }

        $r = $this->newOs($clienteId, $contratoId, $grupoId, $observaciones, $tipo, $sucursal);
        foreach (['orden_id', 'order_id', 'os_id'] as $k) {
            $id = $r[$k] ?? ($r['data'][$k] ?? null);
            if (is_scalar($id) && (string) $id !== '' && (string) $id !== '0') {
                return ['order_id' => (string) $id, 'confirmed_by' => 'respuesta'];
            }
        }

        if ($before !== null) {
            for ($i = 0; $i < 3; $i++) {
                if ($i > 0) {
                    usleep(700000);
                }
                $after = $this->ordenesDeServicio($clienteId);
                foreach ($after as $id => $o) {
                    if (!in_array((string) $id, array_map('strval', $before), true)
                        && in_array(strtoupper((string) ($o['estado'] ?? '')), ['PEND', 'CONF'], true)) {
                        return ['order_id' => (string) $id, 'confirmed_by' => 'reconsulta'];
                    }
                }
            }
        }
        throw new GestionRealException('Gestion Real no confirmo la creacion de la orden (sin id y sin orden nueva al reconsultar). Verificala en Gestion Real antes de reintentar.');
    }

    /** Opciones de debito automatico. @return array{debauto:array, cant:int} */
    public function debautoConf(): array
    {
        $j = $this->call('debauto_conf', []);
        return ['debauto' => is_array($j['debauto'] ?? null) ? $j['debauto'] : [], 'cant' => (int) ($j['cant'] ?? 0)];
    }

    /** Adhesion a debito automatico. Los datos de tarjeta NO se guardan en la base del chat. */
    public function debautoAdhesion(string|int $cliId, string $tipoDebito, string $numeroTarjeta, string $vencimiento, array $extra = []): array
    {
        return $this->call('debauto_adhesion', $extra + [
            'cli_id' => $cliId,
            'tipodebito' => $tipoDebito,
            'numerotarjeta' => $numeroTarjeta,
            'vencimiento' => $vencimiento,
        ]);
    }

    // ------------------------------------------------------------------ transporte

    /** Llamada generica. Devuelve el JSON decodificado (array). */
    public function call(string $action, array $params): array
    {
        $ch = $this->handle($action, $params);
        $raw = curl_exec($ch);
        $r = $this->parse($ch, $raw, $action);
        curl_close($ch);
        if ($r instanceof GestionRealException) {
            throw $r;
        }
        return $r;
    }

    /**
     * Varias llamadas EN PARALELO (curl_multi). $requests = [clave => [action, params]].
     * Devuelve [clave => array (JSON) | GestionRealException]: un error no corta a los demas.
     */
    public function callMany(array $requests): array
    {
        if (!$requests) {
            return [];
        }
        $mh = curl_multi_init();
        // Una conexion por pedido: si no, libcurl espera para reutilizar la misma conexion y las llamadas salen de a pocas.
        curl_multi_setopt($mh, CURLMOPT_PIPELINING, CURLPIPE_NOTHING);
        curl_multi_setopt($mh, CURLMOPT_MAX_HOST_CONNECTIONS, 16);
        $handles = [];
        foreach ($requests as $key => [$action, $params]) {
            $handles[$key] = [$this->handle($action, $params), $action];
            curl_multi_add_handle($mh, $handles[$key][0]);
        }
        do {
            $st = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $st === CURLM_OK);
        $out = [];
        foreach ($handles as $key => [$ch, $action]) {
            $raw = curl_multi_getcontent($ch);
            $out[$key] = $this->parse($ch, curl_errno($ch) ? false : $raw, $action);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    /** @return \CurlHandle */
    private function handle(string $action, array $params)
    {
        $fecha = self::today();
        $body = in_array($action, self::NO_CUIT_BODY, true)
            ? ['action' => $action] + $params
            : ['cuit' => $this->cuit, 'fecha' => $fecha, 'action' => $action] + $params;
        $ch = curl_init($this->url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: ' . self::authHeader($this->cuit, $this->secret, $fecha),
            ],
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        return $ch;
    }

    /** Interpreta la respuesta segun las reglas de error de la API. */
    private function parse($ch, string|false|null $raw, string $action): array|GestionRealException
    {
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($raw === false || $raw === null) {
            return new GestionRealException('No se pudo conectar con Gestion Real: ' . curl_error($ch));
        }
        if ($status < 200 || $status >= 300) {
            return new GestionRealException('Gestion Real respondio HTTP ' . $status . " ($action)", $status);
        }
        $json = json_decode((string) $raw, true);
        if (!is_array($json)) {
            return new GestionRealException("Gestion Real devolvio una respuesta no valida ($action)", $status);
        }
        $err = $json['error'] ?? 0;
        if (!in_array($err, [0, '0', null, false, ''], true)) {
            $detail = $json['descripcion'] ?? $json['status'] ?? $err;
            if (!is_scalar($detail)) {
                $detail = json_encode($detail, JSON_UNESCAPED_UNICODE);
            }
            return new GestionRealException(substr('Gestion Real: ' . $detail . " ($action)", 0, 450), $status);
        }
        return $json;
    }

    /** Acepta lista u objeto indexado y devuelve una lista de arrays. */
    public static function listOf(mixed $v): array
    {
        if (!is_array($v)) {
            return [];
        }
        return array_values(array_filter($v, 'is_array'));
    }
}
