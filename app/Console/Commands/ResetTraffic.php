<?php

namespace App\Console\Commands;

use App\Models\Plan;
use App\Utils\TrafficPosting;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\PlanService;
use Illuminate\Console\Command;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Services\TelegramService;
use Illuminate\Support\Facades\Redis;

class ResetTraffic extends Command
{
    protected $builder;
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reset:traffic';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '流量清空';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        $this->builder = User::where('expired_at', '!=', NULL)
            ->where('expired_at', '>', time());
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        ini_set('memory_limit', -1);
        Redis::setex('traffic_reset_lock', 300, 1);
        $plans = Plan::whereNotIn('id', PlanService::trialPlans()->select('id'))
            ->get(['id', 'reset_traffic_method'])
            ->groupBy(fn ($plan) => $plan->reset_traffic_method ?? config('v2board.reset_traffic_method', 0));

        foreach ($plans as $method => $group) {
            $users = (clone $this->builder)->whereIn('plan_id', $group->pluck('id'));
            match ((int) $method) {
                0 => $this->resetByMonthFirstDay($users),
                1 => $this->resetByExpireDay($users),
                3 => $this->resetByYearFirstDay($users),
                4 => $this->resetByExpireYear($users),
                default => null,
            };
        }
        Redis::del('traffic_reset_lock');
    }

    private function resetByExpireYear($builder): void
    {
        $users = [];
        foreach ($builder->get() as $item) {
            $expireDay = date('m-d', $item->expired_at);
            $today = date('m-d');
            if ($expireDay === $today) {
                array_push($users, $item->id);
            }
        }
        $this->resetUsers((clone $builder)->whereIn('id', $users));
    }

    private function resetByYearFirstDay($builder): void
    {
        if ((string)date('md') === '0101') {
            $this->resetUsers($builder);
        }
    }

    private function resetByMonthFirstDay($builder): void
    {
        if ((string)date('d') === '01') {
            $this->resetUsers($builder);
        }
    }

    private function resetByExpireDay($builder): void
    {
        $lastDay = date('t');
        $users = [];
        $today = date('d');
        foreach ($builder->get() as $item) {
            $expireDay = date('d', $item->expired_at);

            if (($expireDay === $today) ||(($today === $lastDay) && $expireDay >= $lastDay)) {
                if (time() < $item->expired_at - 2160000) {
                    array_push($users, $item->id);
                }
            }

        }
        $this->resetUsers((clone $builder)->whereIn('id', $users));
    }

    private function resetUsers($builder): void
    {
        $dayStart = strtotime('today');
        $dayEnd = strtotime('tomorrow', $dayStart);
        $builder->chunkById(500, function ($users) use ($builder, $dayStart, $dayEnd) {
            foreach ($users as $candidate) {
                $this->retryTransaction(function () use ($builder, $candidate, $dayStart, $dayEnd) {
                    $user = (clone $builder)->where('id', $candidate->id)->lockForUpdate()->first();
                    if (!$user) return;
                    TrafficPosting::guard($user);
                    if (Order::where('user_id', $user->id)
                        ->where('type', OrderService::TYPE_AUTO_RESET)
                        ->where('created_at', '>=', $dayStart)
                        ->where('created_at', '<', $dayEnd)
                        ->exists()) return;
                    $order = OrderService::recordTrafficReset($user, OrderService::TYPE_AUTO_RESET);
                    TrafficPosting::reset($user, $order);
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
