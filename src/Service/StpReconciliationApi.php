<?php
declare(strict_types=1);

namespace Banca\Service;

use RuntimeException;

final class StpReconciliationApi
{
    private const MAX_RESPONSE_BYTES = 8_388_608;

    public function __construct(private readonly string $endpoint, private readonly string $key, bool $allowHttp = false)
    {
        $parts = parse_url($endpoint);
        $schemes = $allowHttp ? ['https', 'http'] : ['https'];
        if (filter_var($endpoint, FILTER_VALIDATE_URL) === false || !is_array($parts)
            || !in_array(strtolower($parts['scheme'] ?? ''), $schemes, true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('Configura una URL STP válida y sin parámetros. HTTPS es obligatorio por defecto.');
        }
        if ($key === '') {
            throw new RuntimeException('Falta configurar la llave de la API de conciliación.');
        }
    }

    /** @return array<string,mixed> */
    public function fetchPage(string $fecha, int $pagina): array
    {
        $query = http_build_query(['pagina' => $pagina, 'fecha' => $fecha, 'llave' => $this->key]);
        $curl = curl_init($this->endpoint . '?' . $query);
        if ($curl === false) {
            throw new RuntimeException('No se pudo iniciar la consulta de conciliación.');
        }
        $body = '';
        curl_setopt_array($curl, [
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                $length = strlen($chunk);
                if (strlen($body) + $length > self::MAX_RESPONSE_BYTES) {
                    return 0;
                }
                $body .= $chunk;
                return $length;
            },
        ]);
        $received = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($received === false || $status < 200 || $status >= 300) {
            throw new RuntimeException('No se pudo obtener una respuesta válida de la API de conciliación.');
        }
        $decoded = json_decode($body, true, 64);
        if (!is_array($decoded)) {
            throw new RuntimeException('La API de conciliación no devolvió JSON válido.');
        }
        // El resumen histórico conserva el mensaje textual del proveedor sin registrar la llave.
        $message = $decoded['mensaje'] ?? '';
        $decoded['mensaje'] = is_string($message) ? str_replace($this->key, '[oculta]', $message) : '';
        return $decoded;
    }
}
