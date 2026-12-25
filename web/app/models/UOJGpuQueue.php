<?php

/** The existing submission tables remain the queue. No GPU credentials go to the CPU client. */
final class UOJGpuQueue {
    // A connection-scoped lock also lets the next worker detect an interrupted dispatch.
    private const LOCK = "concat('doj-gpu-', left(database(), 48))";

    private static function next(): ?array {
        $sources = [
            'submissions' => ['q', "q.status in ('Waiting','Waiting Rejudge','Judged, Waiting')
                or (q.judger='gpu' and q.status in ('Judging','Judged, Judging'))"],
            'custom_test_submissions' => ['q', "q.status='Waiting' or
                (q.status='Judging' and q.status_details='GPU')"],
            'submissions_history' => ['s', "q.major=0 and (q.status in ('Waiting Rejudge','Judged, Waiting')
                or (q.judger='gpu' and q.status in ('Judging','Judged, Judging')))"]
        ];
        foreach ($sources as $table => [$s, $filter]) {
            $join = $s === 's' ? 'join submissions s on s.id=q.submission_id' : '';
            $row = DB::selectFirst("select q.id as row_id, $s.id, $s.problem_id, q.status, q.judge_time
                from $table q $join join problems p on p.id=$s.problem_id
                where p.assigned_to_judger='gpu' and ($filter) order by q.id limit 1");
            if ($row) {
                return ['table' => $table] + $row;
            }
        }
        return null;
    }

    // Existing judgers poll every few seconds. Limit recovery scans to one per
    // 30 s per web host, independent of the number of CPU workers.
    public static function recover(): void {
        $file = @fopen(UOJContext::storagePath().'/.gpu-queue-check', 'c+');
        if (!$file) {
            return;
        }
        try {
            if (!flock($file, LOCK_EX | LOCK_NB) || (int)fgets($file) + 30 > time()) {
                return;
            }
            rewind($file);
            fwrite($file, (string)time());
        } finally {
            fclose($file);
        }
        self::kick();
    }

    // Called immediately on upload and rejudge.
    public static function kick(): void {
        try {
            if (!DB::selectSingle('select is_free_lock('.self::LOCK.')') || !self::next()) {
                return;
            }
            if (!UOJContext::getMeta('gpu_servers')) {
                self::drain(16, '尚未配置 GPU 评测机，请联系管理员在参数设置中添加地址。');
                return;
            }
            $cli = PHP_BINDIR.'/php';
            if (function_exists('exec') && is_executable($cli)) {
                exec(escapeshellarg($cli).' '.escapeshellarg(dirname(__DIR__).'/cli.php').
                    ' gpu:dispatch </dev/null >/dev/null 2>&1 &', $output, $status);
                if ($status === 0) {
                    return;
                }
            }
            // A missing CLI must never leave a submission waiting forever.
            self::drain(1, '无法启动 GPU 调度进程，请管理员检查 PHP CLI 和 exec 配置。');
        } catch (Throwable $e) {
            UOJLog::error('GPU queue wakeup failed', get_class($e));
        }
    }

    public static function drain(int $limit = 128, ?string $localError = null): void {
        if (!DB::selectSingle('select get_lock('.self::LOCK.', 0)')) {
            return;
        }
        try {
            while ($limit-- > 0 && ($row = self::next())) {
                self::dispatch($row, $localError);
            }
        } finally {
            DB::selectSingle('select release_lock('.self::LOCK.')');
        }
    }

    private static function dispatch(array $row, ?string $localError): void {
        $table = $row['table'];
        $custom = $table === 'custom_test_submissions';
        $minor = $table === 'submissions_history';
        $final = in_array($row['status'], ['Judged, Waiting', 'Judged, Judging'], true);
        $active = $final ? 'Judged, Judging' : 'Judging';
        $interrupted = $active === $row['status'];
        $key = ['id' => $row['row_id']];
        if (!$interrupted) {
            $set = ['status' => $active];
            if (!$final) {
                $set['judge_time'] = DB::now();
            }
            $set[$custom ? 'status_details' : 'judger'] = $custom ? 'GPU' : 'gpu';
            DB::update(["update $table", "set", $set,
                "where", $key + ['status' => $row['status'], 'judge_time' => $row['judge_time']]]);
            if (DB::affected_rows() !== 1) {
                return;
            }
        }
        $stamp = DB::selectSingle(["select judge_time from $table", "where", $key + ['status' => $active]]);
        if (!$stamp) {
            return;
        }

        try {
            if ($interrupted || $localError !== null) {
                $result = UOJGpuClient::failure($interrupted ? 'GPU 调度进程意外中断，请重测。' : $localError);
            } else {
                $source = $custom ? 'custom_test_submissions' : 'submissions';
                $content = json_decode(DB::selectSingle(["select content from $source", "where", ['id' => $row['id']]]), true);
                $config = $final ? ($content['final_test_config'] ?? []) : ($content['config'] ?? []);
                $config = array_column($config, 1, 0);
                $job = [
                    'id' => (int)$row['id'], 'problem_id' => (int)$row['problem_id'],
                    'language' => $config['answer_language'] ?? '',
                    'custom' => $custom, 'sample' => ($config['test_sample_only'] ?? '') === 'on'
                ];
                $result = UOJGpuClient::judge(UOJContext::getMeta('gpu_servers'), UOJContext::getMeta('gpu_server_token'),
                    $job, UOJContext::storagePath().($content['file_name'] ?? ''),
                    UOJProblem::query($row['problem_id'])->getDataZipPath());
            }
        } catch (Throwable $e) {
            UOJLog::error('GPU dispatch failed', $row['id'], get_class($e));
            $result = UOJGpuClient::failure('GPU 评测调度异常，请联系管理员检查日志。');
        }

        // Do not let a slow response overwrite a new rejudge.
        $where = $key + ['status' => $active, 'judge_time' => $stamp];
        if ($custom) {
            DB::update(["update custom_test_submissions", "set", [
                'status' => 'Judged', 'status_details' => '',
                'result' => json_encode($result, JSON_UNESCAPED_UNICODE)
            ], "where", $where]);
        } else {
            UOJSubmission::onJudged($row['id'], $result, $stamp, [
                'history_id' => $minor ? $row['row_id'] : null, 'status' => $active
            ]);
        }
    }
}
