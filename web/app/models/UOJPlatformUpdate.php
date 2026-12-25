<?php

final class UOJPlatformUpdate {
    // Classify known diagnostics without exposing command output (which may include credentials).
    private static function startupError(array $output): string {
        $reason = strtolower(implode("\n", $output));
        if (strpos($reason, 'sudoers.so') !== false && strpos($reason, 'writable') !== false) {
            return 'sudo 拒绝加载可被其他用户写入的 sudoers.so。请由 root 核对插件文件及其写权限。';
        }
        if (strpos($reason, '/etc/sudoers') !== false && strpos($reason, 'writable') !== false) {
            return 'sudo 拒绝读取可被其他用户写入的配置。请由 root 核对 /etc/sudoers 及 /etc/sudoers.d 的写权限。';
        }
        if (strpos($reason, 'unable to load plugins') !== false) {
            return 'sudo 插件加载失败，请在容器中检查 sudo.conf 和插件文件。';
        }
        if (strpos($reason, 'no new privileges') !== false) {
            return '容器禁止进程提升权限（no-new-privileges），www-data 无法通过 sudo 启动更新。';
        }
        if (strpos($reason, 'nosuid') !== false || strpos($reason, 'setuid') !== false) {
            return 'sudo 无法切换为 root，请检查容器的挂载选项和 sudo 的 setuid 权限。';
        }
        if (strpos($reason, 'must have a tty') !== false) {
            return 'sudo 要求交互终端，请检查平台更新命令的 requiretty 设置。';
        }
        if (strpos($reason, 'password is required') !== false || strpos($reason, 'not allowed') !== false
            || strpos($reason, 'not in the sudoers') !== false) {
            return 'sudo 未匹配免密授权，请在容器内用 sudo -l -U www-data 核对平台更新规则是否生效。';
        }
        if (strpos($reason, 'sudoers') !== false) {
            return 'sudo 配置加载失败，请在容器内用 visudo -c 检查配置及权限。';
        }
        if (strpos($reason, 'unable to execute') !== false) {
            return 'sudo 无法执行 /usr/local/sbin/doj-platform-update，请检查文件权限和脚本解释器。';
        }
        return '平台更新失败（退出码 1），请在容器中以 www-data 身份运行 sudo -n -- /usr/local/sbin/doj-platform-update 查看原因。';
    }

    public static function pull(): array {
        if (!function_exists('exec')) {
            return ['ok' => false, 'message' => 'PHP 未启用 exec，无法执行平台更新。'];
        }
        if (!is_file('/usr/local/sbin/doj-platform-update')) {
            return ['ok' => false, 'message' => '容器尚未安装平台更新命令，请先由 root 完成安装。'];
        }

        // Only invoke the installed, argument-free command. Never execute the working-tree copy as root.
        $last = exec('LC_ALL=C /usr/bin/sudo -n -- /usr/local/sbin/doj-platform-update </dev/null 2>&1', $output, $code);
        if ($code === 0 && preg_match('/\A([0-9a-f]{12,64}) ([0-9a-f]{12,64})\z/', $last, $versions)) {
            [, $before, $after] = $versions;
            return [
                'ok' => true,
                'message' => $before === $after
                    ? "没有可拉取的更新，当前版本为 {$after}。"
                    : "平台已从 {$before} 更新至 {$after}。"
            ];
        }

        UOJLog::error('Platform update failed', $code);
        if ($code === 1) {
            return ['ok' => false, 'message' => self::startupError($output)];
        }
        $messages = [
            65 => '项目目录或 Git 配置的所有者或写权限不安全，更新已停止。',
            66 => '无法读取 /opt/uoj 的 Git 仓库或当前版本。',
            67 => '本地文件与更新冲突，请先在容器中处理本地修改。',
            68 => '当前分支和上游已分叉，无法快进更新，请在容器中处理。',
            69 => '当前分支没有可用的上游，请在容器中检查分支配置。',
            70 => '拉取失败，请检查容器的网络、远端仓库和 Git 凭据。',
            75 => '已有平台更新正在进行，请稍后再试。',
            124 => '拉取超过 45 秒，已停止等待。请检查网络和仓库状态。',
            126 => '无法执行 /usr/bin/sudo，请检查容器中的执行权限。',
            127 => '找不到 /usr/bin/sudo，请检查容器中的 sudo 安装。'
        ];
        return ['ok' => false, 'message' => $messages[$code] ?? "平台更新失败，退出码为 {$code}。"];
    }
}
