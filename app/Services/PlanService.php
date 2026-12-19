<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PlanService
{
    private const TRIAL_KEYWORD = 'trial';

    public $plan;

    public function __construct(int $planId)
    {
        $this->plan = Plan::find($planId);
    }

    public static function isTrial(Plan $plan): bool
    {
        return stripos($plan->name, self::TRIAL_KEYWORD) !== false;
    }

    public static function trialPlans(): Builder
    {
        return Plan::whereLike('name', '%' . self::TRIAL_KEYWORD . '%');
    }

    public function haveCapacity(): bool
    {
        if ($this->plan->capacity_limit === NULL) return true;
        $count = self::countActiveUsers();
        $count = $count[$this->plan->id]['count'] ?? 0;
        return ($this->plan->capacity_limit - $count) > 0;
    }

    /**
     * 判断指定用户类型是否符合订阅计划的购买限制。
     */
    public static function isUserTypeAllowed(Plan $plan, string $userType): bool
    {
        $limitUserTypes = $plan->limit_user_types;
        if (!is_array($limitUserTypes) || !$limitUserTypes) {
            return true;
        }

        return in_array($userType, $limitUserTypes, true);
    }

    public static function countActiveUsers()
    {
        return User::select(
            DB::raw("plan_id"),
            DB::raw("count(*) as count")
        )
            ->where('plan_id', '!=', NULL)
            ->where(function ($query) {
                $query->where('expired_at', '>=', time())
                    ->orWhere('expired_at', NULL);
            })
            ->groupBy("plan_id")
            ->get()
            ->keyBy('plan_id');
    }
}
