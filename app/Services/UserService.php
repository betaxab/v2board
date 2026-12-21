<?php

namespace App\Services;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Models\InviteCode;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class UserService
{
    public const USER_TYPE_NEW = 'new';
    public const USER_TYPE_OLD = 'old';

    /** 用户操作与上报共用同一套流量周期规则。 */
    public function __construct(private readonly TrafficService $traffic = new TrafficService())
    {
    }

    private function calcResetDayByMonthFirstDay()
    {
        $today = date('d');
        $lastDay = date('d', strtotime('last day of +0 months'));
        return $lastDay - $today;
    }

    private function calcResetDayByExpireDay(int $expiredAt)
    {
        $day = date('d', $expiredAt);
        $today = date('d');
        $lastDay = date('d', strtotime('last day of +0 months'));
        if ((int)$day >= (int)$today && (int)$day >= (int)$lastDay) {
            return $lastDay - $today;
        }
        if ((int)$day >= (int)$today) {
            return $day - $today;
        }

        return $lastDay - $today + $day;
    }

    private function calcResetDayByYearFirstDay(): int
    {
        $nextYear = strtotime(date("Y-01-01", strtotime('+1 year')));
        return (int)(($nextYear - time()) / 86400);
    }

    private function calcResetDayByYearExpiredAt(int $expiredAt): int
    {
        $md = date('m-d', $expiredAt);
        $nowYear = strtotime(date("Y-{$md}"));
        $nextYear = strtotime('+1 year', $nowYear);
        if ($nowYear > time()) {
            return (int)(($nowYear - time()) / 86400);
        }
        return (int)(($nextYear - time()) / 86400);
    }

    public function getResetDay(User $user)
    {
        if (!isset($user->plan)) {
            if ($user->plan_id === NULL) return null;
            $user->plan = Plan::find($user->plan_id);
        }
        if ($user->expired_at <= time() || $user->expired_at === NULL) return null;
        // if reset method is not reset
        if (!$user->plan || PlanService::isTrial($user->plan) || $user->plan->reset_traffic_method === 2) return null;
        switch (true) {
            case ($user->plan->reset_traffic_method === NULL): {
                $resetTrafficMethod = config('v2board.reset_traffic_method', 0);
                switch ((int)$resetTrafficMethod) {
                    // month first day
                    case 0:
                        return $this->calcResetDayByMonthFirstDay();
                    // expire day
                    case 1:
                        return $this->calcResetDayByExpireDay($user->expired_at);
                    // no action
                    case 2:
                        return null;
                    // year first day
                    case 3:
                        return $this->calcResetDayByYearFirstDay();
                    // year expire day
                    case 4:
                        return $this->calcResetDayByYearExpiredAt($user->expired_at);
                }
                break;
            }
            case ($user->plan->reset_traffic_method === 0): {
                return $this->calcResetDayByMonthFirstDay();
            }
            case ($user->plan->reset_traffic_method === 1): {
                return $this->calcResetDayByExpireDay($user->expired_at);
            }
            case ($user->plan->reset_traffic_method === 2): {
                return null;
            }
            case ($user->plan->reset_traffic_method === 3): {
                return $this->calcResetDayByYearFirstDay();
            }
            case ($user->plan->reset_traffic_method === 4): {
                return $this->calcResetDayByYearExpiredAt($user->expired_at);
            }
        }
        return null;
    }

    public function getResetPeriod(User $user)
    {
        if ($user->plan_id === NULL) return null;
        $plan = Plan::find($user->plan_id);
        if ($user->expired_at <= time() || $user->expired_at === NULL) return null;
        // if reset method is not reset
        if (!$plan || PlanService::isTrial($plan) || $plan->reset_traffic_method === 2) return null;
        switch (true) {
            case ($plan->reset_traffic_method === NULL) : {
                $resetTrafficMethod = config('v2board.reset_traffic_method', 0);
                switch ((int)$resetTrafficMethod) {
                    case 0:
                        return 1;
                    case 1:
                        return 30;
                    case 2:
                        return null;
                    case 3:
                        return 12;
                    case 4:
                        return 365;
                }
                break;
            }
            case ($plan->reset_traffic_method === 0): {
                return 1;
            }
            case ($plan->reset_traffic_method === 1): {
                return 30;
            }
            case ($plan->reset_traffic_method === 2): {
                return null;
            }
            case ($plan->reset_traffic_method === 3): {
                return 12;
            }
            case ($plan->reset_traffic_method === 4): {
                return 365;
            }
        }
        return null;
    }

    public function isAvailable(User $user)
    {
        if (!$user->banned && $user->transfer_enable && ($user->expired_at > time() || $user->expired_at === NULL)) {
            return true;
        }
        return false;
    }

    /**
     * 根据验证状态、注册时间和订阅购买记录判断用户类型。
     */
    public function getUserType(User $user): string
    {
        if ((int)$user->verification_status !== 2) {
            return self::USER_TYPE_NEW;
        }
        if ((int)$user->created_at > strtotime('-3 months')) {
            return self::USER_TYPE_NEW;
        }

        return self::subscriptionOrders($user->id)->exists() ? self::USER_TYPE_OLD : self::USER_TYPE_NEW;
    }

    /**
     * 查询用户已完成或已折抵的订阅购买记录。
     */
    public static function subscriptionOrders(int $userId): Builder
    {
        return Order::where('user_id', $userId)
            ->where('plan_id', '>', 0)
            ->whereNotIn('period', ['deposit', 'reset_price'])
            ->whereIn('status', [3, 4]);
    }

    public function getAvailableUsers()
    {
        return User::whereRaw('u + d < transfer_enable')
            ->where(function ($query) {
                $query->where('expired_at', '>=', time())
                ->orWhereNull('expired_at');
            })
            ->where('banned', 0)
            ->get();
    }

    public function getDeviceLimitedUsers()
    {
        return User::whereRaw('u + d < transfer_enable')
            ->where(function ($query) {
                $query->where('expired_at', '>=', time())
                ->orWhereNull('expired_at');
            })
            ->where('banned', 0)
            ->where('device_limit','>', 0)
            ->select('id')
            ->get();
    }

    public function getUnAvailbaleUsers()
    {
        return User::where(function ($query) {
            $query->where('expired_at', '<', time())
                ->orWhere('expired_at', 0);
        })
            ->where(function ($query) {
            $query->where('plan_id', NULL)
                ->orWhere('transfer_enable', 0);
        })
            ->get();
    }

    public function getUsersByIds($ids)
    {
        return User::whereIn('id', $ids)->get();
    }

    public function getAllUsers()
    {
        return User::all();
    }

    public function addBalance(int $userId, int $balance):bool
    {
        $user = User::lockForUpdate()->find($userId);
        if (!$user) {
            return false;
        }
        $user->balance = $user->balance + $balance;
        if ($user->balance < 0) {
            return false;
        }
        if (!$user->save()) {
            return false;
        }
        return true;
    }

    public function isNotCompleteOrderByUserId(int $userId): bool
    {
        return Order::where('user_id', $userId)
            ->whereIn('status', [0, 1])
            ->exists();
    }

    /** 管理端仅更新主动提交的方向，双向用量真正清空时才推进周期。 */
    public function update(User $user, array $params): void
    {
        if (!isset($params['u']) && !isset($params['d'])) {
            $user->update($params);
            return;
        }

        DB::transaction(function () use ($user, $params) {
            $current = $this->traffic->lock($user->id);
            $current->fill($params);
            if ($current->isDirty(['u', 'd']) && (int) $current->u === 0 && (int) $current->d === 0) {
                $this->traffic->reset($current);
            }
            if (!$current->save()) {
                throw new RuntimeException('Unable to update traffic.');
            }
        });
    }

    /** 单删在事务内锁定用户，确认未决流量后清理关联数据。 */
    public function delete(User $user): void
    {
        DB::transaction(function () use ($user) {
            $current = $this->traffic->lock($user->id);
            $this->deleteLockedUser($current);
        });
    }

    /** 按管理端筛选条件分块加锁，整次批量删除共用一个事务。 */
    public function deleteMatching(Builder $query): void
    {
        DB::transaction(function () use ($query) {
            $query->lockForUpdate()->chunkById(200, function ($users) {
                foreach ($users as $user) {
                    $this->traffic->guard($user);
                    $this->deleteLockedUser($user);
                }
            });
        });
    }

    /** 仅清理已锁定并已完成流量判定的用户及其关联记录。 */
    private function deleteLockedUser(User $user): void
    {
        (new AuthService($user))->removeAllSession();
        Order::where('user_id', $user->id)->delete();
        User::where('invite_user_id', $user->id)->update(['invite_user_id' => null]);
        InviteCode::where('user_id', $user->id)->delete();
        $tickets = Ticket::where('user_id', $user->id);
        TicketMessage::whereIn('ticket_id', $tickets->pluck('id'))->delete();
        $tickets->delete();
        $user->delete();
    }

    /** 定时清理仅删除已在锁内复查的空账号，沿用批量删除语句。 */
    public function clearUnused(Collection $users): int
    {
        foreach ($users as $user) {
            $this->traffic->guard($user);
        }
        return User::whereIn('id', $users->modelKeys())->delete();
    }

    /** 同一次上报的两个统计任务共用接收日，避免跨日执行错账。 */
    public function trafficFetch(array $server, string $protocol, array $data)
    {
        ServerService::assertTrafficNode($server, $protocol);
        $recordAt = today()->timestamp;

        if ($data) {
            // 两个统计任务也按固定下标读取上下行，单向上报在派发前补零。
            foreach ($data as $userId => $bytes) {
                if (!is_array($bytes) || !isset($bytes[0], $bytes[1])) {
                    $data[$userId] = Helper::trafficDirections($userId, $bytes);
                }
            }
            TrafficFetchJob::dispatch($data, $server, $protocol, (string) Str::uuid(), $this->traffic->nextSequence());
        } else {
            TrafficFetchJob::dispatch($data, $server, $protocol);
        }
        StatUserJob::dispatch($data, $server, $protocol, 'd', $recordAt);
        StatServerJob::dispatch($data, $server, $protocol, 'd', $recordAt);
    }

    public static function getMaxId()
    {
        return User::max('id');
    }
}
