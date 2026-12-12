<?php

declare(strict_types=1);

namespace App\Gateway;

final class PleskHttpTransport
{
    /**
     * @param list<string> $headers
     *
     * @return array{0: int, 1: string}
     */
    public static function request(string $method, string $url, array $headers, ?string $body): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADER => false,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT => 60,
        ]);
        $caBundle = (string) ini_get('curl.cainfo');
        if ('' !== $caBundle) {
            curl_setopt($curl, CURLOPT_CAINFO, $caBundle);
        }
        if (null !== $body) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (false === $response) {
            throw new \RuntimeException('Plesk transport failed: '.curl_error($curl));
        }

        return [$status, $response];
    }
}
