<?php

/** Only the superuser configures destinations. Never forward the main judger password. */
final class UOJGpuClient {
    public static function servers($raw): array {
        if (!is_string($raw) || strlen($raw) > 4096) {
            throw new InvalidArgumentException('GPU 评测机地址格式错误或过长。');
        }
        $servers = [];
        foreach (preg_split('/[;；]/u', $raw) ?: [] as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            $url = rtrim($item, '/');
            $parts = parse_url($url);
            if (!filter_var($url, FILTER_VALIDATE_URL) || !$parts || empty($parts['host'])
                || array_diff(array_keys($parts), ['scheme', 'host', 'port'])
                || ($parts['port'] ?? 1) === 0
                || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
                throw new InvalidArgumentException('请填写 HTTP 或 HTTPS 根地址，可带端口，请勿附加路径、参数或登录信息。');
            }
            $servers[$url] = true;
        }
        if (count($servers) > 8) {
            throw new InvalidArgumentException('最多配置 8 台 GPU 评测机。');
        }
        return array_keys($servers);
    }

    public static function validToken($value): bool {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-]{32,128}\z/', $value) === 1;
    }

    public static function failure(string $message): array {
        return ['status' => 'Judged', 'error' => 'Judgment Failed', 'time' => 0, 'memory' => 0,
            'details' => '<error>'.htmlspecialchars($message, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</error>'];
    }

    private static function request(string $url, string $token, int $timeout, ?array $fields = null): array {
        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_CONNECTTIMEOUT_MS => 1500,
            CURLOPT_TIMEOUT_MS => $timeout,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$token, 'Accept: application/json', 'Expect:'],
            CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$body) {
                if (strlen($body) + strlen($chunk) > 524288) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            }
        ]);
        if (strpos($url, 'http://') === 0) {
            // Send the bearer token directly to the configured HTTP endpoint.
            curl_setopt($ch, CURLOPT_PROXY, '');
        }
        if ($fields !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
        }
        $ok = curl_exec($ch);
        $code = $ok ? curl_getinfo($ch, CURLINFO_RESPONSE_CODE) : 0;
        $data = json_decode($body, true);
        return [$code, is_array($data) ? $data : []];
    }

    // Optional for older nodes. Persist only the selected device, never host or network metadata.
    private static function device($gpu): ?array {
        if (!is_array($gpu) || !is_string($gpu['name'] ?? null)
            || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9 ._+()\/-]{0,127}\z/', $gpu['name'])) {
            return null;
        }
        $info = ['name' => $gpu['name']];
        if (is_int($gpu['memory_mib'] ?? null) && $gpu['memory_mib'] > 0 && $gpu['memory_mib'] <= 2147483647) {
            $info['memory_mib'] = $gpu['memory_mib'];
        }
        if (is_string($gpu['compute_capability'] ?? null)
            && preg_match('/\A[0-9]{1,2}\.[0-9]{1,2}\z/', $gpu['compute_capability'])) {
            $info['compute_capability'] = $gpu['compute_capability'];
        }
        return $info;
    }

    public static function deviceLabel(?array $result): string {
        if (($result['error'] ?? '') === 'Judgment Failed') {
            return 'GPU 评测服务（未收到设备信息）';
        }
        $gpu = self::device($result['gpu'] ?? null);
        if ($gpu === null) {
            return 'GPU 评测服务（未记录显卡信息）';
        }
        $parts = [$gpu['name']];
        if (isset($gpu['memory_mib'])) {
            $parts[] = '显存 '.$gpu['memory_mib'].' MiB';
        }
        if (isset($gpu['compute_capability'])) {
            $parts[] = '计算能力 '.$gpu['compute_capability'];
        }
        return implode(' · ', $parts);
    }

    /** Build the same details XML as UOJ. No remote HTML/XML is rendered verbatim. */
    public static function result(array $data, bool $custom): ?array {
        $text = static function ($value) {
            $value = is_string($value) ? substr($value, 0, 8192) : '';
            return htmlspecialchars($value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
        };
        $gpu = self::device($data['gpu'] ?? null);
        $metadata = $gpu === null ? [] : ['gpu' => $gpu];
        if (($data['error'] ?? '') === 'Compile Error' && is_string($data['message'] ?? null)) {
            return ['status' => 'Judged', 'error' => 'Compile Error', 'time' => 0, 'memory' => 0,
                'details' => '<error>'.$text($data['message']).'</error>'] + $metadata;
        }
        $tests = $data['tests'] ?? null;
        if (isset($data['error']) || !is_array($tests) || !$tests || count($tests) > 1000
            || ($custom && count($tests) !== 1)) {
            return null;
        }
        $details = '<tests>';
        $time = $memory = $passed = 0;
        foreach (array_values($tests) as $i => $test) {
            $info = $test['verdict'] ?? '';
            $ms = $test['time'] ?? null;
            $kb = $test['memory'] ?? null;
            $init = $test['cuda_init_ms'] ?? 0;
            if (!is_int($ms) || $ms < 0 || $ms > 180000 || !is_int($kb) || $kb < 0 || $kb > 2147483647
                || !is_int($init) || $init < 0 || $init > 1000
                || !in_array($info, ['Accepted', 'Wrong Answer', 'Runtime Error', 'Time Limit Exceeded',
                    'Memory Limit Exceeded', 'Output Limit Exceeded'], true)) {
                return null;
            }
            $ac = $info === 'Accepted';
            $passed += (int)$ac;
            $time += $ms;
            $memory = max($memory, $kb);
            $attrs = "time=\"$ms\" memory=\"$kb\"";
            // The worker already excluded CUDA initialization. Older workers report only wall time.
            $timing = '';
            if ($init > 0) {
                $wall = $ms + $init;
                $timing = '<info-block title="计时明细">'
                    ."进程总用时 {$wall} ms，扣除 CUDA 初始化 {$init} ms，计入 {$ms} ms。"
                    .'</info-block>';
            }
            if ($custom) {
                $verdict = $ac ? 'Success' : $info;
                $details .= "<custom-test info=\"$verdict\" $attrs>$timing<out>".$text($test['output'] ?? '').'</out></custom-test>';
            } else {
                $n = $i + 1;
                $points = $ac ? round(100 / count($tests), 4) : 0;
                $details .= "<test num=\"$n\" info=\"$info\" score=\"$points\" $attrs>$timing</test>";
            }
        }
        return ['status' => 'Judged', 'time' => $time, 'memory' => $memory,
            'score' => round(100 * $passed / count($tests), 10), 'details' => $details.'</tests>'] + $metadata;
    }

    public static function judge($raw, $token, array $job, string $submission, string $problem): array {
        try {
            $servers = self::servers($raw);
        } catch (InvalidArgumentException $e) {
            return self::failure('GPU 评测机地址配置无效，请联系管理员。');
        }
        if (!$servers) {
            return self::failure('尚未配置 GPU 评测机，请联系管理员在参数设置中添加地址。');
        }
        if (!self::validToken($token)) {
            return self::failure('GPU 评测机共享令牌未配置或无效。');
        }
        if (!function_exists('curl_init')) {
            return self::failure('DOJ 缺少 PHP cURL 扩展，无法联系 GPU 评测机。');
        }
        $job['request_id'] = bin2hex(random_bytes(16));
        $reasons = [];
        $deadline = microtime(true) + 180;
        // Rotate the preferred node, then try every other configured node once.
        $offset = ((int)$job['id'] - 1) % count($servers);
        $servers = array_merge(array_slice($servers, $offset), array_slice($servers, 0, $offset));
        foreach ($servers as $server) {
            $remaining = (int)(($deadline - microtime(true)) * 1000);
            if ($remaining <= 0) {
                $reasons[] = '总等待时间超限';
                break;
            }
            [$code, $health] = self::request($server.'/v1/health', $token, min(3000, $remaining));
            if ($code !== 200 || ($health['protocol'] ?? null) !== 1) {
                $reasons[] = self::reason($code);
                continue;
            }
            if (($health['ready'] ?? false) !== true) {
                $reasons[] = !empty($health['busy']) ? '评测机忙碌' : 'GPU 执行环境未就绪';
                continue;
            }
            if (!is_file($submission) || !is_readable($submission) || !is_file($problem) || !is_readable($problem)) {
                return self::failure('提交文件或题目数据包不存在或不可读，请联系管理员检查数据同步。');
            }
            if (filesize($submission) + filesize($problem) > 128 * 1024 * 1024) {
                return self::failure('GPU 评测数据包超过 128 MiB。');
            }
            $fields = [
                'job' => json_encode($job, JSON_THROW_ON_ERROR),
                'submission' => new CURLFile($submission, 'application/zip', 'submission.zip'),
                'problem' => new CURLFile($problem, 'application/zip', 'problem.zip')
            ];
            $remaining = (int)(($deadline - microtime(true)) * 1000);
            if ($remaining <= 0) {
                $reasons[] = '总等待时间超限';
                break;
            }
            [$code, $reply] = self::request($server.'/v1/judge', $token, min(125000, $remaining), $fields);
            if ($code === 200 && ($reply['request_id'] ?? null) === $job['request_id']) {
                $result = self::result($reply, $job['custom']);
                if ($result !== null) {
                    return $result;
                }
            }
            if ($code === 422) {
                return self::failure('GPU 评测端无法解析提交、语言或题目配置，请检查题包和评测模式。');
            }
            $reasons[] = self::reason($code);
        }
        return self::failure('所有 GPU 评测机均不可用（'.count($servers).' 台）'.
            '，原因包括'.implode('、', array_unique($reasons)).'。');
    }

    private static function reason(int $code): string {
        switch ($code) {
            case 0: return '离线、连接失败或超时';
            case 401: case 403: return '令牌验证失败';
            case 409: return '评测机仅接受本地核准的模拟题样例程序';
            case 429: return '评测机忙碌';
            case 503: return 'GPU 执行环境未就绪';
            case 413: return '评测数据包过大';
            default: return '评测端返回异常';
        }
    }
}
