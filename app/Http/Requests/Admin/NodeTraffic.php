<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use App\Services\ServerService;
use App\Services\StatisticalService;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NodeTraffic extends FormRequest
{
    private const SORTS = [
        'overview' => ['actual_total', 'u', 'd'],
        'user_rank' => ['actual_total', 'billed_total', 'u', 'd'],
        'node_rank' => ['actual_total', 'billed_total', 'u', 'd'],
        'detail' => ['record_at', 'actual_total', 'billed_total'],
    ];

    /** 校验管理端提交的筛选值，空参数不能静默变成全站查询。 */
    public function rules(): array
    {
        $id = 'sometimes|required|integer|min:1|max:2147483647';
        $gib = ['sometimes', 'bail', 'required', 'regex:/\A[0-9]{1,40}(?:\.[0-9]{1,2})?\z/'];

        return [
            'user_id' => $id,
            'email' => 'sometimes|required|string|email|max:64|prohibits:user_id',
            'server_id' => $id,
            'server_type' => ['required_with:server_id', 'string', Rule::in(ServerService::trafficTypes())],
            'view' => 'sometimes|required|string',
            'sort' => 'sometimes|required|string',
            'direction' => 'sometimes|required|in:asc,desc',
            'current' => 'sometimes|required|integer|min:1|max:2147483647',
            'pageSize' => 'sometimes|required|integer|between:1,100',
            'include_nodes' => 'sometimes|required|in:0,1',
            'server_rate' => 'sometimes|required|numeric|decimal:0,2|between:0,99999999.99',
            'actual_min_gib' => $gib,
            'actual_max_gib' => $gib,
            'billed_min_gib' => $gib,
            'billed_max_gib' => $gib,
        ];
    }

    /** 提示缺失节点类型及互斥的用户条件。 */
    public function messages(): array
    {
        return [
            'server_type.required_with' => '请选择节点类型',
            'email.prohibits' => '用户 ID 和邮箱只能填写一项',
        ];
    }

    /** 根据用户与节点组合选择视图，并将查询条件规范为后端类型。 */
    public function filters(): array
    {
        $filters = $this->validated();
        $filters += StatisticalService::trafficRange($this, true);
        $hasUser = isset($filters['user_id']) || isset($filters['email']);
        $hasNode = isset($filters['server_id']);
        $views = match (true) {
            $hasUser && $hasNode => ['detail'],
            $hasUser => ['detail', 'node_rank'],
            $hasNode => ['user_rank', 'detail'],
            default => ['overview'],
        };
        $view = $filters['view'] ?? $views[0];
        if (!in_array($view, $views, true)) {
            throw ValidationException::withMessages(['view' => '当前条件不支持此视图']);
        }
        $sorts = self::SORTS[$view];
        if (isset($filters['sort']) && !in_array($filters['sort'], $sorts, true)) {
            throw ValidationException::withMessages(['sort' => '当前视图不支持此排序']);
        }
        if ($view === 'overview') {
            foreach (['server_rate', 'billed_min_gib', 'billed_max_gib'] as $field) {
                if (isset($filters[$field])) {
                    throw ValidationException::withMessages([$field => '节点概览仅支持实际流量范围']);
                }
            }
        }

        $filters['limits'] = $this->byteLimits($filters);
        if ($hasUser) {
            $user = isset($filters['email'])
                ? User::where('email', $filters['email'])->first(['id', 'email'])
                : User::find($filters['user_id'], ['id', 'email']);
            if (!$user && isset($filters['email'])) {
                throw ValidationException::withMessages(['email' => '未找到用户']);
            }
            $filters['user_id'] = (int)($user->id ?? $filters['user_id']);
            $filters['email'] = $user?->email;
        }

        $filters['current'] = (int)($filters['current'] ?? 1);
        $filters['pageSize'] = (int)($filters['pageSize'] ?? 20);
        return $filters + ['view' => $view, 'sort' => $sorts[0], 'direction' => 'desc'];
    }

    /** 将 GiB 上下限精确换算为字节，不舍入小数字节。 */
    private function byteLimits(array $filters): array
    {
        $limits = [];
        foreach (['actual', 'billed'] as $type) {
            foreach (['min' => '>=', 'max' => '<='] as $side => $operator) {
                $key = "{$type}_{$side}_gib";
                if (isset($filters[$key])) {
                    $limits[$type][$operator] = BigDecimal::of($filters[$key])->multipliedBy(1073741824);
                }
            }
            if (isset($limits[$type]['>='], $limits[$type]['<='])
                && $limits[$type]['>=']->isGreaterThan($limits[$type]['<='])) {
                throw ValidationException::withMessages(["{$type}_max_gib" => '最大值不能小于最小值']);
            }
        }
        return $limits;
    }
}
