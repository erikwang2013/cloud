<?php
namespace App\webhook\queue;

use Common\webhook\WebhookDispatcher;
use Webman\RedisQueue\Consumer;

class WebhookSender implements Consumer
{
    public string $queue = 'webhook';

    public function consume($data)
    {
        // 失败抛异常交给 redis-queue 按 max_attempts/retry_seconds 重试；
        // 超过上限的消息进入 failed 队列待人工重放
        $ok = WebhookDispatcher::sendToUrl(
            $data['url'],
            $data['body'],
            $data['sig'],
            $data['event']
        );

        if (!$ok) {
            throw new \RuntimeException("Webhook delivery failed: {$data['event']} -> {$data['url']}");
        }
    }
}
