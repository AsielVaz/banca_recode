<?php
declare(strict_types=1);

namespace Banca\Service;

use Banca\Core\Env;
use InvalidArgumentException;
use RuntimeException;

final class BankLookupClient
{
    private const URL = 'https://old.sistema14.com/plus/sistema/api/getBanco.php';
    private const MAX_BYTES = 65536;

    public function lookup(string $bin, bool $legacy = false): string
    {
        if (preg_match('/\A[0-9]{6,8}\z/', $bin) !== 1) {
            throw new InvalidArgumentException('El BIN no es válido.');
        }
        $key = trim((string) Env::get('BANK_LOOKUP_KEY', ''));
        if ($key === '') {
            throw new RuntimeException('La consulta de bancos para tarjetas no está configurada.');
        }
        $curl = curl_init(self::URL . '?' . http_build_query(['numero' => $bin, 'llave' => $key]));
        if ($curl === false) {
            throw new RuntimeException('No fue posible iniciar la consulta del banco.');
        }
        $response = '';
        curl_setopt_array($curl, [
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response): int {
                $length = strlen($chunk);
                if (strlen($response) + $length > self::MAX_BYTES) {
                    return 0;
                }
                $response .= $chunk;
                return $length;
            },
        ]);
        if ($legacy) {
            curl_setopt($curl, CURLOPT_ENCODING, '');
            curl_setopt($curl, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
        } else {
            curl_setopt($curl, CURLOPT_HTTPHEADER, ['Accept: application/json', 'Accept-Version: 3']);
        }
        $received = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($received === false || $response === '' || $status !== 200) {
            throw new RuntimeException('No fue posible determinar el banco de la tarjeta.');
        }
        return $response;
    }
}
