<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\StatUser;
use App\Models\User;
use App\Services\PlanService;
use App\Services\ServerService;
use App\Services\StatisticalService;
use Illuminate\Http\Request;

class StatController extends Controller
{
    /** 查询登录用户的每日流量，只返回用量和当前可见的线路名称。 */
    public function getTrafficLog(Request $request)
    {
        $user = User::find($request->user['id'], [
            'id', 'plan_id', 'group_id', 'verification_status', 'banned', 'transfer_enable', 'expired_at',
        ]);
        abort_unless($user, 403);

        $meta = StatisticalService::trafficRange($request, $this->hasMonthlyReset($user));
        $records = StatUser::where('user_id', $user->id)
            ->where('record_type', 'd')
            ->where('record_at', '>=', $meta['start_at'])
            ->where('record_at', '<', $meta['end_at'])
            ->orderByDesc('record_at')
            ->orderByDesc('id')
            ->get(['u', 'd', 'record_at', 'user_id', 'server_rate', 'server_type', 'server_id']);

        $names = (new ServerService())->getTrafficNames($user, $records);
        $data = $records->map(function (StatUser $row) use ($names) {
            $item = $row->only(['u', 'd', 'record_at', 'user_id', 'server_rate']);
            // 超出 JavaScript 安全整数的字节数用十进制文本传输。
            foreach (['u', 'd'] as $field) {
                if ($item[$field] > 9007199254740991) {
                    $item[$field] = (string)$item[$field];
                }
            }
            return $item + ($names[$row->server_type][$row->server_id] ?? [
                'server_name' => '其他线路', 'name_kind' => 'other',
            ]);
        });

        return response(['data' => $data, 'meta' => $meta]);
    }

    /** 仅月重置的正式套餐可以回查最近三十天之前的保留记录。 */
    private function hasMonthlyReset(User $user): bool
    {
        $plan = $user->plan_id ? Plan::find($user->plan_id, ['name', 'reset_traffic_method']) : null;
        if (!$plan || PlanService::isTrial($plan)) {
            return false;
        }

        $method = $plan->reset_traffic_method ?? config('v2board.reset_traffic_method', 0);
        return in_array($method, [0, 1, '0', '1'], true);
    }
}
