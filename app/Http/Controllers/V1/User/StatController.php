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
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class StatController extends Controller
{
    /** 查询登录用户的每日流量，只返回用量和当前可见的线路名称。 */
    public function getTrafficLog(Request $request)
    {
        $user = User::find($request->user['id'], [
            'id', 'plan_id', 'group_id', 'verification_status', 'banned', 'transfer_enable', 'expired_at',
        ]);
        abort_unless($user, 403);

        $meta = $this->trafficRange($request, $user);
        $records = StatUser::where('user_id', $user->id)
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

    /** 按应用时区校验自然日范围，结束时间为所选末日的次日零点。 */
    private function trafficRange(Request $request, User $user): array
    {
        $request->validate(['range' => 'sometimes|required|string|in:7d,30d,custom']);
        $range = $request->input('range', '30d');
        $timezone = config('app.timezone');
        $today = CarbonImmutable::today($timezone);
        $end = $today->addDay();
        $start = $end->subDays($range === '7d' ? 7 : 30);
        $min = $this->hasMonthlyReset($user)
            ? StatisticalService::trafficRetentionStart()
            : $end->subDays(30)->timestamp;

        if ($range === 'custom') {
            $rules = ['bail', 'required', 'integer', "between:{$min},{$end->timestamp}"];
            $values = $request->validate(['start_at' => $rules, 'end_at' => $rules]);
            $start = CarbonImmutable::createFromTimestamp($values['start_at'], $timezone);
            $end = CarbonImmutable::createFromTimestamp($values['end_at'], $timezone);
            if (!$start->isMidnight() || !$end->isMidnight() || $start >= $end || $end > $start->addDays(30)) {
                throw ValidationException::withMessages(['range' => 'Invalid traffic date range.']);
            }
        } elseif ($request->hasAny(['start_at', 'end_at'])) {
            throw ValidationException::withMessages(['range' => 'Dates require a custom range.']);
        }

        return [
            'range' => $range,
            'timezone' => $timezone,
            'start_at' => $start->timestamp,
            'end_at' => $end->timestamp,
            'min_at' => $min,
            'today_at' => $today->timestamp,
        ];
    }
}
