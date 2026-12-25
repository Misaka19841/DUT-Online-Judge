<?php

final class UOJPlatformUpdate {
    public static function pull(): array {
        if (!function_exists('exec')) {
            return ['ok' => false, 'message' => 'PHP 未启用 exec，无法执行平台更新。'];
        }
        if (!is_file('/usr/local/sbin/doj-platform-update')) {
            return ['ok' => false, 'message' => '容器尚未安装平台更新命令，请先由 root 完成安装。'];
        }

        // Only invoke the installed, argument-free command. Never execute the working-tree copy as root.
        $last = exec('/usr/bin/sudo -n -- /usr/local/sbin/doj-platform-update </dev/null 2>&1', $output, $code);
        if ($code === 0 && preg_match('/\A([0-9a-f]{12,64}) ([0-9a-f]{12,64})\z/', $last, $versions)) {
            [, $before, $after] = $versions;
            return [
                'ok' => true,
                'message' => $before === $after
                    ? "没有可拉取的更新，当前版本为 {$after}。"
                    : "平台已从 {$before} 更新至 {$after}。"
            ];
        }

        $messages = [
            1 => '更新命令未能启动，请检查容器中 www-data 的 sudo 授权。',
            65 => '项目目录或 Git 配置的所有者或写权限不安全，更新已停止。',
            66 => '无法读取 /opt/uoj 的 Git 仓库或当前版本。',
            67 => '本地文件与更新冲突，请先在容器中处理本地修改。',
            68 => '当前分支和上游已分叉，无法快进更新，请在容器中处理。',
            69 => '当前分支没有可用的上游，请在容器中检查分支配置。',
            70 => '拉取失败，请检查容器的网络、远端仓库和 Git 凭据。',
            75 => '已有平台更新正在进行，请稍后再试。',
            124 => '拉取超过 45 秒，已停止等待。请检查网络和仓库状态。'
        ];
        UOJLog::error('Platform update failed', $code);
        return ['ok' => false, 'message' => $messages[$code] ?? "平台更新失败，退出码为 {$code}。"];
    }
}
