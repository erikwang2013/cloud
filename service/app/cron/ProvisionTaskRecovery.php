<?php
namespace App\cron;

use App\order\model\Order;
use App\order\model\OrderTimeline;
use App\provisioning\model\ProvisionTask;
use App\provisioning\service\ProvisioningService;
use Webman\RedisQueue\Client;

/**
 * 回收崩溃/重启后卡在 processing 的交付任务。
 * claim 已把任务置 processing，进程失联后没有其它路径推进；超时任务按重试策略回 pending 并重新入队。
 * 同时补偿：paid 但事件未派发的订单、已到期但无人领取的 pending 任务。
 */
class ProvisionTaskRecovery
{
    // 超过该时长未更新视为执行进程已失联（需大于正常 provider 创建耗时）
    public const TIMEOUT_MINUTES = 15;
    // 支付成功到事件派发的正常耗时远小于该值，超过视为事件丢失
    private const PAID_GRACE_SECONDS = 300;
    // 到期 pending 任务超过该时长仍未被领取，视为入队消息丢失
    private const PENDING_GRACE_SECONDS = 60;
    private const BATCH = 100;
    private const MAX_RETRIES = 7;

    public function run(): void
    {
        $cutoff = date('Y-m-d H:i:s', time() - self::TIMEOUT_MINUTES * 60);

        $tasks = ProvisionTask::where('status', 'processing')
            ->where('updated_at', '<', $cutoff)
            ->orderBy('updated_at')
            ->take(self::BATCH)
            ->get();

        foreach ($tasks as $task) {
            $this->recover($task, $cutoff);
        }

        $this->requeueDuePending();
        $this->recoverPaidOrders();
        $this->completeFinishedOrders();
    }

    /**
     * 已到期仍 pending 的任务补投；worker claim 原子抢占，重复消息无副作用。
     */
    private function requeueDuePending(): void
    {
        $cutoff = date('Y-m-d H:i:s', time() - self::PENDING_GRACE_SECONDS);
        $ids = ProvisionTask::where('status', 'pending')
            ->where('next_retry_at', '<=', $cutoff)
            ->orderBy('next_retry_at')
            ->take(self::BATCH)
            ->pluck('id');

        foreach ($ids as $id) {
            try {
                $this->enqueue((int) $id);
            } catch (\Throwable $e) {
                \support\Log::warning("Provision pending requeue failed: task={$id}: {$e->getMessage()}");
            }
        }
    }

    /**
     * 补偿支付事务已提交、OrderPaid 事件未派发前进程崩溃的订单：
     * Stripe 重试会因交易已是 success 直接返回，不会重发事件。
     */
    private function recoverPaidOrders(): void
    {
        $cutoff = date('Y-m-d H:i:s', time() - self::PAID_GRACE_SECONDS);
        $orders = Order::where('status', 'paid')
            ->where('updated_at', '<', $cutoff)
            ->orderBy('id')
            ->take(self::BATCH)
            ->get();

        foreach ($orders as $order) {
            try {
                (new ProvisioningService())->handleOrderPaid($order);
            } catch (\Throwable $e) {
                \support\Log::warning("Provision recovery paid order failed: order={$order->id}: {$e->getMessage()}");
            }
        }
    }

    /**
     * 补偿 checkOrderComplete 失败：所有 create 任务已完成但订单仍 provisioning。
     */
    private function completeFinishedOrders(): void
    {
        $orders = Order::where('status', 'provisioning')
            ->with('items.tasks')
            ->orderBy('id')
            ->take(self::BATCH)
            ->get();

        foreach ($orders as $order) {
            if ($order->items->isEmpty()) {
                continue;
            }
            $allDone = $order->items->every(function ($item) {
                return $item->tasks->firstWhere('action', 'create')?->status === 'completed';
            });
            if (!$allDone) {
                continue;
            }

            // 条件更新：多 cron 实例并发时只有一方写 timeline
            $affected = Order::where('id', $order->id)
                ->where('status', 'provisioning')
                ->update(['status' => 'completed']);
            if ($affected === 0) {
                continue;
            }

            OrderTimeline::create([
                'order_id' => $order->id,
                'status'   => 'completed',
                'operator' => 'system',
                'remark'   => 'All resources provisioned (recovery)',
            ]);
        }
    }

    private function recover(ProvisionTask $task, string $cutoff): void
    {
        $retries = (int) $task->retry_count + 1;

        if ($retries >= self::MAX_RETRIES) {
            $values = [
                'status'      => 'failed',
                'retry_count' => $retries,
                'last_error'  => 'Processing timeout: worker lost before completion',
            ];
        } else {
            $values = [
                'status'        => 'pending',
                'retry_count'   => $retries,
                'last_error'    => 'Processing timeout: requeued by recovery',
                'next_retry_at' => date('Y-m-d H:i:s'),
            ];
        }

        // 条件更新含 status/retry_count/updated_at：多 cron 实例并发时只有一方能回收
        $affected = ProvisionTask::where('id', $task->id)
            ->where('status', 'processing')
            ->where('retry_count', $task->retry_count)
            ->where('updated_at', '<', $cutoff)
            ->update($values);

        if ($affected === 0) {
            return;
        }

        if ($values['status'] === 'failed') {
            \support\Log::warning("Provision recovery marked task failed after timeout: task={$task->id}");
            return;
        }

        try {
            $this->enqueue((int) $task->id);
        } catch (\Throwable $e) {
            // 入队失败由下一轮 recovery 兜底（任务已回 pending，仍会被重新选中）
            \support\Log::warning("Provision recovery enqueue failed: task={$task->id}: {$e->getMessage()}");
        }
    }

    protected function enqueue(int $taskId): void
    {
        Client::send('provisioning', ['task_id' => $taskId]);
    }
}
