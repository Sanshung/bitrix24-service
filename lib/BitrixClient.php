<?php
namespace Lib;

class BitrixClient
{
    private string $webhook;

    public function __construct(string $webhook)
    {
        $this->webhook = rtrim($webhook, '/') . '/';
    }

    public function call(string $method, array $params = [])
    {
        $url = $this->webhook . $method . '.json';
        $payload = http_build_query($params);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($err) {
            throw new \RuntimeException('cURL error: ' . $err);
        }
        if ($code >= 400) {
            throw new \RuntimeException('HTTP error: ' . $code . ' body: ' . $raw);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('Invalid JSON: ' . $raw);
        }
        if (isset($data['error'])) {
            throw new \RuntimeException('Bitrix error: ' . $data['error_description']);
        }
        return $data['result'] ?? $data;
    }

    // Пакетные запросы (batch) для ускорения
    public function batch(array $commands): array
    {
        return $this->call('batch', ['cmd' => $commands]);
    }
}
