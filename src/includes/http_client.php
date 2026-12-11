<?php
declare(strict_types=1);

/**
 * User-Agent for outbound requests. OpenStreetMap services (Nominatim/OSRM)
 * require an identifying agent; APP_URL lets operators be contacted.
 */
function outbound_user_agent(string $purpose = ''): string
{
    load_project_env();
    $site = trim((string)env_value('APP_URL'));
    $details = array_filter([$purpose, $site !== '' ? '+' . $site : '']);
    return 'RiceMoto/1.0' . ($details ? ' (' . implode('; ', $details) . ')' : '');
}

/**
 * GET a URL and decode its JSON body. Uses cURL when available (works even if
 * allow_url_fopen is disabled on shared hosting) and falls back to streams.
 * Returns null on any network, HTTP-transport, or decoding failure.
 */
function http_get_json(string $url, int $timeoutSeconds, string $purpose = '', array $extraHeaders = []): ?array
{
    // Extra headers carry API keys, so keys never appear in URLs or logs.
    $headers = array_merge(['Accept: application/json'], array_values($extraHeaders));
    $agent = outbound_user_agent($purpose);
    $body = null;

    if (function_exists('curl_init')) {
        $handle = curl_init($url);
        if ($handle !== false) {
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => min($timeoutSeconds, 5),
                CURLOPT_TIMEOUT => $timeoutSeconds,
                CURLOPT_USERAGENT => $agent,
                CURLOPT_HTTPHEADER => $headers,
            ]);
            $result = curl_exec($handle);
            if ($result === false) {
                error_log('Outbound request failed (' . parse_url($url, PHP_URL_HOST) . '): ' . curl_error($handle));
            } else {
                $body = (string)$result;
            }
        }
    } elseif (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        $context = stream_context_create(['http' => [
            'timeout' => $timeoutSeconds,
            'ignore_errors' => true,
            'header' => 'User-Agent: ' . $agent . "\r\n" . implode("\r\n", $headers) . "\r\n",
        ]]);
        $result = @file_get_contents($url, false, $context);
        $body = is_string($result) ? $result : null;
    } else {
        error_log('Outbound HTTP is unavailable: enable the cURL extension or allow_url_fopen.');
    }

    if ($body === null) {
        return null;
    }
    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}
