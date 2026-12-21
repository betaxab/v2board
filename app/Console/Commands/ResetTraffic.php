<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PlanService;
use App\Services\TelegramService;
use App\Services\TrafficService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ResetTraffic extends Command
{
    protected $signature = 'reset:traffic';
    protected $description = '流量清空';

    /** 分块重置时复用流量服务。 */
    public function __construct(private readonly TrafficService $traffic = new TrafficService())
    {
        parent::__construct();
    }

    /** 按套餐重置规则筛选有效订阅，任务中的所有判断使用同一时间。 */
    public function handle(): void
    {
        $now = now();
        $plans = Plan::whereNotIn('id', PlanService::trialPlans()->select('id'))
            ->get(['id', 'reset_traffic_method'])
            ->groupBy(fn ($plan) => $plan->reset_traffic_method ?? config('v2board.reset_traffic_method', 0));

        foreach ($plans as $method => $group) {
            $eligible = match ((int) $method) {
                0 => $now->day === 1,
                1 => static function (User $user) use ($now) {
                    $day = (int) date('d', $user->expired_at);
                    return min($day, $now->daysInMonth) === $now->day
                        && $now->timestamp < $user->expired_at - 2160000;
                },
                3 => $now->format('md') === '0101',
                4 => static fn (User $user) => date('m-d', $user->expired_at) === $now->format('m-d'),
                default => false,
            };
            if ($eligible === false) {
                continue;
            }
            $users = User::where('expired_at', '>', $now->timestamp)->whereIn('plan_id', $group->pluck('id'));
            $this->resetUsers($users, $eligible === true ? null : $eligible, $now);
        }
    }

    /** 分块筛选后在锁内复查到期日，防止期间的续费改变重置资格。 */
    private function resetUsers($builder, ?callable $eligible = null, $now = null): void
    {
        $today = ($now ?? now())->copy()->startOfDay();
        $dayStart = $today->timestamp;
        $dayEnd = $today->addDay()->timestamp;
        $builder->chunkById(500, function ($users) use ($builder, $eligible, $dayStart, $dayEnd) {
            foreach ($users as $candidate) {
                if ($eligible && !$eligible($candidate)) continue;
                $this->retryTransaction(function () use ($builder, $candidate, $eligible, $dayStart, $dayEnd) {
                    $user = (clone $builder)->where('id', $candidate->id)->lockForUpdate()->first();
                    if (!$user || ($eligible && !$eligible($user))) return;
                    $this->traffic->guard($user);
                    if (Order::where('user_id', $user->id)
                        ->where('type', OrderService::TYPE_AUTO_RESET)
                        ->where('created_at', '>=', $dayStart)
                        ->where('created_at', '<', $dayEnd)
                        ->exists()) return;
                    OrderService::recordTrafficReset($user, OrderService::TYPE_AUTO_RESET);
                    $this->traffic->reset($user);
                    if (!$user->save()) {
                        throw new \RuntimeException('Failed to reset traffic');
                    }
                });
            }
        });
    }

    private function retryTransaction($callback)
    {
        try {
            // 每次重试都重新锁行、核实上次结果并检查当日订单。
            DB::transaction($callback, 3);
        } catch (\Throwable $e) {
            (new TelegramService())->sendMessageWithAdmin(date('Y/m/d H:i:s') . ' Traffic reset failed.');
            abort(500, '用户流量重置失败');
        }
    }
}
