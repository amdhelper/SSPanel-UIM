<?php

declare(strict_types=1);

namespace App\Command;

use App\Models\Node;
use function fclose;
use function is_array;
use function json_decode;
use function json_encode;
use function sprintf;
use function stream_socket_client;
use function time;
use function trim;
use const PHP_EOL;

/**
 * php xcat WumiProbeNodes — TCP 探测节点 server:port 可达性，回写 node_heartbeat。
 *
 * 背景（2026-12-13）：SSPanel 的 node_heartbeat 原本只由节点侧后端调 /mod_mu/users 上报。
 * 现网 8 个梯子节点跑的是 xray(VLESS/VMess) + deploy.sh，没有 sspanel 节点后端，
 * 心跳永远为 0 → 站务「梯子节点」全部显示未上线，与实际可达性不符（实测 8/8 端口 OPEN）。
 *
 * 语义边界：
 * - 只写「探测成功」的时间戳，不写 0；失败时保留历史值让它自然过期（真实反映掉线）。
 * - 结果同时落在 custom_config.probe_ok / probe_port / probe_at，可与官方上报区分。
 * - 不猜端口：端口取 custom_config.port，缺省 443。
 */
final class WumiProbeNodes extends Command
{
    public string $description = <<<END
├─=: php xcat WumiProbeNodes - TCP 探测节点端口，回写 node_heartbeat（面板在线状态）
END;

    /** 单个节点连接超时（秒） */
    private const CONNECT_TIMEOUT = 3.0;

    public function boot(): void
    {
        $nodes = (new Node())->get();
        $online = 0;
        $offline = 0;

        foreach ($nodes as $node) {
            $host = trim((string) $node->server);
            if ($host === '') {
                continue;
            }

            $custom = json_decode((string) $node->custom_config, true);
            if (! is_array($custom)) {
                $custom = [];
            }

            $port = (int) ($custom['port'] ?? 443);
            if ($port <= 0) {
                $port = 443;
            }

            $errno = 0;
            $errstr = '';
            $fp = @stream_socket_client(
                'tcp://' . $host . ':' . $port,
                $errno,
                $errstr,
                self::CONNECT_TIMEOUT
            );
            $ok = $fp !== false;
            if ($ok) {
                fclose($fp);
                $online++;
            } else {
                $offline++;
            }

            $custom['probe_ok'] = $ok;
            $custom['probe_port'] = $port;
            $custom['probe_at'] = time();
            $node->custom_config = json_encode($custom);

            // 只写成功时间；失败保留历史心跳，由 getNodeOnlineStatus() 自然过期成「离线」
            if ($ok) {
                $node->node_heartbeat = time();
            }

            $node->save();

            echo sprintf(
                "[%s] %s:%d => %s%s",
                $node->name,
                $host,
                $port,
                $ok ? 'online' : 'unreachable',
                PHP_EOL
            );
        }

        echo sprintf(
            'wumi 节点探测完成: total=%d online=%d offline=%d%s',
            $online + $offline,
            $online,
            $offline,
            PHP_EOL
        );
    }
}
