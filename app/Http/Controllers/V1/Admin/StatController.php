<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NodeTraffic;
use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\ServerHysteria;
use App\Models\ServerTuic;
use App\Models\ServerShadowsocks;
use App\Models\ServerTrojan;
use App\Models\ServerVmess;
use App\Models\ServerVless;
use App\Models\ServerAnytls;
use App\Models\ServerV2node;
use App\Models\Stat;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ServerService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StatController extends Controller
{
    public function getOverride(Request $request)
    {
        return [
            'data' => [
                'online_user' => User::where('t','>=', time() - 600)
                    ->count(),
                'month_income' => Order::where('created_at', '>=', strtotime(date('Y-m-1')))
                    ->where('created_at', '<', time())
                    ->whereNotIn('status', [0, 2])
                    ->sum('total_amount'),
                'month_register_total' => User::where('created_at', '>=', strtotime(date('Y-m-1')))
                    ->where('created_at', '<', time())
                    ->count(),
                'day_register_total' => User::where('created_at', '>=', strtotime(date('Y-m-d')))
                    ->where('created_at', '<', time())
                    ->count(),
                'ticket_pending_total' => Ticket::where('status', 0)
                    ->where('reply_status', 0)
                    ->count(),
                'commission_pending_total' => Order::where('commission_status', 0)
                    ->where('invite_user_id', '!=', NULL)
                    ->whereNotIn('status', [0, 2])
                    ->where('commission_balance', '>', 0)
                    ->count(),
                'day_income' => Order::where('created_at', '>=', strtotime(date('Y-m-d')))
                    ->where('created_at', '<', time())
                    ->whereNotIn('status', [0, 2])
                    ->sum('total_amount'),
                'last_month_income' => Order::where('created_at', '>=', strtotime('-1 month', strtotime(date('Y-m-1'))))
                    ->where('created_at', '<', strtotime(date('Y-m-1')))
                    ->whereNotIn('status', [0, 2])
                    ->sum('total_amount'),
                'commission_month_payout' => CommissionLog::where('created_at', '>=', strtotime(date('Y-m-1')))
                    ->where('created_at', '<', time())
                    ->sum('get_amount'),
                'commission_last_month_payout' => CommissionLog::where('created_at', '>=', strtotime('-1 month', strtotime(date('Y-m-1'))))
                    ->where('created_at', '<', strtotime(date('Y-m-1')))
                    ->sum('get_amount'),
            ]
        ];
    }

    public function getOrder(Request $request)
    {
        $statistics = Stat::where('record_type', 'd')
            ->limit(31)
            ->orderBy('record_at', 'DESC')
            ->get()
            ->toArray();
        $result = [];
        foreach ($statistics as $statistic) {
            $date = date('m-d', $statistic['record_at']);
            $result[] = [
                'type' => '注册人数',
                'date' => $date,
                'value' => $statistic['register_count']
            ];
            $result[] = [
                'type' => '收款金额',
                'date' => $date,
                'value' => $statistic['paid_total'] / 100
            ];
            $result[] = [
                'type' => '收款笔数',
                'date' => $date,
                'value' => $statistic['paid_count']
            ];
            $result[] = [
                'type' => '佣金金额(已发放)',
                'date' => $date,
                'value' => $statistic['commission_total'] / 100
            ];
            $result[] = [
                'type' => '佣金笔数(已发放)',
                'date' => $date,
                'value' => $statistic['commission_count']
            ];
        }
        $result = array_reverse($result);
        return [
            'data' => $result
        ];
    }

    public function getServerLastRank()
    {
        $servers = [
            'shadowsocks' => ServerShadowsocks::where('parent_id', null)->get()->toArray(),
            'v2ray' => ServerVmess::where('parent_id', null)->get()->toArray(),
            'trojan' => ServerTrojan::where('parent_id', null)->get()->toArray(),
            'vmess' => ServerVmess::where('parent_id', null)->get()->toArray(),
            'vless' => ServerVless::where('parent_id', null)->get()->toArray(),
            'tuic' => ServerTuic::where('parent_id', null)->get()->toArray(),
            'hysteria'=> ServerHysteria::where('parent_id', null)->get()->toArray(),
            'anytls' => ServerAnytls::where('parent_id', null)->get()->toArray(),
            'v2node' => ServerV2node::where('parent_id', null)->get()->toArray()
        ];
        $startAt = strtotime('-1 day', strtotime(date('Y-m-d')));
        $endAt = strtotime(date('Y-m-d'));
        $statistics = StatServer::select([
            'server_id',
            'server_type',
            'u',
            'd',
            DB::raw('(u+d) as total')
        ])
            ->where('record_at', '>=', $startAt)
            ->where('record_at', '<', $endAt)
            ->where('record_type', 'd')
            ->limit(15)
            ->orderBy('total', 'DESC')
            ->get()
            ->toArray();
        foreach ($statistics as $k => $v) {
            foreach ($servers[$v['server_type']] as $server) {
                if ($server['id'] === $v['server_id']) {
                    $statistics[$k]['server_name'] = $server['name'];
                }
            }
            $statistics[$k]['total'] = $statistics[$k]['total'] / 1073741824;
        }
        array_multisort(array_column($statistics, 'total'), SORT_DESC, $statistics);
        return [
            'data' => $statistics
        ];
    }

    public function getServerTodayRank()
    {
        $servers = [
            'shadowsocks' => ServerShadowsocks::where('parent_id', null)->get()->toArray(),
            'v2ray' => ServerVmess::where('parent_id', null)->get()->toArray(),
            'trojan' => ServerTrojan::where('parent_id', null)->get()->toArray(),
            'vmess' => ServerVmess::where('parent_id', null)->get()->toArray(),
            'vless' => ServerVless::where('parent_id', null)->get()->toArray(),
            'tuic' => ServerTuic::where('parent_id', null)->get()->toArray(),
            'hysteria'=> ServerHysteria::where('parent_id', null)->get()->toArray(),
            'anytls' => ServerAnytls::where('parent_id', null)->get()->toArray(),
            'v2node' => ServerV2node::where('parent_id', null)->get()->toArray()
        ];
        $startAt = strtotime(date('Y-m-d'));
        $endAt = time();
        $statistics = StatServer::select([
            'server_id',
            'server_type',
            'u',
            'd',
            DB::raw('(u+d) as total')
        ])
            ->where('record_at', '>=', $startAt)
            ->where('record_at', '<', $endAt)
            ->where('record_type', 'd')
            ->limit(15)
            ->orderBy('total', 'DESC')
            ->get()
            ->toArray();
        foreach ($statistics as $k => $v) {
            foreach ($servers[$v['server_type']] as $server) {
                if ($server['id'] === $v['server_id']) {
                    $statistics[$k]['server_name'] = $server['name'];
                }
            }
            $statistics[$k]['total'] = $statistics[$k]['total'] / 1073741824;
        }
        array_multisort(array_column($statistics, 'total'), SORT_DESC, $statistics);
        return [
            'data' => $statistics
        ];
    }

    /** 获取今日用户流量排行。 */
    public function getUserTodayRank()
    {
        return $this->getUserTrafficRank(today()->timestamp, now()->timestamp);
    }

    /** 获取昨日用户流量排行。 */
    public function getUserLastRank()
    {
        $today = today();
        return $this->getUserTrafficRank($today->copy()->subDay()->timestamp, $today->timestamp);
    }

    /** 合并每个用户的全部倍率记录，按计费流量取前十五名。 */
    private function getUserTrafficRank(int $startAt, int $endAt): array
    {
        $statistics = StatUser::select('user_id')
            ->selectRaw('SUM(u) AS u, SUM(d) AS d, SUM((u + d) * server_rate) AS total')
            ->where('record_at', '>=', $startAt)
            ->where('record_at', '<', $endAt)
            ->where('record_type', 'd')
            ->groupBy('user_id')
            ->orderByDesc('total')
            ->orderBy('user_id')
            ->limit(15)
            ->get();

        $emails = User::whereIn('id', $statistics->pluck('user_id'))->pluck('email', 'id');
        foreach ($statistics as $row) {
            $row->email = $emails[$row->user_id] ?? 'null';
            $row->u = (int) $row->u;
            $row->d = (int) $row->d;
            $row->total = $row->total / 1073741824;
        }

        return ['data' => $statistics->toArray()];
    }

    /** 获取管理端节点概览、用户排行、节点排行或每日明细。 */
    public function getNodeTraffic(NodeTraffic $request): array
    {
        $filters = $request->filters();
        $query = $this->trafficQuery($filters);
        $overview = $filters['view'] === 'overview';
        $grouped = $filters['view'] !== 'detail';

        // 汇总与分页使用同一组条件，排名和占比不受当前页影响。
        $summary = DB::query()->fromSub(clone $query, 'filtered')
            ->selectRaw('COUNT(*) AS total, SUM(u) AS u, SUM(d) AS d, SUM(actual_total) AS actual_total')
            ->when(!$overview, fn ($q) => $q->selectRaw('SUM(billed_total) AS billed_total'))
            ->first();

        $query->orderBy($filters['sort'], $filters['direction']);
        match ($filters['view']) {
            'detail' => $query->orderByDesc('id'),
            'user_rank' => $query->orderBy('user_id'),
            default => $query->orderBy('server_type')->orderBy('server_id'),
        };
        $offset = ($filters['current'] - 1) * $filters['pageSize'];
        $rows = $offset < $summary->total
            ? $query->forPage($filters['current'], $filters['pageSize'])->get()
            : collect();

        $nodes = $request->boolean('include_nodes') ? $this->trafficCandidates($filters) : collect();
        $names = ServerService::adminTrafficNames($nodes->concat($rows)->filter(fn ($row) => !empty($row->server_id)));
        $emails = $this->trafficEmails($filters, $rows);
        $data = [];
        foreach ($rows as $index => $row) {
            $item = $this->trafficTotals($row, $overview);
            if ($grouped) {
                $item['rank'] = $offset + $index + 1;
            } else {
                $item['id'] = (string)$row->id;
                $item['record_at'] = (int)$row->record_at;
                $item['server_rate'] = (string)$row->server_rate;
            }
            if (isset($row->server_id)) {
                $item += $this->trafficNode($row, $names);
            }
            if (isset($row->user_id)) {
                $item['user_id'] = (int)$row->user_id;
                $item['email'] = $emails[$row->user_id] ?? null;
            }
            if ($overview) {
                $item['share_percent'] = (string)BigDecimal::of($item['actual_total'])
                    ->multipliedBy(100)->dividedBy($summary->actual_total, 2, RoundingMode::HalfUp);
            }
            $data[] = $item;
        }

        $meta = Arr::only($filters, [
            'range', 'timezone', 'start_at', 'end_at', 'min_at', 'today_at', 'current', 'pageSize', 'sort', 'direction',
        ]);
        $meta['user'] = isset($filters['user_id']) ? Arr::only($filters, ['user_id', 'email']) : null;
        $result = [
            'view' => $filters['view'],
            'data' => $data,
            'total' => (int)$summary->total,
            'summary' => $this->trafficTotals($summary, $overview),
            'meta' => $meta,
        ];
        if ($request->boolean('include_nodes')) {
            $result['nodes'] = $nodes->map(fn ($node) => $this->trafficNode($node, $names))->all();
        }
        return $result;
    }

    /** 按日期限制日统计，候选与表格共用日期和用户条件。 */
    private function dailyTraffic(array $filters, bool $serverTable): Builder
    {
        $query = DB::table($serverTable ? 'v2_stat_server' : 'v2_stat_user')
            ->where('record_type', 'd')
            ->where('record_at', '>=', $filters['start_at'])
            ->where('record_at', '<', $filters['end_at']);
        if (isset($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }
        return $query;
    }

    /** 读取整个日期范围内的节点键，不受类型、阈值或当前页限制。 */
    private function trafficCandidates(array $filters): Collection
    {
        return $this->dailyTraffic($filters, !isset($filters['user_id']))
            ->where('server_id', '>', 0)
            ->distinct()->orderBy('server_type')->orderBy('server_id')
            ->get(['server_type', 'server_id']);
    }

    /** 按视图限定可信归属，先筛倍率，再按明细或分组合计筛选用量。 */
    private function trafficQuery(array $filters): Builder
    {
        $view = $filters['view'];
        $query = $this->dailyTraffic($filters, $view === 'overview');
        foreach (['server_type', 'server_id', 'server_rate'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }
        if ($view === 'detail' && !isset($filters['server_type'])) {
            $query->where(function ($q) {
                $q->where('server_id', '>', 0)->orWhere(['server_id' => 0, 'server_type' => 'legacy']);
            });
        } else {
            $query->where('server_id', '>', 0);
        }

        $actual = '(CAST(u AS DECIMAL(30,0)) + d)';
        $billed = "($actual * server_rate)";
        if ($view === 'detail') {
            $query->select(['id', 'user_id', 'server_type', 'server_id', 'record_at', 'server_rate', 'u', 'd'])
                ->selectRaw("$actual AS actual_total, $billed AS billed_total");
        } else {
            $keys = $view === 'user_rank' ? ['user_id'] : ['server_type', 'server_id'];
            $query->select($keys)->groupBy(...$keys)
                ->selectRaw("SUM(u) AS u, SUM(d) AS d, SUM($actual) AS actual_total");
            if ($view === 'overview') {
                $query->having('actual_total', '>', 0);
            } else {
                $query->selectRaw("SUM($billed) AS billed_total");
            }
        }

        foreach ($filters['limits'] as $type => $limits) {
            foreach ($limits as $operator => $bytes) {
                $comparison = "$operator CAST(? AS DECIMAL(60,2))";
                if ($view === 'detail') {
                    $value = $type === 'actual' ? $actual : $billed;
                    $query->whereRaw("$value $comparison", [(string)$bytes]);
                } else {
                    $query->havingRaw("{$type}_total $comparison", [(string)$bytes]);
                }
            }
        }
        return $query;
    }

    /** 复用已查到的用户信息，按节点查询时只补齐当页邮箱。 */
    private function trafficEmails(array $filters, Collection $rows): array
    {
        if (isset($filters['user_id'])) {
            return [$filters['user_id'] => $filters['email']];
        }
        $ids = $rows->pluck('user_id')->filter()->unique();
        return $ids->isEmpty() ? [] : User::whereIn('id', $ids)->pluck('email', 'id')->all();
    }

    /** 仅返回管理端需要的节点标识和名称，旧汇总不推断归属。 */
    private function trafficNode(object $row, array $names): array
    {
        $name = $names[$row->server_type][$row->server_id] ?? null;
        return [
            'server_type' => $row->server_id ? $row->server_type : null,
            'server_id' => $row->server_id ? (int)$row->server_id : null,
            'name' => $name['name'] ?? null,
            'node_name' => $name['node_name'] ?? null,
        ];
    }

    /** 用十进制字符串传输字节数，概览不提供计费流量。 */
    private function trafficTotals(object $row, bool $overview): array
    {
        return [
            'u' => (string)($row->u ?? 0),
            'd' => (string)($row->d ?? 0),
            'actual_total' => (string)($row->actual_total ?? 0),
            'billed_total' => $overview ? null : (string)($row->billed_total ?? '0.00'),
        ];
    }

    public function getStatUser(Request $request)
    {
        $request->validate([
            'user_id' => 'required|integer'
        ]);
        $current = $request->input('current') ? $request->input('current') : 1;
        $pageSize = $request->input('pageSize') >= 10 ? $request->input('pageSize') : 10;
        $builder = StatUser::orderBy('record_at', 'DESC')->where('user_id', $request->input('user_id'));

        $total = $builder->count();
        $records = $builder->forPage($current, $pageSize)
            ->get();
        return [
            'data' => $records,
            'total' => $total
        ];
    }

}

