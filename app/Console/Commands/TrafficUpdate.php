<?php

namespace App\Console\Commands;

use App\Services\TrafficService;
use App\Utils\CacheKey;
use Brick\Math\BigInteger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use OverflowException;
use Throwable;

class TrafficUpdate extends Command
{
    protected $signature = 'traffic:update {--inspect : Inspect pending traffic without posting}';
    protected $description = '流量更新任务';

    /** 调度和只读检查共用流量服务。 */
    public function __construct(private readonly TrafficService $traffic = new TrafficService())
    {
        parent::__construct();
    }

    /** 每次先收尾未确认事务，再按上报数和用户数限制单笔事务。 */
    public function handle(): int
    {
        try {
            if ($this->option('inspect')) {
                return $this->inspect();
            }
            $this->traffic->sequence();
            if (Redis::exists(CacheKey::TRAFFIC_LEGACY_UPLOAD) || Redis::exists(CacheKey::TRAFFIC_LEGACY_DOWNLOAD)) {
                $this->failure('Legacy traffic must be drained before posting.');
                return self::FAILURE;
            }

            $recovery = $this->traffic->recover();
            if ($recovery) {
                $result = $recovery['committed'] ? 'confirmed' : 'retry';
                foreach ($recovery['members'] as $id => $sequence) {
                    $message = "Recovered batch {$id} seq={$sequence} result={$result}";
                    Log::channel('daily')->info($message);
                    $this->line($message);
                }
            }
            $group = [];
            $size = 0;
            $failed = false;
            $invalid = function (string $id) use (&$failed) {
                $this->failure("Invalid traffic batch: {$id}");
                $failed = true;
            };
            foreach ($this->traffic->pending(invalid: $invalid) as $id => $batch) {
                $count = count($batch['users']);
                if ($group && ($size + $count > 10000 || count($group) >= 16)) {
                    if (!$this->post($group)) {
                        $failed = true;
                    }
                    $group = [];
                    $size = 0;
                }
                $group[$id] = $batch;
                $size += $count;
            }
            if ($group && !$this->post($group)) {
                $failed = true;
            }

            $remaining = $this->traffic->pendingCount();
            $this->line("Pending traffic batches: {$remaining}");
            // 扫描中途达到上限才会保留游标，完整扫描后新到的批次留给下一轮。
            if ($remaining && Redis::exists(CacheKey::TRAFFIC_CURSOR)) {
                $this->failure("Traffic scan limit reached. Pending batches: {$remaining}");
                return self::FAILURE;
            }
            return $failed ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            $this->failure('Traffic update interrupted: ' . class_basename($e));
            return self::FAILURE;
        }
    }

    /** 调度会丢弃标准输出，故障摘要另外写入文件，避免依赖数据库日志。 */
    private function failure(string $message): void
    {
        $this->error($message);
        Log::channel('daily')->error($message);
    }

    /** 仅拆分已明确回滚的流量溢出批次，连接异常或提交结果未知时留给自动恢复。 */
    private function post(array $group): bool
    {
        $attempts = [];
        foreach ($group as $id => $batch) {
            $attempts[$id] = $this->traffic->attempt($id);
        }

        try {
            $this->traffic->post($group);
        } catch (OverflowException $e) {
            if (count($group) > 1) {
                $success = true;
                foreach ($group as $id => $batch) {
                    if (!$this->post([$id => $batch])) {
                        $success = false;
                    }
                }
                return $success;
            }
            $this->reportGroup($group, $attempts, class_basename($e));
            return false;
        } catch (Throwable $e) {
            $this->reportGroup($group, $attempts, 'recovering ' . class_basename($e));
            // 提交应答丢失后必须放弃原连接，不在可疑会话中重试。
            DB::purge();
            throw $e;
        }

        $this->reportGroup($group, $attempts, 'confirmed');
        return true;
    }

    /** 按方向精确汇总正文，允许多个用户的字节合计超出整数范围。 */
    private function totals(array $users): array
    {
        $up = $down = BigInteger::zero();
        foreach ($users as [$upload, $download]) {
            $up = $up->plus($upload);
            $down = $down->plus($download);
        }
        return [$up, $down];
    }

    /** 仅报告批次身份与总量，不打印 SQL、用户或原始上报。 */
    private function reportGroup(array $group, array $attempts, string $result): void
    {
        foreach ($group as $id => $batch) {
            if ($result === 'confirmed' && $attempts[$id] === 1 && !$this->output->isVerbose()) {
                continue;
            }
            [$up, $down] = $this->totals($batch['users']);
            $line = "Batch {$id} seq={$batch['seq']} attempt={$attempts[$id]} upload={$up} download={$down} {$result}";
            if ($result === 'confirmed') {
                if ($attempts[$id] > 1) {
                    Log::channel('daily')->info($line);
                }
                $this->line($line);
            } else {
                $this->failure($line);
            }
        }
    }

    /** 切换前只读核对新旧数据，任何方向有剩余量均返回失败。 */
    private function inspect(): int
    {
        $count = 0;
        $up = $down = BigInteger::zero();
        $members = null;
        $states = array_fill_keys(['pending', 'recovering', 'cleanup'], [0, $up, $down]);
        foreach ($this->traffic->pending() as $id => $batch) {
            $members ??= $this->traffic->active()['members'] ?? [];
            $seq = $batch['seq'];
            $state = match (true) {
                $this->traffic->completed($seq) => 'cleanup',
                ($members[$id] ?? null) === $seq => 'recovering',
                default => 'pending',
            };
            [$upload, $download] = $this->totals($batch['users']);
            if ($this->output->isVerbose()) {
                $attempt = $this->traffic->attemptCount($id);
                $this->line("Batch {$id} seq={$seq} attempt={$attempt} upload={$upload} download={$download} {$state}");
            }
            [$n, $u, $d] = $states[$state];
            $states[$state] = [$n + 1, $u->plus($upload), $d->plus($download)];
            $count++;
            $up = $up->plus($upload);
            $down = $down->plus($download);
        }
        $remaining = $this->traffic->pendingCount();
        $this->line("Batches: {$count}, upload: {$up}, download: {$down}, pending: {$remaining}");
        foreach ($states as $state => [$n, $u, $d]) {
            $this->line(ucfirst($state) . ": {$n}, upload: {$u}, download: {$d}");
        }
        $legacy = 0;
        $up = $down = BigInteger::zero();
        foreach ($this->traffic->legacy() as [$upload, $download]) {
            $legacy++;
            $up = $up->plus($upload);
            $down = $down->plus($download);
        }
        $this->line("Legacy users: {$legacy}, upload: {$up}, download: {$down}");
        if ($count || $remaining || $legacy || $this->traffic->active()) {
            $this->warn('Traffic pending. No usage was posted.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
