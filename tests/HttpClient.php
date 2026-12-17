<?php

declare(strict_types=1);

final class TestResponse
{
    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body
    ) {
    }

    public function header(string $name): ?string
    {
        $values = $this->headers[strtolower($name)] ?? [];
        return $values[0] ?? null;
    }

    /**
     * @return list<string>
     */
    public function headers(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    public function location(): ?string
    {
        return $this->header('location');
    }

    public function contains(string $needle): bool
    {
        return str_contains($this->body, $needle);
    }
}

final class TestHttpClient
{
    public string $jar;

    public function __construct(private string $baseUrl)
    {
        $tmp = tempnam(sys_get_temp_dir(), 'memos_jar_');
        if ($tmp === false) {
            throw new RuntimeException('Unable to create cookie jar');
        }
        $this->jar = $tmp;
    }

    public function cloneClient(): self
    {
        $clone = new self($this->baseUrl);
        if (!copy($this->jar, $clone->jar)) {
            throw new RuntimeException('Unable to copy cookie jar');
        }
        return $clone;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $headers
     */
    public function request(string $method, string $path, array $data = [], array $headers = []): TestResponse
    {
        $method = strtoupper($method);
        $ch = curl_init($this->baseUrl . $path);
        if ($ch === false) {
            throw new RuntimeException('curl_init failed');
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
            $options[CURLOPT_POSTFIELDS] = http_build_query($data);
            $hasContentType = false;
            foreach ($headers as $h) {
                if (stripos($h, 'Content-Type:') === 0) {
                    $hasContentType = true;
                    break;
                }
            }
            if (!$hasContentType) {
                $headers[] = 'Content-Type: application/x-www-form-urlencoded';
                $options[CURLOPT_HTTPHEADER] = $headers;
            }
        }
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("HTTP request failed: $method $path ($error)");
        }
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $rawHeaders = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);
        $headerMap = [];
        $lines = preg_split('/\r\n|\n|\r/', $rawHeaders) ?: [];
        foreach (array_slice($lines, 1) as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $pos)));
            $value = trim(substr($line, $pos + 1));
            $headerMap[$name][] = $value;
        }
        return new TestResponse($status, $headerMap, $body);
    }

    /**
     * @param list<string> $headers
     */
    public function get(string $path, array $headers = []): TestResponse
    {
        return $this->request('GET', $path, [], $headers);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $headers
     */
    public function post(string $path, array $data = [], array $headers = []): TestResponse
    {
        return $this->request('POST', $path, $data, $headers);
    }
}
