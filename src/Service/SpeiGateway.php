<?php
declare(strict_types=1);

namespace Banca\Service;

use Banca\Core\Env;
use RuntimeException;

final class SpeiGateway
{
    private const MAX_RESPONSE_BYTES = 65536;

    /** @param array<string, mixed> $payload
     *  @return array{provider_id:?int,status:string,message:string,cep:?string,queued:bool}
     */
    public function send(array $payload): array
    {
        $mode = Env::get('SPEI_MODE', 'disabled');
        if ($mode === 'local_queue') {
            // El portal heredado no enviaba directamente a STP: insertaba una
            // fila status=0 para que el procesador SPEI compartido la tomara.
            return self::queueResponse();
        }
        if ($mode !== 'api') {
            throw new RuntimeException('Los retiros SPEI están deshabilitados. Configura SPEI_MODE y el proveedor antes de operar.');
        }
        $url = trim((string) Env::get('SPEI_API_URL', ''));
        if ($url === '') {
            throw new RuntimeException('Falta configurar SPEI_API_URL.');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new RuntimeException('La URL del proveedor SPEI debe usar HTTPS y carecer de credenciales.');
        }
        $reference = (string) ($payload['reference'] ?? '');
        if (!OperationToken::isValidReference($reference)) {
            throw new RuntimeException('La referencia de la operación no es válida.');
        }
        $headers = ['Content-Type: application/json', 'Accept: application/json', 'Idempotency-Key: ' . $reference];
        $token = trim((string) Env::get('SPEI_API_TOKEN', ''));
        if ($token !== '') {
            if (preg_match('/[\x00-\x1f\x7f]/', $token)) {
                throw new RuntimeException('La autenticación del proveedor SPEI no está configurada correctamente.');
            }
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => $headers,
            'content' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'timeout' => 20,
            'ignore_errors' => true,
            'follow_location' => 0,
        ], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $response = @file_get_contents($url, false, $context, 0, self::MAX_RESPONSE_BYTES + 1);
        $statusLine = $http_response_header[0] ?? '';
        if ($response === false || strlen($response) > self::MAX_RESPONSE_BYTES || !preg_match('/\s2\d\d\s/', $statusLine)) {
            throw new RuntimeException('El proveedor SPEI no confirmó la operación.');
        }
        $data = json_decode($response, true, 32);
        if (!is_array($data) || !in_array($data['status'] ?? '', ['accepted', 'pending', 'ok'], true)) {
            throw new RuntimeException('El proveedor SPEI no confirmó la operación.');
        }
        return [
            'provider_id' => isset($data['id']) ? (int) $data['id'] : null,
            'status' => strtoupper((string) $data['status']),
            'message' => (string) ($data['message'] ?? 'Operación aceptada.'),
            'cep' => isset($data['cep']) ? (string) $data['cep'] : null,
            'queued' => false,
        ];
    }

    /** @return array{provider_id:null,status:string,message:string,cep:null,queued:true} */
    public static function queueResponse(): array
    {
        return ['provider_id' => null, 'status' => 'PENDIENTE', 'message' => 'Pendiente de envío por el procesador SPEI.', 'cep' => null, 'queued' => true];
    }
}

