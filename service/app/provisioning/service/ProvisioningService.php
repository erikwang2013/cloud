<?php
namespace App\provisioning\service;

use App\provisioning\model\ProvisionTask;
use App\order\model\Order;
use App\order\model\OrderItem;
use App\order\model\OrderTimeline;
use Illuminate\Database\Capsule\Manager as Capsule;

class ProvisioningService
{
    private ProviderFactory $factory;

    public function __construct()
    {
        $this->factory = new ProviderFactory();
    }

    public function getFactory(): ProviderFactory
    {
        return $this->factory;
    }

    /**
     * paid -> provisioning 状态转移 + 建交付任务：事务原子提交，重复调用幂等。
     * @return bool 本次调用是否完成了状态转移
     */
    public function handleOrderPaid(Order $order): bool
    {
        $started = Capsule::transaction(function () use ($order) {
            $locked = Order::where('id', $order->id)->lockForUpdate()->first();
            if (!$locked || $locked->status !== 'paid') {
                return false;
            }

            $locked->update(['status' => 'provisioning']);
            OrderTimeline::create([
                'order_id' => $locked->id,
                'status'   => 'provisioning',
                'operator' => 'system',
                'remark'   => 'Provisioning started',
            ]);

            foreach ($locked->items as $item) {
                $exists = ProvisionTask::where('order_id', $locked->id)
                    ->where('order_item_id', $item->id)
                    ->where('action', 'create')
                    ->exists();
                if ($exists) {
                    continue;
                }
                ProvisionTask::create([
                    'order_id'      => $locked->id,
                    'order_item_id' => $item->id,
                    'resource_id'   => null,
                    'product_type'  => $this->getProductType($item),
                    'provider'      => $this->resolveProvider($item),
                    'region_id'     => $item->region_id,
                    'action'        => 'create',
                    'status'        => 'pending',
                    'params'        => json_encode([
                        'specs'       => $item->sku->specs ?? [],
                        'quantity'    => $item->quantity,
                        'cycle'       => $item->cycle,
                        'resource_snapshot' => $item->resource_snapshot,
                    ]),
                    'retry_count'   => 0,
                    'next_retry_at' => date('Y-m-d H:i:s'),
                ]);
            }

            return true;
        });

        if ($started) {
            try {
                // Enqueue provisioning job so the queue consumer picks up the pending tasks
                \Webman\RedisQueue\Client::send('provisioning', ['order_id' => $order->id]);
            } catch (\Throwable $e) {
                // 入队失败由 ProvisionTaskRecovery 补投到期 pending 任务
                \support\Log::warning("Provision enqueue failed: order={$order->id}: {$e->getMessage()}");
            }
        }

        return $started;
    }

    private function getProductType(OrderItem $item): string
    {
        $categoryType = $item->sku->product->category->type ?? null;
        if ($categoryType) {
            return $categoryType;
        }
        // Legacy fallback for categories without type column populated
        $categoryId = $item->sku->product->category_id ?? 0;
        $map = [1 => 'server', 2 => 'ip', 3 => 'disk', 4 => 'domain'];
        return $map[$categoryId] ?? 'server';
    }

    private function resolveProvider(OrderItem $item): string
    {
        $product = $item->sku->product;
        // Check for explicit provider override on the product
        if (!empty($product->provider)) {
            return $product->provider;
        }
        // Default to proxmox — the only provider currently implemented
        return 'proxmox';
    }
}
